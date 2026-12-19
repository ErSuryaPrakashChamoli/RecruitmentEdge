<?php

namespace App\Services\Website;

/**
 * The website's legal pages (privacy policy, terms of service, cookie policy) and the facts they read from Website →
 * Legal details through {tokens}: {company}, {site}, {address}, {city}, {email}, {privacy_email}, {grievance_name},
 * {grievance_email}, {grievance_phone}. A fact not filled in yet reads "[to be confirmed]", so a missing detail is
 * visible rather than silently blank. These are starting drafts: legal counsel should approve them before launch.
 */
final class SiteLegal
{
    public const string PRIVACY = 'privacy-policy';

    public const string TERMS = 'terms';

    public const string COOKIES = 'cookie-policy';

    private const string PENDING = '[to be confirmed]';

    /**
     * The token values for a site.
     *
     * @return array<string, string>
     */
    public static function tokens(SiteContent $site): array
    {
        $legal = $site->section('legal');
        $value = fn (string $key, string $fallback = self::PENDING): string => trim((string) ($legal[$key] ?? '')) !== '' ? trim((string) $legal[$key]) : $fallback;
        $email = $value('email', trim((string) ($site->section('site')['contact_email'] ?? '')) ?: self::PENDING);

        return [
            '{company}' => $value('company', $site->name()),
            '{site}' => $site->name(),
            '{address}' => $value('registered_office'),
            '{city}' => $value('city'),
            '{email}' => $email,
            '{privacy_email}' => $value('privacy_email', $email),
            '{grievance_name}' => $value('grievance_name'),
            '{grievance_email}' => $value('grievance_email', $email),
            '{grievance_phone}' => $value('grievance_phone', '—'),
        ];
    }

    public static function fill(SiteContent $site, string $text): string
    {
        return strtr($text, self::tokens($site));
    }

    /**
     * Legal details still to fill in, by label.
     *
     * @return list<string>
     */
    public static function missing(SiteContent $site): array
    {
        $legal = $site->section('legal');
        $labels = ['company' => 'Company name', 'registered_office' => 'Registered office', 'city' => 'City', 'email' => 'Legal e-mail', 'grievance_name' => 'Grievance officer'];

        return array_values(array_map(fn (string $key): string => $labels[$key], array_filter(array_keys($labels), fn (string $key): bool => trim((string) ($legal[$key] ?? '')) === '')));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function pages(): array
    {
        $updated = '2026-12-18';
        $doc = fn (string $slug, string $title, string $intro, array $summary, array $sections, string $description): array => SiteDefaults::page($slug, $title, [
            SiteDefaults::block('legal', [
                'eyebrow' => 'Legal', 'title' => $title, 'intro' => $intro, 'updated' => $updated,
                'summary' => array_map(fn (string $line): array => ['text' => $line], $summary),
                'sections' => array_map(fn (array $section): array => ['heading' => $section[0], 'anchor' => $section[1], 'body' => $section[2]], $sections),
            ]),
        ], $title.' · RecruitmentEdge', $description);

        return [
            $doc(self::PRIVACY, 'Privacy policy', 'How {company} handles personal data on this website and in {site}.', [
                'We collect what you give us and what is needed to run the service.',
                'Organisations using {site} control their candidates\' data; we process it on their behalf.',
                'We never sell personal data.',
                'Write to {privacy_email} to see, correct or delete your data.',
            ], [
                ['Who we are', 'who-we-are', '{site} is a recruitment platform provided by {company}, {address}. For anything about this policy, write to {privacy_email}.'],
                ['What we collect', 'what-we-collect', "- **On this website:** what you type into our forms (such as your name, work e-mail, company and message) and, only if you accept cookies, analytics about how the site is used.\n- **In the product:** the account details of people who use {site}, and the hiring data each organisation records — requisitions, candidates, interviews, offers and joining details."],
                ['How we use it', 'how-we-use-it', "To answer enquiries, provide and secure the service, keep an audit trail, and — with your consent — measure our marketing. We do not sell personal data or use candidates' data for our own marketing."],
                ['Candidates\' data', 'candidates', 'Each organisation using {site} decides what it records about its candidates and is responsible for it; we process that data on its instructions. Candidates should contact the organisation they applied to first.'],
                ['Sharing', 'sharing', 'We share data only with service providers who help us run {site} (such as hosting and e-mail delivery), under contract, or when the law requires it.'],
                ['Keeping and deleting data', 'retention', 'We keep data only as long as needed for the purposes above or as the law requires. Enquiries can be deleted on request.'],
                ['Your rights', 'your-rights', 'You can ask to see, correct or delete your personal data, or withdraw consent, by writing to {privacy_email}.'],
                ['Grievance officer', 'grievance', '{grievance_name} · {grievance_email} · {grievance_phone}'],
            ], 'How personal data is handled on the RecruitmentEdge website and in the product: what is collected, why, how long it is kept and your choices.'),
            $doc(self::TERMS, 'Terms of service', 'The terms for using this website and {site}.', [
                'Using this website means you accept these terms.',
                'Your organisation\'s order form and agreement govern your use of {site}.',
                'Contact {email} with any questions.',
            ], [
                ['About these terms', 'about', 'These terms cover this website. Use of {site} by an organisation is governed by its order form and agreement with {company}, which take precedence over these terms.'],
                ['Using the website', 'use', 'Do not misuse the website: no attempts to break its security, overload it or scrape it, and no unlawful content in our forms.'],
                ['Accounts', 'accounts', 'People who sign in to {site} keep their credentials safe and are responsible for what happens under their account. Organisations decide who has access.'],
                ['Content and trademarks', 'content', "The website's content and the {site} name belong to {company}. You may share links to our pages."],
                ['Liability', 'liability', 'The website is provided as it is. To the extent the law allows, {company} is not liable for indirect losses arising from its use.'],
                ['Governing law', 'law', 'These terms are governed by the laws of India, and the courts at {city} have jurisdiction.'],
                ['Contact', 'contact', '{company}, {address} · {email}'],
            ], 'The terms for using the RecruitmentEdge website: acceptable use, accounts, content and trademarks, liability, governing law and how to contact us.'),
            $doc(self::COOKIES, 'Cookie policy', 'The cookies this website uses, and the choice you have.', [
                'Essential cookies keep the site and sign-in working.',
                'Analytics and advertising tools load only after you accept them.',
                'You can change your choice at any time from "Cookie settings" in the footer.',
            ], [
                ['Essential cookies', 'essential', 'Needed for the website and sign-in to work securely (for example, the session and security tokens). They cannot be switched off.'],
                ['Analytics and advertising', 'analytics', 'If we use tools such as Google Analytics, Google Tag Manager, Google Ads, the Meta pixel, the LinkedIn Insight Tag or Microsoft Clarity, they load only after you accept cookies in the banner.'],
                ['Your choice', 'choice', 'Use "Cookie settings" in the footer to change your choice. Your browser can also block or delete cookies.'],
                ['Contact', 'contact', 'Questions about cookies: {privacy_email}.'],
            ], 'Which cookies the RecruitmentEdge website uses, what each kind is for, and how to accept, refuse or change your choice at any time.'),
        ];
    }
}
