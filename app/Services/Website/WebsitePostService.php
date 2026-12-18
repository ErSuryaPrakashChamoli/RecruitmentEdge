<?php

namespace App\Services\Website;

use App\Enums\WebsitePermission;
use App\Enums\WebsitePostStatus;
use App\Models\User;
use App\Models\WebsitePost;
use DomainException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Blog posts on the public website (Website → Blog). A post is a draft until someone with "Publish blog posts" publishes
 * it; a publish date in the future schedules it. Writers ("Write blog posts") create and edit drafts only. Saving a
 * published post updates it for visitors straight away, as in every blog editor (the site-wide Publish is for pages,
 * menus and settings). Visitors see posts only while the blog is on. Every change is audited on the platform stream.
 */
final class WebsitePostService
{
    public const string SLUG_PATTERN = '[a-z0-9]+(?:-[a-z0-9]+)*';

    /**
     * Words a post address cannot be: the blog's own pages.
     */
    public const array RESERVED = ['category', 'page', 'feed', 'tag', 'search', 'author'];

    /**
     * Create (null post) or update a post from the editor's form.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws DomainException with a message for the editor
     */
    public function save(?WebsitePost $post, array $data, User $actor): WebsitePost
    {
        WebsiteAccess::authorize($actor, WebsitePermission::Blog, WebsitePermission::BlogPublish);
        $canPublish = WebsiteAccess::allows($actor, WebsitePermission::BlogPublish);

        if ($post !== null && ! $canPublish && $post->status !== WebsitePostStatus::Draft) {
            throw new DomainException('Only someone who publishes blog posts can change a published or scheduled post.');
        }

        $title = trim((string) ($data['title'] ?? ''));

        if ($title === '') {
            throw new DomainException('Give the post a title.');
        }

        $slug = trim(mb_strtolower((string) ($data['slug'] ?? '')), '/');
        $slug = $slug === '' ? Str::slug($title) : $slug;
        $this->assertSlug($slug, $post?->id);

        if ($canPublish) {
            $status = WebsitePostStatus::tryFrom((string) ($data['status'] ?? 'draft')) ?? WebsitePostStatus::Draft;
            $publishedAt = filled($data['published_at'] ?? null) ? Carbon::parse($data['published_at']) : null;
            $publishedAt = $status === WebsitePostStatus::Published ? ($publishedAt ?? $post?->published_at ?? now()) : $publishedAt;
            $featured = (bool) ($data['featured'] ?? false);
        } else {
            $status = $post?->status ?? WebsitePostStatus::Draft;
            $publishedAt = $post?->published_at;
            $featured = (bool) ($post?->featured ?? false);
        }

        if ($post !== null && ! WebsiteAccess::allows($actor, WebsitePermission::Seo)) {
            foreach (['seo_title', 'seo_description', 'noindex'] as $field) {
                $data[$field] = $post->{$field};
            }
        }

        $tags = collect(is_array($data['tags'] ?? null) ? $data['tags'] : explode(',', (string) ($data['tags'] ?? '')))
            ->map(fn (mixed $tag): string => mb_substr(trim((string) $tag), 0, 40))->filter()->unique()->take(12)->values()->all();

        $before = $post === null ? null : $post->only(['title', 'slug']) + ['status' => $post->status?->value];
        $post ??= new WebsitePost(['created_by' => $actor->id]);
        $post->fill([
            'slug' => $slug,
            'title' => mb_substr($title, 0, 160),
            'excerpt' => self::text($data['excerpt'] ?? null, 400),
            'body' => filled($data['body'] ?? null) ? mb_substr((string) $data['body'], 0, 100000) : null,
            'cover' => self::text($data['cover'] ?? null, 64),
            'category' => self::text($data['category'] ?? null, 60),
            'tags' => $tags === [] ? null : $tags,
            'author_name' => self::text($data['author_name'] ?? null, 80),
            'author_role' => self::text($data['author_role'] ?? null, 80),
            'status' => $status,
            'published_at' => $publishedAt,
            'featured' => $featured,
            'seo_title' => self::text($data['seo_title'] ?? null, 70),
            'seo_description' => self::text($data['seo_description'] ?? null, 170),
            'noindex' => (bool) ($data['noindex'] ?? false),
            'updated_by' => $actor->id,
        ]);
        $created = ! $post->exists;
        $post->save();

        WebsiteAudit::record($actor, $post, $created ? 'website_post_created' : 'website_post_updated', $created ? null : $before, ['title' => $post->title, 'slug' => $post->slug, 'state' => $post->stateLabel()]);

        return $post;
    }

    /**
     * Publish now (or keep the scheduled date), or take a post back to draft.
     */
    public function setStatus(WebsitePost $post, WebsitePostStatus $status, User $actor): void
    {
        WebsiteAccess::authorize($actor, WebsitePermission::BlogPublish);
        $post->forceFill([
            'status' => $status,
            'published_at' => $status === WebsitePostStatus::Published ? ($post->published_at ?? now()) : $post->published_at,
            'updated_by' => $actor->id,
        ])->save();

        WebsiteAudit::record($actor, $post, $status === WebsitePostStatus::Published ? 'website_post_published' : 'website_post_unpublished', null, ['title' => $post->title, 'state' => $post->stateLabel()]);
    }

    public function delete(WebsitePost $post, User $actor): void
    {
        WebsiteAccess::authorize($actor, WebsitePermission::BlogPublish);
        WebsiteAudit::record($actor, $post, 'website_post_deleted', ['title' => $post->title, 'slug' => $post->slug], null);
        $post->delete();
    }

    /**
     * A copy of a post as a new draft.
     */
    public function duplicate(WebsitePost $post, User $actor): WebsitePost
    {
        $slug = $post->slug.'-copy';

        for ($n = 2; WebsitePost::query()->where('slug', $slug)->exists(); $n++) {
            $slug = $post->slug.'-copy-'.$n;
        }

        return $this->save(null, ['title' => $post->title.' (copy)', 'slug' => $slug, 'status' => 'draft', 'published_at' => null] + $post->only([
            'excerpt', 'body', 'cover', 'category', 'tags', 'author_name', 'author_role', 'seo_title', 'seo_description', 'noindex',
        ]), $actor);
    }

    /**
     * @throws DomainException
     */
    public function assertSlug(string $slug, ?int $ignoreId = null): void
    {
        if (! preg_match('/^'.self::SLUG_PATTERN.'$/', $slug) || mb_strlen($slug) > 120) {
            throw new DomainException('Use lower-case letters, numbers and hyphens for the post address (e.g. structured-interviews-guide).');
        }

        if (in_array($slug, self::RESERVED, true)) {
            throw new DomainException("“{$slug}” is one of the blog's own pages; choose another address.");
        }

        if (WebsitePost::query()->where('slug', $slug)->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))->exists()) {
            throw new DomainException("Another post already uses “{$slug}”.");
        }
    }

    /**
     * @return Collection<int, WebsitePost> every post for the editor, newest first
     */
    public function forEditor(string $filter = 'all', ?string $search = null): Collection
    {
        return WebsitePost::query()->with('editor')
            ->when($filter === 'draft', fn ($query) => $query->where('status', WebsitePostStatus::Draft->value))
            ->when($filter === 'published', fn ($query) => $query->visible())
            ->when($filter === 'scheduled', fn ($query) => $query->where('status', WebsitePostStatus::Published->value)->where('published_at', '>', now()))
            ->when(filled($search), fn ($query) => $query->where(fn ($where) => $where->where('title', 'like', '%'.$search.'%')->orWhere('category', 'like', '%'.$search.'%')))
            ->orderByRaw('published_at IS NULL DESC')->orderByDesc('published_at')->orderByDesc('id')->get();
    }

    /**
     * @return LengthAwarePaginator<int, WebsitePost>
     */
    public function page(?string $categorySlug, int $perPage, int $page = 1): LengthAwarePaginator
    {
        $query = WebsitePost::query()->visible()->orderByDesc('featured')->orderByDesc('published_at')->orderByDesc('id');

        if ($categorySlug !== null) {
            $query->where('category', $this->categoryName($categorySlug) ?? '__none__');
        }

        return $query->paginate(max(1, min(48, $perPage)), ['*'], 'page', max(1, $page));
    }

    /**
     * @return Collection<int, WebsitePost>
     */
    public function latest(int $count, ?string $category = null): Collection
    {
        return WebsitePost::query()->visible()
            ->when(filled($category), fn ($query) => $query->where('category', $category))
            ->orderByDesc('published_at')->orderByDesc('id')->limit(max(1, min(12, $count)))->get();
    }

    public function findVisible(string $slug): ?WebsitePost
    {
        return WebsitePost::query()->visible()->where('slug', $slug)->first();
    }

    public function findAny(string $slug): ?WebsitePost
    {
        return WebsitePost::query()->where('slug', $slug)->first();
    }

    /**
     * @return Collection<int, WebsitePost> other visible posts, the same category first
     */
    public function related(WebsitePost $post, int $count = 3): Collection
    {
        $same = WebsitePost::query()->visible()->whereKeyNot($post->id)
            ->when(filled($post->category), fn ($query) => $query->where('category', $post->category))
            ->orderByDesc('published_at')->limit($count)->get();

        if ($same->count() >= $count) {
            return $same;
        }

        return $same->concat(WebsitePost::query()->visible()->whereKeyNot($post->id)->whereNotIn('id', $same->pluck('id'))
            ->orderByDesc('published_at')->limit($count - $same->count())->get());
    }

    /**
     * @return array<string, array{name: string, count: int}> visible categories by slug
     */
    public function categories(): array
    {
        return WebsitePost::query()->visible()->whereNotNull('category')->get(['category'])
            ->groupBy('category')
            ->mapWithKeys(fn (Collection $posts, string $name): array => [Str::slug($name) => ['name' => $name, 'count' => $posts->count()]])
            ->sortKeys()->all();
    }

    /**
     * @return list<string> every category name used, for the editor's suggestions
     */
    public function categoryNames(): array
    {
        return WebsitePost::query()->whereNotNull('category')->distinct()->orderBy('category')->pluck('category')->all();
    }

    public function categoryName(string $slug): ?string
    {
        return $this->categories()[$slug]['name'] ?? null;
    }

    private static function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
