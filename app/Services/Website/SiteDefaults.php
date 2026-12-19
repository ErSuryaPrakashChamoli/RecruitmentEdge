<?php

namespace App\Services\Website;

/**
 * The public website's built-in content: the whole site as one document. Visitors see it until the first publish;
 * the editor's first draft starts from it; SiteContent fills keys a stored revision lacks (fields added later) from
 * here. Everything is editable in the CMS. No customer names, testimonials, logos or statistics are invented here:
 * every figure is a fact about the product, and anything like a customer quote is left for the team to add.
 *
 * Document shape (every key optional in storage):
 *  site          enabled, name, tagline, contact_email, contact_phone, logo, logo_on_dark, favicon, not_found_title,
 *                not_found_text
 *  announcement  enabled, badge, text, link_label, link_url
 *  header        sign_in_label, cta_label, cta_url, trial_label, menus[] {label, url, columns[] {heading, links[]
 *                {label, description, url, icon, hue, badge}}, feature {enabled, eyebrow, title, text, cta_label,
 *                cta_url}, footer_text, footer_link_label, footer_link_url}
 *  pages[]       {slug ('' = home), title, status (published|hidden), seo_title, seo_description, share_image,
 *                canonical, noindex, hide_from_sitemap, blocks[] {type, data}}
 *  footer        blurb, columns[] {heading, links[] {label, url}}, legal, legal_links[] {label, url}, social[]
 *                {network, url}
 *  sign_in       brand_name, brand_logo, eyebrow, headline, highlight, text, banner, notice_enabled, notice_tone,
 *                notice_text, help_label, help_url (the staff sign-in page)
 *  seo           title, description, allow_indexing, share_image, x_handle, org_name, lang, verify_*
 *  marketing     ga4_id, gtm_id, google_ads_id, meta_pixel_id, linkedin_partner_id, clarity_id, consent
 *                (ask|notice|off), consent_text, consent_accept, consent_reject, consent_link_label, consent_link_url
 *  blog          enabled, base, eyebrow, title, intro, per_page, show_author, cta_heading, cta_text, cta_label, cta_url
 *  redirects[]   {from, to, code (301|302), note}
 *  legal         company, registered_office, city, email, privacy_email, grievance_name, grievance_email,
 *                grievance_phone (read by the legal pages through {tokens})
 */
final class SiteDefaults
{
    /**
     * Section types a page can hold, with their labels (the editor's builder uses the same keys).
     */
    public const array BLOCKS = [
        'hero' => 'Hero',
        'journey' => 'Hiring lifecycle',
        'features' => 'Feature grid',
        'spotlight' => 'Spotlight',
        'stats' => 'Figures',
        'steps' => 'Steps',
        'pricing' => 'Pricing plans',
        'quote' => 'Quote',
        'faq' => 'Questions and answers',
        'text' => 'Text',
        'contact' => 'Contact form',
        'cta' => 'Call to action',
        'image' => 'Picture',
        'video' => 'Video',
        'posts' => 'Latest blog posts',
        'logos' => 'Customer names',
        'legal' => 'Legal document',
    ];

    /**
     * Illustrations a hero, spotlight or menu card can show (drawn in HTML and CSS, no image files).
     */
    public const array VISUALS = [
        'pipeline' => 'Candidate pipeline',
        'requisition' => 'Requisition approvals',
        'careers' => 'Career site and job boards',
        'sourcing' => 'Talent pool',
        'interviews' => 'Interview schedule',
        'offer' => 'Offer letter',
        'handover' => 'Hand-over to HumIQ HCM',
        'portal' => 'Candidate portal',
        'automation' => 'Automation rule',
        'intelligence' => 'AI insights',
        'analytics' => 'Hiring funnel',
        'incentives' => 'Targets and incentives',
        'security' => 'Security and audit',
        'orbit' => 'Orbit (abstract)',
        'none' => 'No illustration',
    ];

    /**
     * Starting points for a new page (Pages → Add page): label => [description, blocks].
     *
     * @return array<string, array{label: string, description: string, blocks: list<array<string, mixed>>}>
     */
    public static function templates(): array
    {
        $cta = self::block('cta', ['heading' => 'See RecruitmentEdge with your own hiring process', 'text' => 'A walkthrough shaped around how your team hires today.', 'primary_label' => 'Book a demo', 'primary_url' => '/contact', 'secondary_label' => '', 'secondary_url' => '']);

        return [
            'landing' => [
                'label' => 'Campaign landing page',
                'description' => 'For ads and social campaigns: a focused hero, three benefits, proof points, questions and one call to action.',
                'blocks' => [
                    self::block('hero', ['eyebrow' => 'Campaign', 'title' => 'Your campaign headline', 'highlight' => 'in a few strong words.', 'text' => 'One or two sentences on what the visitor gets and why now.', 'primary_label' => 'Book a demo', 'primary_url' => '/contact', 'secondary_label' => '', 'secondary_url' => '', 'visual' => 'pipeline', 'tone' => 'ink', 'chips' => [['text' => 'First benefit'], ['text' => 'Second benefit']]]),
                    self::block('features', ['eyebrow' => '', 'heading' => 'Why teams choose it', 'text' => '', 'columns' => '3', 'tone' => 'light', 'items' => [
                        ['icon' => 'bolt', 'hue' => 'teal', 'title' => 'First benefit', 'text' => 'Explain the benefit in one sentence.', 'url' => ''],
                        ['icon' => 'shield-check', 'hue' => 'navy', 'title' => 'Second benefit', 'text' => 'Explain the benefit in one sentence.', 'url' => ''],
                        ['icon' => 'sparkles', 'hue' => 'mint', 'title' => 'Third benefit', 'text' => 'Explain the benefit in one sentence.', 'url' => ''],
                    ]]),
                    self::block('faq', ['heading' => 'Questions, answered', 'text' => '', 'items' => [['question' => 'A question visitors ask', 'answer' => 'A short, direct answer.']]]),
                    $cta,
                ],
            ],
            'feature' => [
                'label' => 'Feature page',
                'description' => 'One product area: hero, what you get, a spotlight and a call to action.',
                'blocks' => [
                    self::block('hero', ['eyebrow' => 'Product', 'title' => 'Feature headline', 'highlight' => 'that says the outcome.', 'text' => 'What it does and who it is for.', 'primary_label' => 'Book a demo', 'primary_url' => '/contact', 'secondary_label' => 'See pricing', 'secondary_url' => '/pricing', 'visual' => 'pipeline', 'tone' => 'ink', 'chips' => []]),
                    self::block('features', ['eyebrow' => '', 'heading' => 'What you get', 'text' => '', 'columns' => '3', 'tone' => 'light', 'items' => []]),
                    self::block('spotlight', ['eyebrow' => 'Why it matters', 'heading' => 'The difference it makes', 'text' => '', 'bullets' => [], 'visual' => 'analytics', 'reverse' => true, 'hue' => 'teal', 'cta_label' => '', 'cta_url' => '']),
                    $cta,
                ],
            ],
            'event' => [
                'label' => 'Webinar or event',
                'description' => 'Date, agenda, speakers and a registration form that lands in Enquiries.',
                'blocks' => [
                    self::block('hero', ['eyebrow' => 'Live webinar · date and time', 'title' => 'Event title', 'highlight' => '', 'text' => 'What attendees will learn.', 'primary_label' => 'Register', 'primary_url' => '#contact', 'secondary_label' => '', 'secondary_url' => '', 'visual' => 'none', 'tone' => 'ink', 'chips' => []]),
                    self::block('steps', ['eyebrow' => 'Agenda', 'heading' => 'What we will cover', 'text' => '', 'items' => [['title' => 'First topic', 'text' => ''], ['title' => 'Second topic', 'text' => ''], ['title' => 'Questions and answers', 'text' => '']]]),
                    self::block('contact', ['eyebrow' => 'Register', 'heading' => 'Save your seat', 'text' => 'We will send the joining link to your work e-mail.', 'points' => [], 'success' => 'You are registered — the joining link is on its way.', 'work_email_only' => true, 'phone' => 'optional', 'interest' => 'Webinar']),
                ],
            ],
            'article' => [
                'label' => 'Simple text page',
                'description' => 'A heading and formatted text — for guides, announcements or careers at MarkEdge.',
                'blocks' => [
                    self::block('hero', ['eyebrow' => '', 'title' => 'Page title', 'highlight' => '', 'text' => '', 'primary_label' => '', 'primary_url' => '', 'secondary_label' => '', 'secondary_url' => '', 'visual' => 'none', 'tone' => 'light', 'chips' => []]),
                    self::block('text', ['heading' => '', 'body' => 'Write here. Use ## for headings and - for lists.']),
                ],
            ],
            'blank' => [
                'label' => 'Blank page',
                'description' => 'Start with a hero and add sections yourself.',
                'blocks' => [
                    self::block('hero', ['eyebrow' => '', 'title' => 'Page title', 'highlight' => '', 'text' => '', 'primary_label' => '', 'primary_url' => '', 'secondary_label' => '', 'secondary_url' => '', 'visual' => 'none', 'tone' => 'ink', 'chips' => []]),
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function content(): array
    {
        return [
            'site' => [
                'enabled' => true,
                'name' => 'RecruitmentEdge',
                'tagline' => 'The hiring lifecycle, from requisition to employee',
                'contact_email' => '',
                'contact_phone' => '',
                'logo' => '',
                'logo_on_dark' => '',
                'favicon' => '',
                'not_found_title' => 'We could not find that page',
                'not_found_text' => 'The address may be mistyped, or the page has moved. Try one of these instead.',
            ],
            'announcement' => [
                'enabled' => true,
                'badge' => 'New',
                'text' => 'Joined candidates now hand over to HumIQ HCM as employees — no retyping between hiring and HR.',
                'link_label' => 'See how it works',
                'link_url' => '/product/joining',
            ],
            'header' => [
                'sign_in_label' => 'Sign in',
                'cta_label' => 'Book a demo',
                'cta_url' => '/contact',
                'trial_label' => 'Start free trial',
                'menus' => self::menus(),
            ],
            'pages' => self::pages(),
            'footer' => self::footer(),
            // The left side of the staff sign-in page: the same opening as the home page's hero.
            'sign_in' => [
                'brand_name' => 'HumIQ',
                'brand_logo' => '',
                'eyebrow' => 'Recruitment · Hiring · Joining',
                'headline' => 'Hire with clarity,',
                'highlight' => 'from requisition to day one.',
                'text' => 'RecruitmentEdge runs your whole hiring lifecycle in one place, then hands every new joiner to HumIQ HCM as an employee.',
                'banner' => '',
                'notice_enabled' => false,
                'notice_tone' => 'info',
                'notice_text' => '',
                'help_label' => '',
                'help_url' => '',
            ],
            'seo' => [
                'title' => 'RecruitmentEdge — hiring software from requisition to employee',
                'description' => 'Hiring software for the whole lifecycle: requisitions, job posting, referrals, pipelines, interviews, offers and joining, with hand-over to HumIQ HCM.',
                'allow_indexing' => true,
                'share_image' => '',
                'x_handle' => '',
                'org_name' => 'MarkEdge Technologies',
                'lang' => 'en',
                'verify_google' => '',
                'verify_bing' => '',
                'verify_yandex' => '',
                'verify_pinterest' => '',
                'verify_facebook' => '',
            ],
            'marketing' => [
                'ga4_id' => '',
                'gtm_id' => '',
                'google_ads_id' => '',
                'meta_pixel_id' => '',
                'linkedin_partner_id' => '',
                'clarity_id' => '',
                'consent' => 'ask',
                'consent_text' => 'We use cookies to see how the site is used and to measure our advertising. Nothing loads until you say yes.',
                'consent_accept' => 'Accept',
                'consent_reject' => 'No thanks',
                'consent_link_label' => 'Cookie policy',
                'consent_link_url' => '/cookie-policy',
            ],
            'blog' => [
                'enabled' => true,
                'base' => 'blog',
                'eyebrow' => 'Blog',
                'title' => 'Ideas for hiring teams',
                'intro' => 'Practical notes on requisitions, sourcing, interviews, offers and running recruitment well.',
                'per_page' => 9,
                'show_author' => true,
                'cta_heading' => 'See RecruitmentEdge with your own hiring process',
                'cta_text' => 'A walkthrough shaped around how your team hires today.',
                'cta_label' => 'Book a demo',
                'cta_url' => '/contact',
            ],
            'redirects' => [],
            'legal' => [
                'company' => 'MarkEdge Technologies',
                'registered_office' => '',
                'city' => '',
                'email' => '',
                'privacy_email' => '',
                'grievance_name' => '',
                'grievance_email' => '',
                'grievance_phone' => '',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{type: string, data: array<string, mixed>}
     */
    public static function block(string $type, array $data): array
    {
        return ['type' => $type, 'data' => $data];
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     * @return array<string, mixed>
     */
    public static function page(string $slug, string $title, array $blocks, string $seoTitle = '', string $seoDescription = ''): array
    {
        return ['slug' => $slug, 'title' => $title, 'status' => 'published', 'seo_title' => $seoTitle, 'seo_description' => $seoDescription, 'blocks' => $blocks];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function menus(): array
    {
        $modules = SiteCatalogue::modules();
        $link = fn (string $slug): array => ['label' => $modules[$slug]['title'], 'description' => $modules[$slug]['menu'], 'url' => "/product/{$slug}", 'icon' => $modules[$slug]['icon'], 'hue' => $modules[$slug]['hue'], 'badge' => ''];
        $plain = fn (string $label, string $description, string $url, string $icon, string $hue): array => ['label' => $label, 'description' => $description, 'url' => $url, 'icon' => $icon, 'hue' => $hue, 'badge' => ''];
        $menu = fn (string $label, string $url, array $columns, array $feature = [], array $footer = ['', '', '']): array => [
            'label' => $label, 'url' => $url, 'columns' => $columns, 'feature' => $feature + ['enabled' => false],
            'footer_text' => $footer[0], 'footer_link_label' => $footer[1], 'footer_link_url' => $footer[2],
        ];

        return [
            $menu('Product', '/product', [
                ['heading' => 'Plan & attract', 'links' => array_map($link, ['requisitions', 'job-distribution', 'sourcing', 'candidate-experience'])],
                ['heading' => 'Select & hire', 'links' => array_map($link, ['pipeline', 'interviews', 'offers', 'joining'])],
                ['heading' => 'Run & improve', 'links' => array_map($link, ['automation', 'intelligence', 'analytics', 'performance'])],
            ], [
                'enabled' => true, 'eyebrow' => 'One connected lifecycle', 'title' => 'From requisition to employee',
                'text' => 'Every step of hiring in the order it happens, ending with the hand-over to HumIQ HCM.',
                'cta_label' => 'Explore the product', 'cta_url' => '/product',
            ], ['Connects to job boards, calendars, video and HumIQ HCM.', 'Integrations & API', '/product/integrations']),
            $menu('Solutions', '/solutions', []),
            $menu('Pricing', '/pricing', []),
            $menu('Resources', '/blog', [
                ['heading' => 'Learn', 'links' => [
                    $plain('Blog', 'Ideas for hiring teams', '/blog', 'newspaper', 'teal'),
                    $plain('Security & trust', 'How we protect hiring data', '/security', 'shield-check', 'navy'),
                    $plain('Integrations & API', 'HumIQ HCM, job boards and more', '/product/integrations', 'puzzle-piece', 'slate'),
                ]],
                ['heading' => 'Company', 'links' => [
                    $plain('About us', 'Why we build RecruitmentEdge', '/about', 'heart', 'coral'),
                    $plain('Talk to sales', 'Book a walkthrough', '/contact', 'chat-bubble-left-right', 'mint'),
                ]],
            ]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function footer(): array
    {
        $link = fn (string $label, string $url): array => ['label' => $label, 'url' => $url];
        $modules = SiteCatalogue::modules();

        return [
            'blurb' => 'RecruitmentEdge runs hiring from the first requisition to the new employee\'s first day — and hands every joiner to HumIQ HCM.',
            'columns' => [
                ['heading' => 'Hiring lifecycle', 'links' => array_values(array_map(fn (string $slug): array => $link($modules[$slug]['title'], "/product/{$slug}"), array_keys(SiteCatalogue::lifecycle())))],
                ['heading' => 'Platform', 'links' => [$link('EDGE Intelligence', '/product/intelligence'), $link('Automation & messaging', '/product/automation'), $link('Reports & analytics', '/product/analytics'), $link('Targets & incentives', '/product/performance'), $link('Integrations & API', '/product/integrations'), $link('Security & trust', '/security')]],
                ['heading' => 'Company', 'links' => [$link('About us', '/about'), $link('Solutions', '/solutions'), $link('Pricing', '/pricing'), $link('Blog', '/blog'), $link('Talk to sales', '/contact')]],
            ],
            'legal' => '© {year} {company}. All rights reserved.',
            'legal_links' => [$link('Privacy policy', '/privacy-policy'), $link('Terms of service', '/terms'), $link('Cookie policy', '/cookie-policy')],
            'social' => [],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function pages(): array
    {
        $pages = [self::home(), self::productOverview(), self::solutions(), self::pricing(), self::security(), self::about(), self::contact()];

        foreach (SiteCatalogue::modules() as $slug => $module) {
            $pages[] = self::modulePage($slug, $module);
        }

        array_push($pages, ...SiteLegal::pages());

        return $pages;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function journeyItems(): array
    {
        return array_values(array_map(fn (string $slug, array $module): array => [
            'title' => $module['title'], 'text' => $module['menu'], 'icon' => $module['icon'], 'url' => "/product/{$slug}",
        ], array_keys(SiteCatalogue::lifecycle()), SiteCatalogue::lifecycle()));
    }

    /**
     * @return array<string, mixed>
     */
    private static function home(): array
    {
        $modules = SiteCatalogue::modules();
        $tile = fn (string $slug): array => ['icon' => $modules[$slug]['icon'], 'hue' => $modules[$slug]['hue'], 'title' => $modules[$slug]['title'], 'text' => $modules[$slug]['intro'], 'url' => "/product/{$slug}"];

        return self::page('', 'Home', [
            self::block('hero', [
                'eyebrow' => 'Recruitment · Hiring · Joining',
                'title' => 'Hire with clarity,',
                'highlight' => 'from requisition to day one.',
                'text' => 'RecruitmentEdge runs your whole hiring lifecycle in one place — approved requisitions, job posts and referrals, pipelines and interviews, offers and joining — then hands every new joiner to HumIQ HCM as an employee.',
                'primary_label' => 'Book a demo', 'primary_url' => '/contact',
                'secondary_label' => 'Explore the product', 'secondary_url' => '/product',
                'visual' => 'orbit', 'tone' => 'ink',
                'chips' => [['text' => 'One record from application to employee'], ['text' => 'Multi-factor sign-in and a full audit trail'], ['text' => 'Job boards, calendars and video built in']],
            ]),
            self::block('journey', [
                'eyebrow' => 'One connected lifecycle',
                'heading' => 'Every step of hiring, in the order it happens',
                'text' => 'Each stage hands over to the next with nothing retyped, so a position can be followed from the day it is requested to the day it is filled.',
                'items' => self::journeyItems(),
            ]),
            self::block('spotlight', [
                'eyebrow' => 'Pipeline', 'heading' => 'A pipeline every recruiter can read at a glance',
                'text' => 'Candidates move through the stages your process defines. Follow-ups, stalled applications and the next best action surface on their own.',
                'bullets' => [['text' => 'Configurable stages per role type'], ['text' => 'Rejection reasons that make reports meaningful'], ['text' => 'Duplicate applicants caught on arrival']],
                'visual' => 'intelligence', 'reverse' => false, 'hue' => 'violet', 'cta_label' => 'See the pipeline', 'cta_url' => '/product/pipeline',
            ]),
            self::block('spotlight', [
                'eyebrow' => 'Interviews', 'heading' => 'Interviews that run on time, with real feedback',
                'text' => 'Calendar connections, video links and candidate self-scheduling keep rounds moving; scorecards make sure decisions rest on feedback.',
                'bullets' => [['text' => 'Google and Microsoft calendars'], ['text' => 'Google Meet, Microsoft Teams and Zoom'], ['text' => 'Feedback required before an interview completes']],
                'visual' => 'interviews', 'reverse' => true, 'hue' => 'amber', 'cta_label' => 'See interviews', 'cta_url' => '/product/interviews',
            ]),
            self::block('spotlight', [
                'eyebrow' => 'Offers & joining', 'heading' => 'From accepted offer to employee, without retyping',
                'text' => 'Offer letters come from your own templates; an accepted offer creates the joining record; a joined candidate is handed to HumIQ HCM as an employee.',
                'bullets' => [['text' => 'Versioned offer revisions'], ['text' => 'Joining risk flagged before the date'], ['text' => 'Hand-over to HumIQ HCM']],
                'visual' => 'handover', 'reverse' => false, 'hue' => 'navy', 'cta_label' => 'See joining', 'cta_url' => '/product/joining',
            ]),
            self::block('stats', [
                'heading' => 'Built for the whole hiring team',
                'items' => [
                    ['value' => (string) count(SiteCatalogue::lifecycle()), 'label' => 'connected stages, from requisition to the hand-over to HumIQ HCM'],
                    ['value' => '5', 'label' => 'job-board connectors, plus an XML feed for any other board'],
                    ['value' => '3', 'label' => 'messaging channels for candidates: e-mail, SMS and WhatsApp'],
                    ['value' => '1', 'label' => 'record of each person, from first application to employee'],
                ],
            ]),
            self::block('features', [
                'eyebrow' => 'The hiring engine', 'heading' => 'Everything that keeps hiring moving',
                'text' => 'The areas that run alongside every stage, for recruiters, managers, HR and leadership.',
                'columns' => '3', 'tone' => 'ink',
                'items' => array_map($tile, ['automation', 'intelligence', 'analytics', 'performance', 'candidate-experience', 'integrations']),
            ]),
            self::block('steps', [
                'eyebrow' => 'Getting started', 'heading' => 'Live in three steps',
                'text' => 'A clear path from today\'s spreadsheets to your first hire in RecruitmentEdge.',
                'items' => [
                    ['title' => 'Set up your organisation', 'text' => 'Departments, designations, locations and your team, with roles that match how you work.'],
                    ['title' => 'Shape your hiring process', 'text' => 'Pipeline stages, approval rules, message templates and offer letter templates.'],
                    ['title' => 'Start hiring', 'text' => 'Raise the first requisition, publish the posting and watch the pipeline fill.'],
                ],
            ]),
            self::block('features', [
                'eyebrow' => 'Security', 'heading' => 'Built to be trusted with candidate data',
                'text' => 'Controls that hold up to your auditors and to your candidates\' expectations.',
                'columns' => '4', 'tone' => 'tint',
                'items' => [
                    ['icon' => 'building-office-2', 'hue' => 'navy', 'title' => 'Isolation by default', 'text' => 'Each organisation\'s data is fenced in at the data layer.', 'url' => '/security'],
                    ['icon' => 'finger-print', 'hue' => 'teal', 'title' => 'Multi-factor sign-in', 'text' => 'Authenticator-app verification with recovery codes.', 'url' => '/security'],
                    ['icon' => 'document-magnifying-glass', 'hue' => 'violet', 'title' => 'Append-only audit', 'text' => 'Every change recorded; history is never edited or deleted.', 'url' => '/security'],
                    ['icon' => 'lock-closed', 'hue' => 'slate', 'title' => 'Private files', 'text' => 'Resumes and documents open only through short-lived signed links.', 'url' => '/security'],
                ],
            ]),
            self::block('faq', [
                'heading' => 'Questions, answered',
                'text' => '',
                'items' => [
                    ['question' => 'Who is RecruitmentEdge for?', 'answer' => 'Organisations that hire regularly and want one system for the whole journey — talent acquisition teams, recruiters, hiring managers and HR.'],
                    ['question' => 'How does it connect to HumIQ HCM?', 'answer' => 'When a candidate joins, RecruitmentEdge hands them to HumIQ HCM to become an employee, so HR starts from the details hiring already collected.'],
                    ['question' => 'Can candidates apply and follow up online?', 'answer' => 'Yes. Your career site takes applications, and the candidate portal lets people pick interview slots, upload documents and respond to offers.'],
                    ['question' => 'How is candidate data protected?', 'answer' => 'Each organisation\'s data is isolated, sign-in supports authenticator-app verification, private files open only through signed links and every change is recorded in an append-only audit trail.'],
                    ['question' => 'Can we try it first?', 'answer' => 'Book a demo and we will walk through it with your own hiring process; where self-service sign-up is open you can also start a free trial.'],
                ],
            ]),
            self::block('cta', [
                'heading' => 'See RecruitmentEdge with your own hiring process',
                'text' => 'A walkthrough shaped around how your team hires today.',
                'primary_label' => 'Book a demo', 'primary_url' => '/contact',
                'secondary_label' => 'See pricing', 'secondary_url' => '/pricing',
            ]),
        ], '', '');
    }

    /**
     * @return array<string, mixed>
     */
    private static function productOverview(): array
    {
        $engine = [];

        foreach (SiteCatalogue::modules() as $slug => $module) {
            if ($module['stage'] === null) {
                $engine[] = ['icon' => $module['icon'], 'hue' => $module['hue'], 'title' => $module['title'], 'text' => $module['menu'], 'url' => "/product/{$slug}"];
            }
        }

        return self::page('product', 'Product', [
            self::block('hero', [
                'eyebrow' => 'Product', 'title' => 'One hiring lifecycle.', 'highlight' => 'One record of every candidate.',
                'text' => 'Every part of RecruitmentEdge works from the same requisition, the same candidate record and the same audit trail — so nothing is typed twice between request and joining.',
                'primary_label' => 'Book a demo', 'primary_url' => '/contact', 'secondary_label' => 'See pricing', 'secondary_url' => '/pricing',
                'visual' => 'orbit', 'tone' => 'ink', 'chips' => [],
            ]),
            self::block('journey', [
                'eyebrow' => 'The lifecycle', 'heading' => 'From requisition to employee',
                'text' => 'Open any stage to see what it does.',
                'items' => self::journeyItems(),
            ]),
            self::block('features', [
                'eyebrow' => 'Around every stage', 'heading' => 'The hiring engine', 'text' => '',
                'columns' => '3', 'tone' => 'tint', 'items' => $engine,
            ]),
            self::block('cta', [
                'heading' => 'Start with the stages you need today', 'text' => 'Bring the rest of the lifecycle in as your team is ready.',
                'primary_label' => 'Talk to sales', 'primary_url' => '/contact', 'secondary_label' => 'See pricing', 'secondary_url' => '/pricing',
            ]),
        ], 'Recruitment software for every hiring step · RecruitmentEdge', 'RecruitmentEdge covers the whole hiring lifecycle: requisitions, job posting, sourcing, pipeline, interviews, offers, joining and hand-over to HumIQ HCM.');
    }

    /**
     * A product page: hero, what you get, a spotlight and a call to action.
     *
     * @param  array<string, mixed>  $module
     * @return array<string, mixed>
     */
    private static function modulePage(string $slug, array $module): array
    {
        $features = array_map(fn (array $feature): array => ['icon' => $feature[0], 'hue' => $module['hue'], 'title' => $feature[1], 'text' => $feature[2], 'url' => ''], $module['features']);
        [$heading, $text, $bullets] = $module['spotlight'];
        $stage = $module['stage'] !== null ? 'Stage '.$module['stage'].' of '.count(SiteCatalogue::lifecycle()).' · ' : '';

        return self::page("product/{$slug}", $module['title'], [
            self::block('hero', [
                'eyebrow' => $stage.$module['title'], 'title' => $module['headline'], 'highlight' => $module['highlight'], 'text' => $module['intro'],
                'primary_label' => 'Book a demo', 'primary_url' => '/contact', 'secondary_label' => 'All of the product', 'secondary_url' => '/product',
                'visual' => $module['visual'], 'tone' => 'ink', 'chips' => [],
            ]),
            self::block('features', [
                'eyebrow' => $module['title'], 'heading' => 'What you get', 'text' => '', 'columns' => '3', 'tone' => 'light', 'items' => $features,
            ]),
            self::block('spotlight', [
                'eyebrow' => 'Why it matters', 'heading' => $heading, 'text' => $text,
                'bullets' => array_map(fn (string $bullet): array => ['text' => $bullet], $bullets),
                'visual' => $module['visual'] === 'analytics' ? 'intelligence' : 'analytics', 'reverse' => true, 'hue' => $module['hue'], 'cta_label' => '', 'cta_url' => '',
            ]),
            self::block('cta', [
                'heading' => "See {$module['title']} in action", 'text' => 'A walkthrough shaped around your own hiring process.',
                'primary_label' => 'Book a demo', 'primary_url' => '/contact', 'secondary_label' => 'Explore the lifecycle', 'secondary_url' => '/product',
            ]),
        ], $module['title'].' · RecruitmentEdge', $module['search'] ?? $module['intro']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function solutions(): array
    {
        return self::page('solutions', 'Solutions', [
            self::block('hero', [
                'eyebrow' => 'Solutions', 'title' => 'One system,', 'highlight' => 'the right view for every role.',
                'text' => 'Talent acquisition, recruiters, hiring managers, HR and finance each get the screens and numbers they need — working from the same hiring record.',
                'primary_label' => 'Book a demo', 'primary_url' => '/contact', 'secondary_label' => 'See pricing', 'secondary_url' => '/pricing',
                'visual' => 'analytics', 'tone' => 'ink', 'chips' => [],
            ]),
            self::block('features', [
                'eyebrow' => 'By role', 'heading' => 'Built for the whole hiring team', 'text' => '', 'columns' => '3', 'tone' => 'light',
                'items' => [
                    ['icon' => 'user-group', 'hue' => 'teal', 'title' => 'Talent acquisition leaders', 'text' => 'Open positions, funnels, SLAs and cost per hire across every department and location.', 'url' => '/product/analytics'],
                    ['icon' => 'view-columns', 'hue' => 'violet', 'title' => 'Recruiters', 'text' => 'A workspace that says what to do next: follow-ups, interviews to schedule and offers waiting.', 'url' => '/product/pipeline'],
                    ['icon' => 'briefcase', 'hue' => 'amber', 'title' => 'Hiring managers', 'text' => 'Raise requisitions, review shortlists and give interview feedback without chasing anyone.', 'url' => '/product/requisitions'],
                    ['icon' => 'building-office-2', 'hue' => 'navy', 'title' => 'HR and CHROs', 'text' => 'Offers, joining and the hand-over to HumIQ HCM, with an audit trail of every decision.', 'url' => '/product/joining'],
                    ['icon' => 'banknotes', 'hue' => 'coral', 'title' => 'Finance', 'text' => 'Recruiter incentives calculated from recorded hiring events, approved before they are paid.', 'url' => '/product/performance'],
                    ['icon' => 'identification', 'hue' => 'sky', 'title' => 'Candidates', 'text' => 'A career site and a candidate portal for applications, interviews, documents and offers.', 'url' => '/product/candidate-experience'],
                ],
            ]),
            self::block('features', [
                'eyebrow' => 'By hiring model', 'heading' => 'Shaped around how you hire', 'text' => '', 'columns' => '3', 'tone' => 'tint',
                'items' => [
                    ['icon' => 'rocket-launch', 'hue' => 'teal', 'title' => 'High-volume hiring', 'text' => 'Campaigns, walk-ins and job boards feeding one pipeline, with automation doing the routine.', 'url' => '/product/job-distribution'],
                    ['icon' => 'magnifying-glass', 'hue' => 'violet', 'title' => 'Specialist and leadership roles', 'text' => 'Talent pools, rediscovery and structured interviews for roles that take time.', 'url' => '/product/sourcing'],
                    ['icon' => 'map-pin', 'hue' => 'navy', 'title' => 'Multi-location teams', 'text' => 'Departments, locations and hierarchy-aware visibility so each manager sees their own.', 'url' => '/product/requisitions'],
                ],
            ]),
            self::block('cta', ['heading' => 'See it with your own process', 'text' => 'A walkthrough shaped around how your organisation hires.', 'primary_label' => 'Book a demo', 'primary_url' => '/contact', 'secondary_label' => '', 'secondary_url' => '']),
        ], 'Hiring software for every role on the team · RecruitmentEdge', 'How RecruitmentEdge helps talent acquisition leaders, recruiters, hiring managers, HR, finance and candidates work from one shared hiring record.');
    }

    /**
     * @return array<string, mixed>
     */
    private static function pricing(): array
    {
        return self::page('pricing', 'Pricing', [
            self::block('hero', [
                'eyebrow' => 'Pricing', 'title' => 'Plans that grow', 'highlight' => 'with your hiring.',
                'text' => 'Pick the plan that fits your team today and move up as you grow. Tell us about your hiring and we will recommend one.',
                'primary_label' => '', 'primary_url' => '', 'secondary_label' => '', 'secondary_url' => '',
                'visual' => 'none', 'tone' => 'light', 'chips' => [],
            ]),
            self::block('pricing', [
                'eyebrow' => '', 'heading' => 'Plans', 'text' => '',
                'plans' => [
                    ['name' => 'Starter', 'price' => '', 'period' => '', 'note' => 'Pricing on request', 'description' => 'Core hiring for a small team.', 'highlighted' => false, 'badge' => '',
                        'features' => [['text' => 'Up to 5 staff seats'], ['text' => 'Up to 10 active requisitions'], ['text' => 'Career site and job-board distribution'], ['text' => 'Pipeline, interviews, offers and joining'], ['text' => 'Candidate portal'], ['text' => 'Data exports']],
                        'cta_label' => 'Get a quote', 'cta_url' => '/contact'],
                    ['name' => 'Growth', 'price' => '', 'period' => '', 'note' => 'Pricing on request', 'description' => 'Hiring at pace, with AI and automation.', 'highlighted' => true, 'badge' => 'With AI and automation',
                        'features' => [['text' => 'Everything in Starter'], ['text' => 'Up to 25 staff seats'], ['text' => 'Up to 50 active requisitions'], ['text' => 'EDGE Intelligence and the AI copilot'], ['text' => 'Automation rules and escalations']],
                        'cta_label' => 'Get a quote', 'cta_url' => '/contact'],
                    ['name' => 'Enterprise', 'price' => 'Custom', 'period' => '', 'note' => 'For larger and multi-entity organisations', 'description' => 'Everything, without limits.', 'highlighted' => false, 'badge' => '',
                        'features' => [['text' => 'Everything in Growth'], ['text' => 'Unlimited seats and requisitions'], ['text' => 'REST API and webhooks'], ['text' => 'HumIQ HCM hand-over'], ['text' => 'Help with migration and set-up']],
                        'cta_label' => 'Talk to sales', 'cta_url' => '/contact'],
                ],
                'footnote' => 'Prices exclude applicable taxes. Plan limits and add-ons are confirmed in your order form.',
            ]),
            self::block('faq', [
                'heading' => 'Pricing questions', 'text' => '',
                'items' => [
                    ['question' => 'How is pricing worked out?', 'answer' => 'Plans differ by staff seats, active requisitions and the features included. Tell us about your hiring and we will quote the plan that fits.'],
                    ['question' => 'Can we change plans later?', 'answer' => 'Yes. You can move to a larger plan as your team and hiring grow.'],
                    ['question' => 'Is there a set-up fee?', 'answer' => 'It depends on how much data and configuration you would like help with — talk to us.'],
                ],
            ]),
            self::block('cta', [
                'heading' => 'Not sure which plan fits?', 'text' => 'Tell us about your hiring and we will recommend one.',
                'primary_label' => 'Talk to sales', 'primary_url' => '/contact', 'secondary_label' => '', 'secondary_url' => '',
            ]),
        ], 'Plans and pricing for hiring teams · RecruitmentEdge', 'Compare the Starter, Growth and Enterprise plans of RecruitmentEdge by staff seats, active requisitions and features, then ask for a quote that fits.');
    }

    /**
     * @return array<string, mixed>
     */
    private static function security(): array
    {
        return self::page('security', 'Security & trust', [
            self::block('hero', [
                'eyebrow' => 'Security & trust', 'title' => 'Candidate data,', 'highlight' => 'handled with care.',
                'text' => 'RecruitmentEdge is a multi-tenant platform built so that each organisation\'s hiring data stays its own, every sign-in can be verified and every change can be traced.',
                'primary_label' => 'Talk to us', 'primary_url' => '/contact', 'secondary_label' => '', 'secondary_url' => '',
                'visual' => 'security', 'tone' => 'ink', 'chips' => [],
            ]),
            self::block('features', [
                'eyebrow' => 'Controls', 'heading' => 'How we protect hiring data', 'text' => '', 'columns' => '3', 'tone' => 'light',
                'items' => [
                    ['icon' => 'building-office-2', 'hue' => 'navy', 'title' => 'Tenant isolation', 'text' => 'Every query is limited to the organisation it belongs to, enforced in the data layer.', 'url' => ''],
                    ['icon' => 'finger-print', 'hue' => 'teal', 'title' => 'Multi-factor authentication', 'text' => 'Authenticator-app sign-in with recovery codes, and account lockout after repeated failures.', 'url' => ''],
                    ['icon' => 'document-magnifying-glass', 'hue' => 'violet', 'title' => 'Append-only audit trail', 'text' => 'Changes, sign-ins and exports are recorded; history is never edited or deleted.', 'url' => ''],
                    ['icon' => 'lock-closed', 'hue' => 'slate', 'title' => 'Private files', 'text' => 'Resumes and documents are never public: they open through short-lived signed links.', 'url' => ''],
                    ['icon' => 'key', 'hue' => 'amber', 'title' => 'Roles and permissions', 'text' => 'Role-based access with hierarchy-aware visibility, reviewed in an access review.', 'url' => ''],
                    ['icon' => 'shield-check', 'hue' => 'mint', 'title' => 'AI data boundary', 'text' => 'Privacy controls decide what may be sent to an AI provider, and personal data can be redacted.', 'url' => ''],
                ],
            ]),
            self::block('cta', ['heading' => 'Questions from your security team?', 'text' => 'We are happy to walk through our controls with them.', 'primary_label' => 'Talk to us', 'primary_url' => '/contact', 'secondary_label' => '', 'secondary_url' => '']),
        ], 'Security and trust for candidate data · RecruitmentEdge', 'How RecruitmentEdge protects candidate and hiring data: tenant isolation, multi-factor authentication, an append-only audit trail and private files.');
    }

    /**
     * @return array<string, mixed>
     */
    private static function about(): array
    {
        return self::page('about', 'About us', [
            self::block('hero', [
                'eyebrow' => 'About', 'title' => 'We build the calm', 'highlight' => 'behind great hiring.',
                'text' => 'RecruitmentEdge is built by MarkEdge Technologies so that the people who hire can spend their time with people, not spreadsheets.',
                'primary_label' => 'Talk to us', 'primary_url' => '/contact', 'secondary_label' => '', 'secondary_url' => '',
                'visual' => 'orbit', 'tone' => 'ink', 'chips' => [],
            ]),
            self::block('text', [
                'heading' => 'Why RecruitmentEdge',
                'body' => "Hiring teams spend too much of their week chasing approvals, copying candidate details between tools and answering \"any update?\" messages. We think that time belongs to candidates and hiring managers.\n\nRecruitmentEdge is one system for the whole hiring lifecycle: a requisition that is approved before recruiting starts, one record of every candidate, interviews that end in real feedback, offers from your own templates, and a clean hand-over to HumIQ HCM when someone joins.",
            ]),
            self::block('cta', [
                'heading' => 'Let\'s talk', 'text' => 'We would love to hear how your organisation hires.',
                'primary_label' => 'Talk to sales', 'primary_url' => '/contact', 'secondary_label' => '', 'secondary_url' => '',
            ]),
        ], 'About RecruitmentEdge, by MarkEdge Technologies', 'Why MarkEdge Technologies builds RecruitmentEdge: one clear hiring record, from the first requisition to the new joiner\'s first day at work.');
    }

    /**
     * @return array<string, mixed>
     */
    private static function contact(): array
    {
        return self::page('contact', 'Talk to sales', [
            self::block('contact', [
                'eyebrow' => 'Talk to sales', 'heading' => 'See RecruitmentEdge with your own hiring process',
                'text' => 'Tell us a little about your team and we will set up a walkthrough around how you hire.',
                'points' => [['text' => 'A walkthrough shaped around your process'], ['text' => 'Answers on migration, pricing and timelines'], ['text' => 'No obligation, no spam']],
                'success' => 'Thank you — we have your details and will be in touch.',
                'work_email_only' => true,
                'phone' => 'optional',
                'interest' => 'Demo',
            ]),
        ], 'Book a demo or talk to sales · RecruitmentEdge', 'Book a RecruitmentEdge walkthrough shaped around how your team hires today, or ask our sales team about plans, features and security.');
    }
}
