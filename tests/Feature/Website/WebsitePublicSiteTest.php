<?php

use App\Enums\PlatformRole;
use App\Enums\WebsitePostStatus;
use App\Models\User;
use App\Models\WebsitePost;
use App\Models\WebsiteRevision;
use App\Services\Tenancy\TenantContext;
use App\Services\Website\SiteDefaults;
use App\Services\Website\WebsiteService;
use Tests\Feature\Platform\PlatformWorld;

/*
 * The public website: the built-in site before the first publish, what a published revision changes, the blog, search
 * engines, redirects, tracking and consent, and what must never reach a visitor (drafts, hidden pages, script links).
 */
beforeEach(function (): void {
    $this->withoutVite();
});

/**
 * Publish the built-in site with changes: $edit receives the whole document and returns it.
 */
function websiteSitePublish(callable $edit): WebsiteRevision
{
    $revision = TenantContext::current()->runWithoutTenant(fn (): WebsiteRevision => WebsiteRevision::factory()->published()->create(['content' => $edit(SiteDefaults::content())]));
    app()->forgetInstance(WebsiteService::class);

    return $revision;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function websiteSitePost(array $attributes = []): WebsitePost
{
    return TenantContext::current()->runWithoutTenant(fn (): WebsitePost => WebsitePost::factory()->published()->create($attributes));
}

function websiteSiteOwner(): User
{
    return PlatformWorld::operator('owner@platform.test', PlatformRole::Owner);
}

test('the home page shows the built-in site with a way to sign in and a way to ask for a demo', function (): void {
    $this->get('/')->assertOk()
        ->assertSee('Hire with clarity,')
        ->assertSee('href="'.route('filament.admin.auth.login').'"', false)
        ->assertSeeInOrder(['Sign in', 'Book a demo'])
        ->assertDontSee('Start free trial')
        ->assertSee('<link rel="canonical" href="'.url('/').'">', false)
        ->assertSee('"@type":"Organization"', false)
        ->assertSee('Skip to content');
});

test('the trial button appears only while self-service sign-up is open on the server', function (): void {
    config(['platform.signup.enabled' => true]);

    $this->get('/')->assertOk()->assertSee('Start free trial')->assertSee('href="'.route('signup.create').'"', false);
});

test('every built-in page renders with one main heading and only links that lead somewhere', function (): void {
    $pages = collect(SiteDefaults::pages())->pluck('slug');
    $links = collect();

    foreach ($pages as $slug) {
        $html = $this->get('/'.$slug)->assertOk()->getContent();

        expect(substr_count($html, '<h1'))->toBe(1, "/{$slug} needs exactly one h1")
            ->and(str_contains($html, 'href="#"'))->toBeFalse("/{$slug} has a link that goes nowhere")
            ->and(preg_match('/\{(company|site|email|city|address)\}/', $html))->toBe(0, "/{$slug} shows an unfilled token");

        preg_match_all('/href="([^"#?]+)[^"]*"/', $html, $found);
        $links = $links->merge($found[1]);
    }

    $broken = $links->map(fn (string $href): string => str_replace(url('/'), '', $href))->filter(fn (string $href): bool => str_starts_with($href, '/'))->unique()
        ->reject(fn (string $href): bool => in_array($href, ['/favicon.svg', parse_url(route('filament.admin.auth.login'), PHP_URL_PATH)], true))
        ->reject(fn (string $href): bool => $this->get($href)->isOk());

    expect($pages->count())->toBeGreaterThan(20)->and($broken->values()->all())->toBe([]);
});

test('the built-in content invents no customers, ratings or prices', function (): void {
    $blocks = collect(SiteDefaults::pages())->flatMap(fn (array $page): array => $page['blocks']);
    $plans = $blocks->where('type', 'pricing')->flatMap(fn (array $block): array => $block['data']['plans']);

    expect($blocks->pluck('type')->intersect(['quote', 'logos'])->all())->toBe([])
        ->and($plans->pluck('price')->filter(fn (string $price): bool => preg_match('/\d/', $price) === 1)->all())->toBe([])
        ->and(SiteDefaults::footer()['social'])->toBe([]);
});

test('pages carry the defensive headers and ask no other site for scripts, styles or fonts', function (): void {
    $response = $this->get('/')->assertOk()->assertHeader('X-Frame-Options', 'SAMEORIGIN')->assertHeader('X-Content-Type-Options', 'nosniff');

    preg_match_all('/<(?:script|link|img|iframe)[^>]+(?:src|href)="(https?:[^"]+)"/', $response->getContent(), $found);
    $outside = collect($found[1])->reject(fn (string $url): bool => str_starts_with($url, url('/')));

    expect($outside->all())->toBe([]);
});

test('the website never answers for the machine addresses', function (string $address): void {
    $this->getJson($address)->assertNotFound();
    $this->postJson($address)->assertNotFound();
})->with(['/api/v1/nothing-here', '/api', '/webhooks/nothing/here/at-all']);

test('an unknown address gets the website\'s own not-found page, and application addresses keep theirs', function (): void {
    $this->get('/no-such-page')->assertNotFound()->assertSee('We could not find that page')->assertSee('noindex', false);
    $this->get('/No Such/..%2Fpage')->assertNotFound();
    $this->get('/careers')->assertNotFound()->assertDontSee('We could not find that page');
    $this->get('/api/nothing-here')->assertNotFound()->assertDontSee('We could not find that page');
});

test('a hidden page and an unpublished draft are invisible to visitors', function (): void {
    websiteSitePublish(function (array $content): array {
        $content['pages'][] = SiteDefaults::page('soon', 'Coming soon', []);
        $content['pages'][array_key_last($content['pages'])]['status'] = 'hidden';

        return $content;
    });
    $draft = SiteDefaults::content();
    $draft['pages'][0]['blocks'][0]['data']['title'] = 'Draft headline';
    TenantContext::current()->runWithoutTenant(fn () => WebsiteRevision::factory()->create(['content' => $draft]));

    $this->get('/soon')->assertNotFound();
    $this->get('/')->assertOk()->assertDontSee('Draft headline');
    $this->get('/site-preview')->assertRedirect();

    $this->actingAs(websiteSiteOwner(), 'web')->get('/site-preview')->assertOk()->assertSee('Draft headline')->assertSee('Back to the editor')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
});

test('text from editors is escaped and a script address never becomes a link', function (): void {
    websiteSitePublish(function (array $content): array {
        $content['pages'][] = SiteDefaults::page('unsafe', 'Unsafe', [
            SiteDefaults::block('hero', ['title' => '<script>alert(1)</script>', 'primary_label' => 'Go', 'primary_url' => 'javascript:alert(2)', 'visual' => 'none']),
            SiteDefaults::block('text', ['body' => "<img src=x onerror=alert(3)>\n\n[bad](javascript:alert(4))"]),
            SiteDefaults::block('faq', ['items' => [['question' => '</script><b>x</b>', 'answer' => 'y']]]),
        ]);

        return $content;
    });

    $html = $this->get('/unsafe')->assertOk()->getContent();

    expect($html)->not->toContain('<script>alert(1)')
        ->and($html)->not->toContain('<img src=x')
        ->and($html)->not->toContain('href="javascript:')
        ->and($html)->not->toContain('</script><b>');
});

test('the blog lists published posts only, by category, and shows each one', function (): void {
    $post = websiteSitePost(['title' => 'Writing a better requisition', 'slug' => 'better-requisition', 'category' => 'Hiring', 'author_name' => 'Editorial team']);
    websiteSitePost(['title' => 'Not ready yet', 'slug' => 'not-ready', 'status' => WebsitePostStatus::Draft]);
    websiteSitePost(['title' => 'For next week', 'slug' => 'next-week', 'published_at' => now()->addWeek()]);

    $this->get('/blog')->assertOk()->assertSee('Writing a better requisition')->assertDontSee('Not ready yet')->assertDontSee('For next week');
    $this->get('/blog/category/hiring')->assertOk()->assertSee('Writing a better requisition');
    $this->get('/blog/category/unknown')->assertNotFound();
    $this->get('/blog/not-ready')->assertNotFound();
    $this->get('/blog/next-week')->assertNotFound();
    $this->get('/blog/'.$post->slug)->assertOk()->assertSee('Editorial team')->assertSee('"@type":"BlogPosting"', false)->assertSee('article:published_time', false);
    $this->get('/feed.xml')->assertOk()->assertHeader('Content-Type', 'application/rss+xml; charset=UTF-8')->assertSee('Writing a better requisition')->assertDontSee('Not ready yet');
});

test('the sitemap lists public pages and posts, and leaves out hidden and noindex ones', function (): void {
    websiteSitePublish(function (array $content): array {
        $content['pages'][] = ['noindex' => true] + SiteDefaults::page('private-offer', 'Private offer', []);

        return $content;
    });
    websiteSitePost(['slug' => 'in-the-map']);
    websiteSitePost(['slug' => 'left-out', 'noindex' => true]);

    $xml = $this->get('/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8')->getContent();

    expect(simplexml_load_string($xml))->not->toBeFalse()
        ->and($xml)->toContain('<loc>'.url('/pricing').'</loc>')
        ->and($xml)->toContain('/blog/in-the-map')
        ->and($xml)->not->toContain('private-offer')
        ->and($xml)->not->toContain('left-out');
    $this->get('/private-offer')->assertOk()->assertSee('noindex, follow');
});

test('robots.txt opens the website, keeps the application closed, and closes everything on a staging server', function (): void {
    $open = $this->get('/robots.txt')->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8')->getContent();

    expect($open)->toContain('Disallow: /admin')->toContain('Disallow: /platform')->toContain('Disallow: /studio')->toContain('Sitemap: '.route('website.sitemap'))
        ->and(file_exists(public_path('robots.txt')))->toBeFalse('a static robots.txt would hide the generated one');

    config(['website.indexing' => false]);

    expect($this->get('/robots.txt')->getContent())->toContain("Disallow: /\n")->not->toContain('Sitemap:');
    $this->get('/sitemap.xml')->assertNotFound();
    $this->get('/')->assertOk()->assertSee('<meta name="robots" content="noindex, nofollow">', false);
});

test('an old address redirects with its campaign tags, and a page always wins over a redirect', function (): void {
    websiteSitePublish(function (array $content): array {
        $content['redirects'] = [['from' => '/old-pricing', 'to' => '/pricing', 'code' => '301'], ['from' => '/webinar', 'to' => 'https://example.com/live', 'code' => '302'], ['from' => '/about', 'to' => '/contact', 'code' => '301']];

        return $content;
    });

    $this->get('/Old-Pricing/?utm_source=linkedin')->assertStatus(301)->assertRedirect(url('/pricing').'?utm_source=linkedin');
    $this->get('/webinar')->assertStatus(302)->assertRedirect('https://example.com/live');
    $this->get('/about')->assertOk();
});

test('tracking waits for consent: only identifiers are on the page, with a banner that asks', function (): void {
    $this->get('/')->assertDontSee('id="ps-track"', false)->assertDontSee('data-ps-consent-choice', false);

    websiteSitePublish(function (array $content): array {
        $content['marketing'] = ['ga4_id' => 'G-AB12CD34EF', 'meta_pixel_id' => '"><script>', 'consent' => 'ask'] + $content['marketing'];

        return $content;
    });

    $html = $this->get('/')->assertOk()->assertSee('data-ps-consent-choice="no"', false)->assertSee('Cookie settings')->getContent();

    expect($html)->toContain('"ga4_id":"G-AB12CD34EF"', '"consent":"ask"')
        ->and($html)->not->toContain('meta_pixel_id')
        ->and($html)->not->toContain('googletagmanager');
});

test('with the website switched off, the home page goes to the staff sign-in and site pages are not found', function (): void {
    websiteSitePublish(function (array $content): array {
        $content['site']['enabled'] = false;

        return $content;
    });

    $this->get('/')->assertRedirect(route('filament.admin.auth.login'));
    $this->get('/pricing')->assertNotFound();
    $this->post('/enquiry')->assertNotFound();
});
