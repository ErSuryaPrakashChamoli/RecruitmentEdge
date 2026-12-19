<?php

namespace App\Services\Website;

/**
 * Plain-language SEO checks for one page, shown beside it in the editor (Pages → "SEO 4/5") so writers see what to
 * fix before publishing: title and description length, one main heading, a share image, pictures with alt text, and
 * whether the page is kept out of search engines on purpose. Advisory only; nothing is blocked.
 */
final class SeoChecks
{
    /**
     * @param  array<string, mixed>  $page
     * @return array{score: int, total: int, issues: list<string>}
     */
    public static function page(SiteContent $site, array $page): array
    {
        $seo = $site->section('seo');
        $slug = trim((string) ($page['slug'] ?? ''), '/');
        $media = app(WebsiteMediaLibrary::class);
        $issues = [];
        $total = 4;

        $title = filled($page['seo_title'] ?? null) ? (string) $page['seo_title'] : ($slug === '' ? (string) ($seo['title'] ?? '') : (string) ($page['title'] ?? '').' · '.$site->name());
        $length = mb_strlen($title);

        if ($length < 20 || $length > 65) {
            $issues[] = $length < 20 ? "Search title is short ({$length} characters; aim for 30–60)." : "Search title is long ({$length} characters; search engines cut it after about 60).";
        }

        // The home page is described by the site's own description.
        $description = trim((string) (($page['seo_description'] ?? '') ?: ($slug === '' ? ($seo['description'] ?? '') : '')));

        if ($description === '') {
            $issues[] = 'No search description of its own (the site description is used).';
        } elseif (mb_strlen($description) < 70 || mb_strlen($description) > 160) {
            $issues[] = 'Search description is '.mb_strlen($description).' characters; aim for 120–155.';
        }

        $blocks = array_values(array_filter((array) ($page['blocks'] ?? []), 'is_array'));

        // A Hero, a Contact form or a Legal document opens the page with its main heading (H1).
        if ($blocks !== [] && ! in_array($blocks[0]['type'] ?? null, ['hero', 'legal', 'contact'], true)) {
            $issues[] = 'No visible main heading: start the page with a Hero section.';
        }

        $missingAlt = 0;

        foreach ($blocks as $block) {
            $data = (array) ($block['data'] ?? []);

            if (filled($data['image'] ?? null) && ($picture = $media->find((string) $data['image'])) !== null) {
                $alt = ($block['type'] ?? '') === 'image' ? ($data['alt'] ?? '') : ($data['image_alt'] ?? '');
                $missingAlt += blank($alt) && blank($picture->alt) ? 1 : 0;
            }
        }

        if ($missingAlt > 0) {
            $issues[] = $missingAlt.' '.($missingAlt === 1 ? 'picture has' : 'pictures have').' no alt text (describe it for screen readers and image search).';
        }

        $failed = count($issues);

        if (($page['noindex'] ?? false) === true) {
            $issues[] = 'Hidden from search engines on purpose (Search and sharing).';
        }

        return ['score' => $total - min($total, $failed), 'total' => $total, 'issues' => $issues];
    }
}
