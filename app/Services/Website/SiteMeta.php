<?php

namespace App\Services\Website;

use App\Models\WebsitePost;
use Illuminate\Support\Str;

/**
 * What a public page tells browsers, search engines and social networks: title, description, canonical address,
 * robots rule, share image and structured data (schema.org JSON-LD: the organisation and site on the home page,
 * breadcrumbs, FAQs from question-and-answer sections, blog articles). Rendered by website/layout.blade.php.
 *
 * A page says "index" only when it is not a preview, search engines are allowed (Website → Search engines, and the
 * server's website.indexing switch) and the page or post is not marked "hide from search engines".
 */
final class SiteMeta
{
    /**
     * In public/: 1200 × 630, the size the social networks ask for.
     */
    private const string SHARE_IMAGE = 'website-share.png';

    /**
     * @param  array<string, mixed>  $page
     * @return array<string, mixed>
     */
    public static function forPage(SiteContent $site, array $page, string $slug, bool $preview): array
    {
        $seo = $site->section('seo');
        $isHome = $slug === '';
        $title = filled($page['seo_title'] ?? null) ? (string) $page['seo_title'] : ($isHome ? (string) ($seo['title'] ?: $site->name()) : (string) ($page['title'] ?? $site->name()));
        $description = filled($page['seo_description'] ?? null) ? (string) $page['seo_description'] : (string) ($seo['description'] ?? '');

        $jsonld = $isHome
            ? [self::organization($site), ['@context' => 'https://schema.org', '@type' => 'WebSite', 'name' => $site->name(), 'url' => url('/')]]
            : [self::breadcrumbs($site, $slug, (string) ($page['title'] ?? ''))];

        $faqs = [];

        foreach ((array) ($page['blocks'] ?? []) as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'faq') {
                foreach ((array) ($block['data']['items'] ?? []) as $item) {
                    if (is_array($item) && filled($item['question'] ?? null) && filled($item['answer'] ?? null)) {
                        $faqs[] = ['@type' => 'Question', 'name' => (string) $item['question'], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => (string) $item['answer']]];
                    }
                }
            }
        }

        if ($faqs !== []) {
            $jsonld[] = ['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $faqs];
        }

        return self::base($site, [
            'title' => $isHome || filled($page['seo_title'] ?? null) ? $title : $title.' · '.$site->name(),
            'description' => $description,
            'canonical' => self::canonical($page['canonical'] ?? null) ?? url($isHome ? '/' : '/'.$slug),
            'indexable' => ! $preview && $site->allowsIndexing() && ! ($page['noindex'] ?? false),
            'noindex_page' => (bool) ($page['noindex'] ?? false),
            'image' => self::shareImage($site, $page['share_image'] ?? null),
            'type' => 'website',
            'jsonld' => $jsonld,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function forPost(SiteContent $site, WebsitePost $post, bool $preview): array
    {
        $blog = $site->blog();
        $url = url('/'.$site->blogBase().'/'.$post->slug);
        $image = self::shareImage($site, $post->cover);
        $description = (string) ($post->seo_description ?: $post->excerpt ?: Str::limit(trim(strip_tags(Str::markdown((string) $post->body, ['html_input' => 'escape']))), 160));
        $publisher = ['@type' => 'Organization', 'name' => self::orgName($site)];

        if (($logo = self::image($site->section('site')['logo'] ?? null)) !== null) {
            $publisher['logo'] = ['@type' => 'ImageObject', 'url' => $logo];
        }

        $article = array_filter([
            '@context' => 'https://schema.org', '@type' => 'BlogPosting',
            'headline' => Str::limit($post->title, 110, ''), 'description' => $description, 'image' => $image,
            'datePublished' => $post->published_at?->toAtomString(), 'dateModified' => $post->updated_at?->toAtomString(),
            'author' => filled($post->author_name) ? ['@type' => 'Person', 'name' => $post->author_name] : $publisher,
            'publisher' => $publisher, 'mainEntityOfPage' => $url,
            'keywords' => $post->tags ? implode(', ', $post->tags) : null,
            'articleSection' => $post->category,
        ], fn (mixed $value): bool => $value !== null && $value !== '');

        return self::base($site, [
            'title' => ($post->seo_title ?: $post->title).' · '.$site->name(),
            'description' => $description,
            'canonical' => $url,
            'indexable' => ! $preview && $site->allowsIndexing() && ! $post->noindex,
            'noindex_page' => $post->noindex,
            'image' => $image,
            'type' => 'article',
            'published_time' => $post->published_at?->toAtomString(),
            'modified_time' => $post->updated_at?->toAtomString(),
            'jsonld' => [$article, self::trail([[(string) ($blog['eyebrow'] ?: 'Blog'), url('/'.$site->blogBase())], [$post->title, $url]])],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function forBlog(SiteContent $site, ?string $categoryName, ?string $categorySlug, int $page, bool $preview): array
    {
        $blog = $site->blog();
        $path = '/'.$site->blogBase().($categorySlug !== null ? '/category/'.$categorySlug : '');
        $title = $categoryName !== null ? $categoryName.' · '.($blog['eyebrow'] ?: 'Blog') : (string) ($blog['title'] ?: 'Blog');
        $trail = [[(string) ($blog['eyebrow'] ?: 'Blog'), url('/'.$site->blogBase())]];

        if ($categoryName !== null) {
            $trail[] = [$categoryName, url($path)];
        }

        return self::base($site, [
            'title' => $title.($page > 1 ? ' · page '.$page : '').' · '.$site->name(),
            'description' => (string) ($blog['intro'] ?? ''),
            'canonical' => url($path).($page > 1 ? '?page='.$page : ''),
            'indexable' => ! $preview && $site->allowsIndexing(),
            'noindex_page' => false,
            'image' => self::shareImage($site),
            'type' => 'website',
            'jsonld' => [self::trail($trail)],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function forNotFound(SiteContent $site): array
    {
        return self::base($site, [
            'title' => (string) ($site->section('site')['not_found_title'] ?: 'Page not found').' · '.$site->name(),
            'description' => '', 'canonical' => null, 'indexable' => false, 'noindex_page' => true, 'image' => null, 'type' => 'website', 'jsonld' => [],
        ]);
    }

    /**
     * An absolute address for a picture in the media library, or null.
     */
    public static function image(?string $key): ?string
    {
        return filled($key) ? app(WebsiteMediaLibrary::class)->url((string) $key) : null;
    }

    /**
     * The picture shown when a page is shared: its own, else the site's, else the built-in one — so a link posted on
     * LinkedIn, WhatsApp or X always carries a picture.
     */
    private static function shareImage(SiteContent $site, ?string $key = null): string
    {
        return self::image($key) ?? self::image($site->section('seo')['share_image'] ?? null) ?? asset(self::SHARE_IMAGE);
    }

    /**
     * JSON-LD as a safe <script> body: no "</script>" break-out, no HTML specials.
     *
     * @param  array<string, mixed>  $data
     */
    public static function json(array $data): string
    {
        return (string) json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * An editor's canonical override: a site path or an https address, else null.
     */
    private static function canonical(mixed $value): ?string
    {
        $value = trim((string) $value);

        if ($value === '' || ! SiteLink::isAllowed($value)) {
            return null;
        }

        if (str_starts_with($value, '/')) {
            return url($value);
        }

        return preg_match('~^https?://~i', $value) ? $value : null;
    }

    private static function orgName(SiteContent $site): string
    {
        return (string) ($site->section('seo')['org_name'] ?: $site->name());
    }

    /**
     * @return array<string, mixed>
     */
    private static function organization(SiteContent $site): array
    {
        $info = $site->section('site');
        $organization = ['@context' => 'https://schema.org', '@type' => 'Organization', 'name' => self::orgName($site), 'url' => url('/')];

        if (($logo = self::image($info['logo'] ?? null)) !== null) {
            $organization['logo'] = $logo;
        }

        $profiles = collect((array) ($site->section('footer')['social'] ?? []))->pluck('url')->filter(fn (mixed $url): bool => is_string($url) && preg_match('~^https://~i', $url) === 1)->values()->all();

        if ($profiles !== []) {
            $organization['sameAs'] = $profiles;
        }

        $contact = array_filter(['@type' => 'ContactPoint', 'contactType' => 'sales', 'email' => $info['contact_email'] ?? null, 'telephone' => $info['contact_phone'] ?? null]);

        if (count($contact) > 2) {
            $organization['contactPoint'] = $contact;
        }

        return $organization;
    }

    /**
     * @return array<string, mixed> Home → each parent that is a page → this page
     */
    private static function breadcrumbs(SiteContent $site, string $slug, string $title): array
    {
        $parts = explode('/', $slug);
        $trail = [];

        for ($i = 1; $i < count($parts); $i++) {
            $parent = implode('/', array_slice($parts, 0, $i));
            $trail[] = [(string) ($site->page($parent)['title'] ?? Str::headline($parts[$i - 1])), url('/'.$parent)];
        }

        $trail[] = [$title !== '' ? $title : Str::headline((string) end($parts)), url('/'.$slug)];

        return self::trail($trail);
    }

    /**
     * @param  list<array{0: string, 1: string}>  $trail
     * @return array<string, mixed>
     */
    private static function trail(array $trail): array
    {
        $items = [['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => url('/')]];

        foreach ($trail as $n => [$name, $url]) {
            $items[] = ['@type' => 'ListItem', 'position' => $n + 2, 'name' => $name, 'item' => $url];
        }

        return ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $items];
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    private static function base(SiteContent $site, array $meta): array
    {
        $seo = $site->section('seo');
        $info = $site->section('site');

        return $meta + [
            'site_name' => $site->name(),
            'lang' => $site->lang(),
            'locale' => str_replace('-', '_', $site->lang()),
            'x_handle' => filled($seo['x_handle'] ?? null) && preg_match('/^[A-Za-z0-9_]{1,15}$/', (string) $seo['x_handle']) ? '@'.$seo['x_handle'] : null,
            'verifications' => $site->verifications(),
            'favicon' => filled($info['favicon'] ?? null) ? app(WebsiteMediaLibrary::class)->find((string) $info['favicon']) : null,
            'published_time' => $meta['published_time'] ?? null,
            'modified_time' => $meta['modified_time'] ?? null,
        ];
    }
}
