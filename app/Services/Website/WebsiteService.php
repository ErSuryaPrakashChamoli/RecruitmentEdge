<?php

namespace App\Services\Website;

use App\Enums\WebsitePermission;
use App\Enums\WebsiteRevisionStatus;
use App\Models\User;
use App\Models\WebsiteRevision;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\HtmlString;
use Throwable;

/**
 * The public website (platform configuration, no tenant): the marketing site at "/", its menus and pages, the footer,
 * search and tracking settings and the staff sign-in notice. Editors change one shared draft (Platform → Website or
 * the Website studio), preview it and publish it; visitors only ever see the published revision — or, before the first
 * publish, the built-in site (SiteDefaults). Every change is authorised here by WebsiteAccess and audited on the
 * platform stream (WebsiteAudit).
 */
final class WebsiteService
{
    public const string SLUG_PATTERN = '[a-z0-9]+(?:-[a-z0-9]+)*(?:/[a-z0-9]+(?:-[a-z0-9]+)*){0,2}';

    /**
     * Areas of the document editors change, with their labels (editor and audit trail).
     */
    public const array AREAS = [
        'site' => 'Site and brand',
        'announcement' => 'Announcement bar',
        'header' => 'Header and menus',
        'pages' => 'Pages',
        'footer' => 'Footer',
        'sign_in' => 'Sign-in page',
        'seo' => 'Search engines and sharing',
        'marketing' => 'Tracking and consent',
        'blog' => 'Blog settings',
        'redirects' => 'Redirects',
        'legal' => 'Legal details',
    ];

    /**
     * Page fields only someone with the SEO permission may change.
     */
    public const array SEO_FIELDS = ['seo_title', 'seo_description', 'share_image', 'canonical', 'noindex', 'hide_from_sitemap'];

    /**
     * Files and folders under public/ that a page address must never shadow.
     */
    private const array PUBLIC_PATHS = ['build', 'css', 'js', 'fonts', 'vendor', 'storage', 'favicon.ico', 'favicon.svg', 'website-share.png', 'index.php', 'robots.txt', 'sitemap.xml', 'feed.xml'];

    private const string MEMO = 'website.live_revision';

    /**
     * The reserved first segments, with the number of routes they were read from (routes do not change at run time).
     *
     * @var array{0: int, 1: list<string>}|null
     */
    private static ?array $reserved = null;

    /**
     * The live revision, or null before the first publish. Read once per request.
     */
    public function live(): ?WebsiteRevision
    {
        $request = app()->bound('request') ? request() : null;

        if ($request !== null && $request->attributes->has(self::MEMO)) {
            return $request->attributes->get(self::MEMO);
        }

        $live = WebsiteRevision::query()->where('status', WebsiteRevisionStatus::Published->value)->latest('published_at')->latest('id')->first();
        $request?->attributes->set(self::MEMO, $live);

        return $live;
    }

    /**
     * What visitors see: the live content, or the built-in site before the first publish.
     */
    public function published(): SiteContent
    {
        return new SiteContent($this->live()?->content ?? SiteDefaults::content());
    }

    /**
     * Whether "/" and the site's pages are served (Site and brand → the website is on).
     */
    public function isLive(): bool
    {
        return $this->published()->enabled();
    }

    public function draftRevision(): ?WebsiteRevision
    {
        return WebsiteRevision::query()->with('editor')->where('status', WebsiteRevisionStatus::Draft->value)->oldest('id')->first();
    }

    /**
     * What editors work on: the draft, else the live content, else the built-in site.
     */
    public function draft(): SiteContent
    {
        return new SiteContent($this->draftRevision()?->content ?? $this->live()?->content ?? SiteDefaults::content());
    }

    /**
     * The permission an area needs (null: platform operators who manage the website only).
     */
    public static function permissionFor(string $area): ?WebsitePermission
    {
        return match ($area) {
            'site', 'blog', 'legal' => WebsitePermission::Settings,
            'announcement', 'header', 'pages', 'footer' => WebsitePermission::Content,
            'seo', 'redirects' => WebsitePermission::Seo,
            'marketing' => WebsitePermission::Marketing,
            default => null,
        };
    }

    /**
     * Replace one area of the draft (the draft starts from the live site when there is none).
     *
     * @param  array<string, mixed>  $value
     *
     * @throws DomainException with a message for the editor
     */
    public function saveArea(string $area, array $value, User $actor, ?string $detail = null): void
    {
        if (! array_key_exists($area, self::AREAS) || in_array($area, ['pages', 'redirects'], true)) {
            throw new DomainException("Unknown website area {$area}.");
        }

        $this->authorizeArea($area, $actor);

        if ($area === 'blog') {
            $value['base'] = trim(mb_strtolower((string) ($value['base'] ?? 'blog')), '/');
            $this->assertBlogBase($value['base']);
            $value['per_page'] = max(3, min(24, (int) ($value['per_page'] ?? 9)));
        }

        if ($area === 'marketing') {
            foreach (SiteContent::TRACKERS as $key => $meta) {
                if (! array_key_exists($key, $value)) {
                    continue;
                }

                $id = trim((string) $value[$key]);
                $id = $key === 'clarity_id' ? mb_strtolower($id) : mb_strtoupper($id);

                if ($id !== '' && ! preg_match($meta['pattern'], $id)) {
                    throw new DomainException("{$meta['label']}: that does not look like an identifier (e.g. {$meta['example']}).");
                }

                $value[$key] = $id;
            }

            if (array_key_exists('consent', $value) && ! in_array($value['consent'], ['ask', 'notice', 'off'], true)) {
                $value['consent'] = 'ask';
            }
        }

        if ($area === 'seo') {
            foreach (array_keys(SiteContent::VERIFICATIONS) as $key) {
                if (array_key_exists($key, $value)) {
                    $value[$key] = SiteContent::verificationToken((string) $value[$key]);
                }
            }

            if (array_key_exists('x_handle', $value)) {
                $value['x_handle'] = ltrim(trim((string) $value['x_handle']), '@');
            }
        }

        $this->mutateDraft($actor, function (array $content) use ($area, $value): array {
            $content[$area] = $value + ($content[$area] ?? []);

            return $content;
        }, $area, $detail);
    }

    /**
     * Add (null index) or replace one header menu.
     *
     * @param  array<string, mixed>  $menu
     */
    public function saveMenu(?int $index, array $menu, User $actor): void
    {
        WebsiteAccess::authorize($actor, WebsitePermission::Content);

        $this->mutateDraft($actor, function (array $content) use ($index, $menu): array {
            $menus = $content['header']['menus'];

            if ($index === null || ! array_key_exists($index, $menus)) {
                $menus[] = $menu;
            } else {
                $menus[$index] = $menu;
            }

            $content['header']['menus'] = array_values($menus);

            return $content;
        }, 'header', 'Menu "'.($menu['label'] ?? '').'"');
    }

    public function deleteMenu(int $index, User $actor): void
    {
        WebsiteAccess::authorize($actor, WebsitePermission::Content);

        $this->mutateDraft($actor, function (array $content) use ($index): array {
            unset($content['header']['menus'][$index]);
            $content['header']['menus'] = array_values($content['header']['menus']);

            return $content;
        }, 'header', 'Menu removed');
    }

    public function moveMenu(int $index, int $by, User $actor): void
    {
        WebsiteAccess::authorize($actor, WebsitePermission::Content);

        $this->mutateDraft($actor, function (array $content) use ($index, $by): array {
            $content['header']['menus'] = self::move($content['header']['menus'], $index, $by);

            return $content;
        }, 'header', 'Menu order');
    }

    /**
     * Add (null original slug) or replace one page. Without the SEO permission a page's search fields stay as they were.
     *
     * @param  array<string, mixed>  $page
     *
     * @throws DomainException with a message for the editor
     */
    public function savePage(?string $originalSlug, array $page, User $actor, bool $redirectOld = false): void
    {
        WebsiteAccess::authorize($actor, WebsitePermission::Content);
        $slug = trim(mb_strtolower((string) ($page['slug'] ?? '')), '/');
        $page['slug'] = $slug;
        $page['status'] = ($page['status'] ?? 'published') === 'hidden' ? 'hidden' : 'published';
        $page['blocks'] = array_values(array_filter((array) ($page['blocks'] ?? []), fn (mixed $block): bool => is_array($block) && array_key_exists($block['type'] ?? '', SiteDefaults::BLOCKS)));
        $this->assertSlugAllowed($slug);
        $old = $originalSlug === null ? null : trim($originalSlug, '/');
        $mayChangeSeo = WebsiteAccess::allows($actor, WebsitePermission::Seo);

        $this->mutateDraft($actor, function (array $content) use ($page, $slug, $old, $redirectOld, $mayChangeSeo): array {
            $at = null;

            foreach ($content['pages'] as $i => $existing) {
                $existingSlug = trim((string) ($existing['slug'] ?? ''), '/');

                if ($old !== null && $existingSlug === $old) {
                    $at = $i;
                } elseif ($existingSlug === $slug) {
                    throw new DomainException($slug === '' ? 'The site already has a home page.' : "Another page already uses /{$slug}.");
                }
            }

            if (! $mayChangeSeo) {
                $original = $at === null ? [] : $content['pages'][$at];

                foreach (self::SEO_FIELDS as $field) {
                    if (array_key_exists($field, $original)) {
                        $page[$field] = $original[$field];
                    } else {
                        unset($page[$field]);
                    }
                }
            }

            // A page now lives here, so a redirect away from this address would never run.
            $content['redirects'] = array_values(array_filter((array) $content['redirects'], fn (array $redirect): bool => SiteContent::redirectPath((string) ($redirect['from'] ?? '')) !== '/'.$slug));

            if ($redirectOld && $old !== null && $old !== '' && $old !== $slug) {
                $content['redirects'] = self::withRedirect($content['redirects'], '/'.$old, '/'.$slug, 'Page moved');
            }

            if ($at === null) {
                $content['pages'][] = $page;
            } else {
                $content['pages'][$at] = $page;
            }

            $content['pages'] = array_values($content['pages']);

            return $content;
        }, 'pages', 'Page "'.($page['title'] ?? $slug).'"');
    }

    /**
     * Change only a page's search and sharing fields (the SEO permission).
     *
     * @param  array<string, mixed>  $fields
     */
    public function savePageSeo(string $slug, array $fields, User $actor): void
    {
        WebsiteAccess::authorize($actor, WebsitePermission::Seo);
        $slug = trim($slug, '/');

        $this->mutateDraft($actor, function (array $content) use ($slug, $fields): array {
            foreach ($content['pages'] as $i => $page) {
                if (trim((string) ($page['slug'] ?? ''), '/') === $slug) {
                    foreach (self::SEO_FIELDS as $field) {
                        $content['pages'][$i][$field] = $fields[$field] ?? null;
                    }

                    return $content;
                }
            }

            throw new DomainException('That page is no longer on the site.');
        }, 'pages', "Search settings of /{$slug}");
    }

    public function deletePage(string $slug, User $actor, ?string $redirectTo = null): void
    {
        WebsiteAccess::authorize($actor, WebsitePermission::Content);
        $slug = trim($slug, '/');

        if ($slug === '') {
            throw new DomainException('The home page cannot be removed; switch the website off instead (Site and brand).');
        }

        $redirectTo = filled($redirectTo) ? trim((string) $redirectTo) : null;

        if ($redirectTo !== null && (! SiteLink::isAllowed($redirectTo) || ! preg_match('~^(/|https?://)~i', $redirectTo))) {
            throw new DomainException('Send visitors to a site path such as /pricing or a full https:// address.');
        }

        $this->mutateDraft($actor, function (array $content) use ($slug, $redirectTo): array {
            $content['pages'] = array_values(array_filter($content['pages'], fn (array $page): bool => trim((string) ($page['slug'] ?? ''), '/') !== $slug));

            if ($redirectTo !== null && SiteContent::redirectPath($redirectTo) !== '/'.$slug) {
                $content['redirects'] = self::withRedirect((array) $content['redirects'], '/'.$slug, $redirectTo, 'Page removed');
            }

            return $content;
        }, 'pages', "Page /{$slug} removed".($redirectTo !== null ? " (redirected to {$redirectTo})" : ''));
    }

    /**
     * Built-in pages the draft does not have (removed earlier, or added by a later release), as slug => title.
     *
     * @return array<string, string>
     */
    public function libraryPages(): array
    {
        $have = array_flip(array_map(fn (array $page): string => trim((string) ($page['slug'] ?? ''), '/'), $this->draft()->pages()));
        $library = [];

        foreach (SiteDefaults::pages() as $page) {
            $slug = trim((string) $page['slug'], '/');

            if (! isset($have[$slug])) {
                $library[$slug] = (string) $page['title'];
            }
        }

        return $library;
    }

    /**
     * @param  list<string>  $slugs
     * @return int how many pages were added
     */
    public function addLibraryPages(array $slugs, User $actor): int
    {
        WebsiteAccess::authorize($actor, WebsitePermission::Content);
        $library = collect(SiteDefaults::pages())->keyBy(fn (array $page): string => trim((string) $page['slug'], '/'));
        $wanted = array_values(array_intersect(array_map(fn (mixed $slug): string => trim((string) $slug, '/'), $slugs), array_keys($this->libraryPages())));

        if ($wanted === []) {
            throw new DomainException('Those pages are already on the site.');
        }

        $this->mutateDraft($actor, function (array $content) use ($wanted, $library): array {
            foreach ($wanted as $slug) {
                $content['pages'][] = $library[$slug];
                $content['redirects'] = array_values(array_filter((array) $content['redirects'], fn (array $redirect): bool => SiteContent::redirectPath((string) ($redirect['from'] ?? '')) !== '/'.$slug));
            }

            return $content;
        }, 'pages', 'Added from the library: '.implode(', ', array_map(fn (string $slug): string => '/'.$slug, $wanted)));

        return count($wanted);
    }

    /**
     * Add (null index) or replace one redirect.
     *
     * @param  array{from?: string, to?: string, code?: int|string, note?: string}  $redirect
     *
     * @throws DomainException with a message for the editor
     */
    public function saveRedirect(?int $index, array $redirect, User $actor): void
    {
        WebsiteAccess::authorize($actor, WebsitePermission::Seo);
        $from = '/'.trim(trim((string) ($redirect['from'] ?? '')), '/');
        $to = trim((string) ($redirect['to'] ?? ''));
        $code = (int) ($redirect['code'] ?? 301) === 302 ? 302 : 301;
        $note = mb_substr(trim((string) ($redirect['note'] ?? '')), 0, 120);
        $this->assertRedirect($from, $to, $index);

        $this->mutateDraft($actor, function (array $content) use ($index, $from, $to, $code, $note): array {
            $list = array_values((array) $content['redirects']);
            $item = ['from' => $from, 'to' => $to, 'code' => $code, 'note' => $note];

            if ($index === null || ! array_key_exists($index, $list)) {
                $list[] = $item;
            } else {
                $list[$index] = $item;
            }

            $content['redirects'] = $list;

            return $content;
        }, 'redirects', "{$from} → {$to} ({$code})");
    }

    public function deleteRedirect(int $index, User $actor): void
    {
        WebsiteAccess::authorize($actor, WebsitePermission::Seo);

        $this->mutateDraft($actor, function (array $content) use ($index): array {
            unset($content['redirects'][$index]);
            $content['redirects'] = array_values((array) $content['redirects']);

            return $content;
        }, 'redirects', 'Redirect removed');
    }

    /**
     * @throws DomainException
     */
    public function assertRedirect(string $from, string $to, ?int $ignoreIndex = null): void
    {
        if ($from === '/' || mb_strlen($from) > 300 || preg_match('/[\s<>"\'`\\\\]/', $from)) {
            throw new DomainException('Type the old address as a path, e.g. /old-page or /blog/2019/hello.html (not the home page).');
        }

        $first = explode('/', trim($from, '/'))[0];

        if (in_array(mb_strtolower($first), $this->reservedSlugs(), true)) {
            throw new DomainException("/{$first} belongs to the application and cannot be redirected.");
        }

        if ($to === '' || ! SiteLink::isAllowed($to) || ! preg_match('~^(/|https?://)~i', $to)) {
            throw new DomainException('Send visitors to a site path such as /pricing or a full https:// address.');
        }

        $draft = $this->draft();
        $path = SiteContent::redirectPath($from);

        if (str_starts_with($to, '/') && $path === SiteContent::redirectPath($to)) {
            throw new DomainException('A redirect cannot send an address to itself.');
        }

        foreach ($draft->pages() as $page) {
            if ('/'.trim((string) ($page['slug'] ?? ''), '/') === $path) {
                throw new DomainException('The page “'.($page['title'] ?? '')."” is at {$from}. Move or remove the page first; a page always wins over a redirect.");
            }
        }

        $map = [];

        foreach ($draft->redirects() as $i => $existing) {
            if ($i === $ignoreIndex) {
                continue;
            }

            if (SiteContent::redirectPath((string) $existing['from']) === $path) {
                throw new DomainException("{$from} is already redirected (to {$existing['to']}).");
            }

            $map[SiteContent::redirectPath((string) $existing['from'])] = (string) $existing['to'];
        }

        // Follow the chain from the target: it must never come back to this address.
        $next = $to;

        for ($hop = 0; $hop < 12 && str_starts_with($next, '/'); $hop++) {
            $key = SiteContent::redirectPath($next);

            if ($key === $path) {
                throw new DomainException('That would make a loop: visitors would be sent round in circles.');
            }

            if (! array_key_exists($key, $map)) {
                break;
            }

            $next = $map[$key];
        }
    }

    /**
     * @throws DomainException
     */
    public function assertBlogBase(string $base): void
    {
        if (! preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $base)) {
            throw new DomainException('The blog address is one word or hyphenated words in lower case, e.g. blog or insights.');
        }

        if (in_array($base, $this->reservedSlugs(), true)) {
            throw new DomainException("/{$base} is used by the application; choose another blog address.");
        }

        foreach ($this->draft()->pages() as $page) {
            if (explode('/', trim((string) ($page['slug'] ?? ''), '/'))[0] === $base) {
                throw new DomainException('The page “'.($page['title'] ?? '')."” already uses /{$base}; choose another blog address or move that page.");
            }
        }
    }

    /**
     * @throws DomainException
     */
    public function assertSlugAllowed(string $slug): void
    {
        if ($slug === '') {
            return;
        }

        if (! preg_match('#^'.self::SLUG_PATTERN.'$#', $slug)) {
            throw new DomainException('Use lower-case letters, numbers and hyphens, with up to three parts separated by "/" (e.g. product/offers).');
        }

        $first = explode('/', $slug)[0];

        if (in_array($first, $this->reservedSlugs(), true)) {
            throw new DomainException("/{$first} is used by the application; choose another address.");
        }

        $draft = $this->draft();

        if ($draft->blogEnabled() && $first === $draft->blogBase()) {
            throw new DomainException("/{$first} is the blog's address (Blog settings); choose another address.");
        }
    }

    /**
     * @return list<string> first path segments the application or public/ already uses
     */
    public function reservedSlugs(): array
    {
        $routes = Route::getRoutes()->getRoutes();

        if (self::$reserved !== null && self::$reserved[0] === count($routes)) {
            return self::$reserved[1];
        }

        $reserved = collect($routes)
            ->reject(fn ($route): bool => $route->getName() === 'website.page')
            ->map(fn ($route): string => explode('/', trim($route->uri(), '/'))[0])
            ->filter(fn (string $segment): bool => $segment !== '' && ! str_starts_with($segment, '{'))
            ->merge(self::PUBLIC_PATHS)
            ->map(fn (string $segment): string => mb_strtolower($segment))
            ->unique()->values()->all();
        self::$reserved = [count($routes), $reserved];

        return $reserved;
    }

    /**
     * Whether Publish has something to do: a draft, or (before the first publish) the built-in site.
     */
    public function canPublish(): bool
    {
        return $this->draftRevision() !== null || $this->live() === null;
    }

    /**
     * Publish the draft (or the built-in site, the first time): it becomes the live site and the previous live copy
     * becomes history.
     */
    public function publish(User $actor, ?string $note = null): WebsiteRevision
    {
        WebsiteAccess::authorize($actor, WebsitePermission::Publish);

        $revision = $this->locked(fn (): WebsiteRevision => DB::transaction(function () use ($actor, $note): WebsiteRevision {
            $draft = WebsiteRevision::query()->where('status', WebsiteRevisionStatus::Draft->value)->oldest('id')->lockForUpdate()->first();

            if ($draft === null && WebsiteRevision::query()->where('status', WebsiteRevisionStatus::Published->value)->doesntExist()) {
                $draft = WebsiteRevision::query()->create(['status' => WebsiteRevisionStatus::Draft, 'content' => SiteContent::normalise(SiteDefaults::content()), 'created_by' => $actor->id, 'updated_by' => $actor->id]);
            }

            if ($draft === null) {
                throw new DomainException('There are no unpublished changes.');
            }

            WebsiteRevision::query()->where('status', WebsiteRevisionStatus::Published->value)->update(['status' => WebsiteRevisionStatus::Archived->value]);
            $draft->forceFill([
                'status' => WebsiteRevisionStatus::Published,
                'note' => filled($note) ? mb_substr(trim((string) $note), 0, 500) : null,
                'published_by' => $actor->id,
                'published_at' => now(),
                'content' => SiteContent::normalise($draft->content ?? []),
            ])->save();

            return $draft;
        }));

        $this->forget();
        WebsiteAudit::record($actor, $revision, 'website_published', null, ['note' => $revision->note]);

        return $revision;
    }

    /**
     * Throw the draft away: editors see the live site again.
     */
    public function discardDraft(User $actor): void
    {
        WebsiteAccess::authorize($actor, WebsitePermission::Publish);
        $draft = $this->draftRevision();

        if ($draft === null) {
            return;
        }

        WebsiteAudit::record($actor, $draft, 'website_draft_discarded', null, ['changed' => implode(', ', $this->changedAreas())]);
        WebsiteRevision::query()->where('status', WebsiteRevisionStatus::Draft->value)->delete();
    }

    /**
     * Copy an earlier (or the live) revision into the draft, to review and publish again.
     */
    public function restore(WebsiteRevision $revision, User $actor): void
    {
        WebsiteAccess::authorize($actor, WebsitePermission::Publish);

        if ($revision->status === WebsiteRevisionStatus::Draft) {
            return;
        }

        $this->mutateDraft($actor, fn (): array => SiteContent::normalise($revision->content ?? []), 'pages', "Restored revision #{$revision->id}", 'website_restored');
    }

    /**
     * @return Collection<int, WebsiteRevision> the live revision and earlier ones, newest first
     */
    public function history(int $limit = 25): Collection
    {
        return WebsiteRevision::query()->with('publisher')
            ->whereIn('status', [WebsiteRevisionStatus::Published->value, WebsiteRevisionStatus::Archived->value])
            ->orderByDesc('published_at')->orderByDesc('id')->limit($limit)->get();
    }

    /**
     * @return list<string> the area labels whose draft differs from what visitors see now
     */
    public function changedAreas(): array
    {
        $draft = $this->draftRevision();

        if ($draft === null) {
            return [];
        }

        $live = $this->published()->toArray();
        $next = (new SiteContent($draft->content ?? []))->toArray();

        return array_values(array_map(
            fn (string $area): string => self::AREAS[$area],
            array_filter(array_keys(self::AREAS), fn (string $area): bool => json_encode($live[$area] ?? null) !== json_encode($next[$area] ?? null)),
        ));
    }

    /**
     * The staff sign-in page's notice and help link as published, for StaffLogin. Never throws: the sign-in page must
     * render even if the website tables are unreachable.
     */
    public function signInNotice(): ?HtmlString
    {
        try {
            $signIn = $this->published()->signIn();
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        $parts = [];

        if (($signIn['notice_enabled'] ?? false) && filled($signIn['notice_text'] ?? null)) {
            $tone = ($signIn['notice_tone'] ?? 'info') === 'warning' ? 'warning' : 'info';
            $parts[] = '<span class="re-signin-notice" data-tone="'.$tone.'" role="status" style="display:block;margin-top:.5rem;padding:.6rem .8rem;border-radius:.6rem;font-size:.875rem;line-height:1.4;'
                .($tone === 'warning' ? 'background:#fff7e6;color:#7a4b00;border:1px solid #f5d699' : 'background:#e5f6f5;color:#004a48;border:1px solid #b5e3df').'">'.e((string) $signIn['notice_text']).'</span>';
        }

        if (filled($signIn['help_url'] ?? null) && SiteLink::isAllowed($signIn['help_url'])) {
            $parts[] = '<a href="'.e(SiteLink::href($signIn['help_url'])).'" style="display:inline-block;margin-top:.5rem;font-size:.875rem;text-decoration:underline">'.e((string) ($signIn['help_label'] ?: 'Need help signing in?')).'</a>';
        }

        return $parts === [] ? null : new HtmlString(implode('', $parts));
    }

    /**
     * The left side of the staff sign-in page (the live site's, or $content's for the editor's preview), with its
     * pictures as addresses. The page must open whatever happens here, so a failure shows the built-in look.
     *
     * @return array{name: string, logo: ?string, eyebrow: string, headline: string, highlight: string, text: string, banner: ?string}
     */
    public function signInStage(?SiteContent $content = null): array
    {
        try {
            $signIn = ($content ?? $this->published())->signIn();
            $media = app(WebsiteMediaLibrary::class);
            $logo = $media->url($signIn['brand_logo'] ?? null);
            $banner = $media->url($signIn['banner'] ?? null);
        } catch (Throwable $e) {
            report($e);
            [$signIn, $logo, $banner] = [SiteDefaults::content()['sign_in'], null, null];
        }

        $text = fn (string $key): string => trim((string) ($signIn[$key] ?? ''));

        return [
            // A logo that already shows the name may stand alone; without one there is always a name.
            'name' => $text('brand_name') !== '' || $logo !== null ? $text('brand_name') : SiteDefaults::content()['sign_in']['brand_name'],
            'logo' => $logo,
            'eyebrow' => $text('eyebrow'),
            'headline' => $text('headline'),
            'highlight' => $text('highlight'),
            'text' => $text('text'),
            'banner' => $banner,
        ];
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $change
     */
    private function mutateDraft(User $actor, callable $change, string $area, ?string $detail, string $action = 'website_draft_changed'): void
    {
        $draft = $this->locked(fn (): WebsiteRevision => DB::transaction(function () use ($actor, $change): WebsiteRevision {
            $draft = WebsiteRevision::query()->where('status', WebsiteRevisionStatus::Draft->value)->oldest('id')->lockForUpdate()->first();
            $base = $draft?->content ?? $this->live()?->content ?? SiteDefaults::content();
            $content = SiteContent::normalise($change(SiteContent::normalise($base)));

            if ($draft === null) {
                return WebsiteRevision::query()->create(['status' => WebsiteRevisionStatus::Draft, 'content' => $content, 'created_by' => $actor->id, 'updated_by' => $actor->id]);
            }

            $draft->forceFill(['content' => $content, 'updated_by' => $actor->id])->save();

            return $draft;
        }));

        WebsiteAudit::record($actor, $draft, $action, null, ['area' => self::AREAS[$area] ?? $area, 'detail' => $detail]);
    }

    private function authorizeArea(string $area, User $actor): void
    {
        $permission = self::permissionFor($area);
        $permission === null ? WebsiteAccess::authorizeTeam($actor) : WebsiteAccess::authorize($actor, $permission);
    }

    /**
     * One editor at a time changes the draft (a cache lock: the draft row may not exist yet). Platform-level, no tenant.
     *
     * @template TResult
     *
     * @param  callable(): TResult  $callback
     * @return TResult
     */
    private function locked(callable $callback): mixed
    {
        return Cache::lock('website:draft', 15)->block(10, $callback);
    }

    /**
     * @param  list<array<string, mixed>>  $list
     * @return list<array<string, mixed>>
     */
    private static function withRedirect(array $list, string $from, string $to, string $note): array
    {
        $path = SiteContent::redirectPath($from);
        $list = array_values(array_filter($list, fn (array $redirect): bool => SiteContent::redirectPath((string) ($redirect['from'] ?? '')) !== $path));

        // Anything that pointed at the old address now goes straight to the new one (no chains).
        foreach ($list as $i => $redirect) {
            if (str_starts_with((string) ($redirect['to'] ?? ''), '/') && SiteContent::redirectPath((string) $redirect['to']) === $path) {
                $list[$i]['to'] = $to;
            }
        }

        $list[] = ['from' => $from, 'to' => $to, 'code' => 301, 'note' => $note];

        return $list;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private static function move(array $items, int $index, int $by): array
    {
        $items = array_values($items);
        $to = $index + $by;

        if (! array_key_exists($index, $items) || $to < 0 || $to >= count($items)) {
            return $items;
        }

        [$items[$index], $items[$to]] = [$items[$to], $items[$index]];

        return $items;
    }

    private function forget(): void
    {
        if (app()->bound('request')) {
            request()->attributes->remove(self::MEMO);
        }
    }
}
