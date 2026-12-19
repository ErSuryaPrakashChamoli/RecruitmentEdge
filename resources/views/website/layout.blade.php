{{--
    The public website's page shell (App\Http\Controllers\Website\SiteController): head tags, the announcement, header,
    the page's own content (@yield('main')), the footer and the cookie banner.

    $site: SiteContent · $meta: SiteMeta (title, description, canonical, robots, share image, structured data)
    $preview: the website team looking at the draft · $slug: the path without slashes
    $previewNote (optional): extra words for the preview ribbon · $tone: 'ink' when the page opens on a dark hero.

    Every text is escaped; JSON-LD goes through SiteMeta::json (no "</script>" break-out). Tracking code is never typed
    by editors: only identifiers are stored, and site.js loads the tools (after consent, when the banner asks for it).
    Fonts are the application's own bundled files: no request leaves for a font or CDN.
--}}
@php
    use App\Services\Website\SiteLink;
    use App\Services\Website\SiteMeta;
    use App\Services\Website\WebsiteAccess;
    use App\Services\Website\WebsiteService;
    $trackers = $preview ? [] : $site->trackers();
    $consent = $site->consentMode();
    $marketing = $site->section('marketing');
    $robots = $meta['indexable'] ? 'index, follow, max-image-preview:large' : ($meta['noindex_page'] && ! $preview && $site->allowsIndexing() ? 'noindex, follow' : 'noindex, nofollow');
@endphp
<!doctype html>
<html lang="{{ $meta['lang'] }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>{{ $meta['title'] }}</title>
    @if (filled($meta['description']))<meta name="description" content="{{ $meta['description'] }}">@endif
    <meta name="robots" content="{{ $robots }}">
    @if ($meta['canonical'])<link rel="canonical" href="{{ $meta['canonical'] }}">@endif
    @foreach ($meta['verifications'] as $name => $token)
        <meta name="{{ $name }}" content="{{ $token }}">
    @endforeach
    <meta property="og:type" content="{{ $meta['type'] }}">
    <meta property="og:site_name" content="{{ $meta['site_name'] }}">
    <meta property="og:locale" content="{{ $meta['locale'] }}">
    <meta property="og:title" content="{{ $meta['title'] }}">
    @if (filled($meta['description']))<meta property="og:description" content="{{ $meta['description'] }}">@endif
    @if ($meta['canonical'])<meta property="og:url" content="{{ $meta['canonical'] }}">@endif
    @if ($meta['image'])<meta property="og:image" content="{{ $meta['image'] }}">@endif
    @if ($meta['published_time'])<meta property="article:published_time" content="{{ $meta['published_time'] }}">@endif
    @if ($meta['modified_time'])<meta property="article:modified_time" content="{{ $meta['modified_time'] }}">@endif
    <meta name="twitter:card" content="{{ $meta['image'] ? 'summary_large_image' : 'summary' }}">
    <meta name="twitter:title" content="{{ $meta['title'] }}">
    @if (filled($meta['description']))<meta name="twitter:description" content="{{ $meta['description'] }}">@endif
    @if ($meta['image'])<meta name="twitter:image" content="{{ $meta['image'] }}">@endif
    @if ($meta['x_handle'])<meta name="twitter:site" content="{{ $meta['x_handle'] }}">@endif
    <meta name="theme-color" content="#002442">
    <meta name="color-scheme" content="light dark">
    @if ($meta['favicon'])
        <link rel="icon" href="{{ $meta['favicon']->url() }}" type="{{ $meta['favicon']->mime }}">
        <link rel="apple-touch-icon" href="{{ $meta['favicon']->url() }}">
    @else
        <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    @endif
    @if ($site->blogEnabled())<link rel="alternate" type="application/rss+xml" title="{{ $meta['site_name'] }} · {{ $site->blog()['eyebrow'] ?: 'Blog' }}" href="{{ route('website.feed') }}">@endif
    @foreach ($meta['jsonld'] as $data)
        <script type="application/ld+json">{!! SiteMeta::json($data) !!}</script>
    @endforeach
    @if ($trackers !== [])
        <script type="application/json" id="ps-track">{!! SiteMeta::json(['ids' => $trackers, 'consent' => $consent]) !!}</script>
    @endif
    {{ \Illuminate\Support\Facades\Vite::fonts() }}
    @vite(['resources/css/site.css', 'resources/js/site.js'])
</head>
<body class="ps-body" data-tone="{{ $tone ?? 'light' }}" @if ($preview) data-ps-preview="{{ route('website.preview') }}" @endif>
    <a class="ps-skip" href="#ps-main">Skip to content</a>

    @if ($preview)
        <div class="ps-preview" role="status">
            <span><strong>Preview</strong> — this is the {{ app(WebsiteService::class)->draftRevision() ? 'unpublished draft' : 'live site' }}{{ $previewNote ?? '' }}. Visitors do not see unpublished changes.</span>
            <a href="{{ WebsiteAccess::isOperator(auth()->user()) ? url('/platform/website') : url('/studio') }}">Back to the editor</a>
        </div>
    @endif

    @include('website.partials.announce', ['announcement' => $site->section('announcement')])
    @include('website.partials.header', ['site' => $site, 'slug' => $slug])

    <main id="ps-main" tabindex="-1">
        @yield('main')
    </main>

    @include('website.partials.footer', ['site' => $site, 'cookieSettings' => $trackers !== [] && $consent === 'ask'])

    @if ($trackers !== [] && $consent !== 'off')
        <div class="ps-consent" data-ps-consent data-mode="{{ $consent }}" role="region" aria-label="Cookies" hidden>
            <p>{{ $marketing['consent_text'] ?: 'We use cookies to understand how the site is used.' }}
                @if (filled($marketing['consent_link_label'] ?? null) && filled($marketing['consent_link_url'] ?? null))
                    <a href="{{ SiteLink::href($marketing['consent_link_url']) }}">{{ $marketing['consent_link_label'] }}</a>
                @endif
            </p>
            <div class="ps-consent-actions">
                @if ($consent === 'ask')
                    <button type="button" class="ps-btn ps-btn-ghost ps-btn-sm" data-ps-consent-choice="no">{{ $marketing['consent_reject'] ?: 'No thanks' }}</button>
                @endif
                <button type="button" class="ps-btn ps-btn-primary ps-btn-sm" data-ps-consent-choice="yes">{{ $marketing['consent_accept'] ?: 'Accept' }}</button>
            </div>
        </div>
    @endif
</body>
</html>
