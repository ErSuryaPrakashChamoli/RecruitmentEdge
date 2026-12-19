<?php

namespace App\Http\Controllers\Website;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WebsitePost;
use App\Services\Identity\MfaService;
use App\Services\Identity\SessionRevocationService;
use App\Services\Website\PersonalEmailDomains;
use App\Services\Website\SiteContent;
use App\Services\Website\SiteMeta;
use App\Services\Website\WebsiteAccess;
use App\Services\Website\WebsiteEnquiryService;
use App\Services\Website\WebsitePostService;
use App\Services\Website\WebsiteService;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The public website (App\Services\Website\WebsiteService): the home page at "/", the CMS pages, the blog, the draft
 * preview for the website team, robots.txt, the sitemap, the RSS feed and the "talk to sales" form. Platform-level:
 * no tenant is involved. With the website switched off, "/" goes to the staff sign-in and site pages are not found.
 *
 * The page route is the application's fallback: every other route wins over it, and a path that starts like an
 * application route (admin, platform, careers, …) keeps its plain 404.
 */
final class SiteController extends Controller
{
    public function __construct(private readonly WebsiteService $website) {}

    public function home(Request $request): Response|RedirectResponse
    {
        if (! $this->website->isLive()) {
            return redirect()->route('filament.admin.auth.login');
        }

        return $this->resolve($this->website->published(), '', false, $request);
    }

    public function page(Request $request, string $slug): Response|RedirectResponse
    {
        abort_unless($this->website->isLive(), 404);
        abort_if(in_array(mb_strtolower(explode('/', trim($slug, '/'))[0]), $this->website->reservedSlugs(), true), 404);

        return $this->resolve($this->website->published(), $slug, false, $request);
    }

    /**
     * The draft exactly as visitors would see it, draft posts included — for the website team and platform operators
     * who work on the website, with a current session and (when enforced) multi-factor authentication.
     */
    public function preview(Request $request, string $slug = ''): Response|RedirectResponse
    {
        $user = $request->user('web');

        if (! $user instanceof User) {
            return redirect()->guest(Filament::getPanel('studio')->getLoginUrl());
        }

        abort_unless(WebsiteAccess::canEnter($user) && app(SessionRevocationService::class)->isCurrent($request->session(), $user), 404);

        $mfa = app(MfaService::class);

        if ($mfa->isEnforced() && ! $mfa->isEnabledFor($user)) {
            return redirect()->to(Filament::getPanel('studio')->getUrl());
        }

        return $this->resolve($this->website->draft(), $slug, true, $request);
    }

    public function robots(): Response
    {
        $site = $this->website->published();

        if (! $this->website->isLive() || ! $site->allowsIndexing()) {
            $body = "# The website is not open to search engines.\nUser-agent: *\nDisallow: /\n";
        } else {
            $public = ['careers', 'signup', 'robots.txt', 'sitemap.xml', 'feed.xml', 'favicon.ico', 'favicon.svg', 'website-share.png', 'storage', 'build', 'css', 'js', 'fonts', 'vendor', 'index.php'];
            $lines = ['# The public website may be indexed; the application behind it never is.', 'User-agent: *'];

            foreach ($this->website->reservedSlugs() as $segment) {
                if (! in_array($segment, $public, true)) {
                    $lines[] = "Disallow: /{$segment}";
                }
            }

            $lines[] = 'Allow: /';
            $lines[] = 'Sitemap: '.route('website.sitemap');
            $body = implode("\n", $lines)."\n";
        }

        return response($body, 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    public function sitemap(WebsitePostService $posts): Response
    {
        $site = $this->website->published();
        abort_unless($this->website->isLive() && $site->allowsIndexing(), 404);
        $updated = $this->website->live()?->published_at?->toAtomString();
        $entries = [];

        foreach ($site->pages() as $page) {
            if (($page['status'] ?? 'published') !== 'published' || ($page['noindex'] ?? false) || ($page['hide_from_sitemap'] ?? false)) {
                continue;
            }

            $slug = trim((string) ($page['slug'] ?? ''), '/');
            $entries[] = ['loc' => url($slug === '' ? '/' : '/'.$slug), 'lastmod' => $updated];
        }

        if ($site->blogEnabled()) {
            $visible = WebsitePost::query()->visible()->where('noindex', false)->orderByDesc('published_at')->get(['slug', 'updated_at', 'published_at']);
            $entries[] = ['loc' => url('/'.$site->blogBase()), 'lastmod' => $visible->max('updated_at')?->toAtomString() ?? $updated];

            foreach (array_keys($posts->categories()) as $category) {
                $entries[] = ['loc' => url('/'.$site->blogBase().'/category/'.$category), 'lastmod' => null];
            }

            foreach ($visible as $post) {
                $entries[] = ['loc' => url('/'.$site->blogBase().'/'.$post->slug), 'lastmod' => $post->updated_at?->toAtomString()];
            }
        }

        return response()->view('website.sitemap', ['entries' => $entries], 200, ['Content-Type' => 'application/xml; charset=UTF-8', 'X-Robots-Tag' => 'noindex']);
    }

    /**
     * The blog's RSS feed (newest 30 posts), for feed readers and newsletter tools.
     */
    public function feed(): Response
    {
        $site = $this->website->published();
        abort_unless($this->website->isLive() && $site->blogEnabled(), 404);
        $posts = WebsitePost::query()->visible()->where('noindex', false)->orderByDesc('published_at')->limit(30)->get();

        return response()->view('website.feed', ['site' => $site, 'posts' => $posts], 200, ['Content-Type' => 'application/rss+xml; charset=UTF-8']);
    }

    public function enquire(Request $request, WebsiteEnquiryService $enquiries): RedirectResponse
    {
        abort_unless($this->website->isLive(), 404);
        $back = url()->previous() !== url()->current() ? url()->previous() : url('/contact');
        $path = parse_url($back, PHP_URL_PATH);
        $path = is_string($path) ? $path : '/';

        // A field people never see: a bot that fills it is thanked and ignored.
        if (filled($request->input('website'))) {
            return redirect()->to($back.'#contact')->with('website.enquiry_sent', true);
        }

        $contact = $this->website->published()->contactBlock(trim($path, '/'));
        $phone = in_array($contact['phone'] ?? 'optional', ['required', 'optional', 'hidden'], true) ? ($contact['phone'] ?? 'optional') : 'optional';

        $data = $request->validateWithBag('enquiry', [
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190'],
            'company' => ['required', 'string', 'max:160'],
            'job_title' => ['nullable', 'string', 'max:120'],
            'phone' => [$phone === 'required' ? 'required' : 'nullable', 'string', 'max:40', 'regex:/^\+?[0-9()\-\s]{6,40}$/'],
            'team_size' => ['nullable', Rule::in(array_keys(WebsiteEnquiryService::TEAM_SIZES))],
            'message' => ['nullable', 'string', 'max:2000'],
            'attribution' => ['nullable', 'string', 'max:4000'],
        ], [
            'email.required' => 'Enter your work e-mail address.',
            'company.required' => 'Enter your company\'s name.',
            'phone.regex' => 'Enter a valid phone number.',
        ], ['email' => 'work e-mail', 'team_size' => 'team size', 'job_title' => 'job title']);

        if (PersonalEmailDomains::workOnly($contact) && PersonalEmailDomains::isPersonal((string) $data['email'], PersonalEmailDomains::parse($contact['blocked_domains'] ?? null))) {
            throw ValidationException::withMessages(['email' => PersonalEmailDomains::MESSAGE])->errorBag('enquiry');
        }

        if ($phone === 'hidden') {
            unset($data['phone']);
        }

        $enquiries->submit([
            'attribution' => WebsiteEnquiryService::attribution($data['attribution'] ?? null),
            'interest' => $contact['interest'] ?? null,
        ] + $data, $request->ip(), $path);

        return redirect()->to($back.'#contact')->with('website.enquiry_sent', true);
    }

    /**
     * What a path shows: a page, the blog, a redirect from an old address, or the site's own 404. A page always wins
     * over a redirect; redirects keep the visitor's query string (campaign tags) and are not followed in preview.
     */
    private function resolve(SiteContent $site, string $slug, bool $preview, Request $request): Response|RedirectResponse
    {
        $slug = trim($slug, '/');

        if ($slug === '' || preg_match('#^'.WebsiteService::SLUG_PATTERN.'$#', $slug)) {
            $parts = explode('/', $slug);

            if ($slug !== '' && $parts[0] === $site->blogBase() && ($site->blogEnabled() || $preview)) {
                if (($response = $this->blog($site, $parts, $preview, $request)) !== null) {
                    return $response;
                }
            } elseif (($page = $site->page($slug, includeHidden: $preview)) !== null) {
                return $this->render('website.page', $site, SiteMeta::forPage($site, $page, $slug, $preview), $slug, $preview, ['page' => $page]);
            }
        }

        if (! $preview && ($redirect = $site->redirectFor('/'.$slug)) !== null) {
            $to = (string) $redirect['to'];
            $target = str_starts_with($to, '/') ? url($to) : $to;

            if (($query = $request->getQueryString()) !== null && ! str_contains($target, '?')) {
                $target .= '?'.$query;
            }

            return redirect()->away($target, (int) ($redirect['code'] ?? 301) === 302 ? 302 : 301);
        }

        abort_if($slug === '', 404);

        return $this->render('website.not-found', $site, SiteMeta::forNotFound($site), $slug, $preview)->setStatusCode(404);
    }

    /**
     * The blog's own pages: /{base}, /{base}/category/{category} and /{base}/{post}; null when there is no such page.
     *
     * @param  list<string>  $parts
     */
    private function blog(SiteContent $site, array $parts, bool $preview, Request $request): ?Response
    {
        $posts = app(WebsitePostService::class);
        $number = max(1, (int) $request->query('page', '1'));

        if (count($parts) === 1 || (count($parts) === 3 && $parts[1] === 'category')) {
            $category = count($parts) === 3 ? $parts[2] : null;
            $name = $category !== null ? $posts->categoryName($category) : null;

            if ($category !== null && $name === null) {
                return null;
            }

            $list = $posts->page($category, (int) ($site->blog()['per_page'] ?? 9), $number);

            if ($number > 1 && $list->isEmpty()) {
                return null;
            }

            return $this->render('website.blog.index', $site, SiteMeta::forBlog($site, $name, $category, $number, $preview), implode('/', $parts), $preview, [
                'posts' => $list, 'categories' => $posts->categories(), 'category' => $category, 'categoryName' => $name,
            ]);
        }

        if (count($parts) === 2) {
            $post = $preview ? $posts->findAny($parts[1]) : $posts->findVisible($parts[1]);

            if ($post === null) {
                return null;
            }

            return $this->render('website.blog.post', $site, SiteMeta::forPost($site, $post, $preview), implode('/', $parts), $preview, [
                'post' => $post, 'related' => $posts->related($post),
            ]);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  array<string, mixed>  $data
     */
    private function render(string $view, SiteContent $site, array $meta, string $slug, bool $preview, array $data = []): Response
    {
        $headers = [];

        if ($meta['indexable']) {
            $headers['X-Robots-Tag'] = 'index, follow';
        } elseif ($preview) {
            $headers['X-Robots-Tag'] = 'noindex, nofollow';
            $headers['Cache-Control'] = 'no-store';
        } elseif ($meta['noindex_page'] || ! $site->allowsIndexing()) {
            $headers['X-Robots-Tag'] = 'noindex, follow';
        }

        return response()->view($view, ['site' => $site, 'meta' => $meta, 'preview' => $preview, 'slug' => trim($slug, '/')] + $data, 200, $headers);
    }
}
