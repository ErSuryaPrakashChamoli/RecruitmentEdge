{{-- The opening section: words and buttons beside a picture or an illustration, on ink (dark) or light. --}}
@php
    use App\Services\Website\SiteDefaults;
    use App\Services\Website\SiteLink;
    use App\Services\Website\WebsiteMediaLibrary;
    $isInk = ($d['tone'] ?? 'ink') !== 'light';
    $visual = (string) ($d['visual'] ?? 'none');
    $picture = app(WebsiteMediaLibrary::class)->find($d['image'] ?? null);
    $hasVisual = $picture !== null || ($visual !== 'none' && array_key_exists($visual, SiteDefaults::VISUALS));
    $chips = array_values(array_filter((array) ($d['chips'] ?? []), fn ($chip) => is_array($chip) && filled($chip['text'] ?? null)));
    $tag = $index === 0 ? 'h1' : 'h2';
@endphp
<section @class(['ps-hero', 'is-ink ps-on-ink' => $isInk, 'is-light' => ! $isInk, 'is-solo' => ! $hasVisual])>
    <div class="ps-wrap ps-hero-grid">
        <div class="ps-hero-copy">
            @if (filled($d['eyebrow'] ?? null))<p class="ps-hero-pill">{{ $d['eyebrow'] }}</p>@endif
            <{{ $tag }} class="ps-h1">{{ $d['title'] ?? '' }}@if (filled($d['highlight'] ?? null)) <em>{{ $d['highlight'] }}</em>@endif</{{ $tag }}>
            @if (filled($d['text'] ?? null))<p class="ps-lead">{{ $d['text'] }}</p>@endif
            @if (filled($d['primary_label'] ?? null) || filled($d['secondary_label'] ?? null))
                <div class="ps-hero-actions">
                    @if (filled($d['primary_label'] ?? null))
                        <a class="ps-btn {{ $isInk ? 'ps-btn-mint' : 'ps-btn-primary' }}" href="{{ SiteLink::href($d['primary_url'] ?? '') }}">{{ $d['primary_label'] }} {{ svg('heroicon-m-arrow-right', 'ps-icon', ['aria-hidden' => 'true']) }}</a>
                    @endif
                    @if (filled($d['secondary_label'] ?? null))
                        <a class="ps-btn ps-btn-ghost" href="{{ SiteLink::href($d['secondary_url'] ?? '') }}">{{ $d['secondary_label'] }}</a>
                    @endif
                </div>
            @endif
            @if ($chips !== [])
                <ul class="ps-chips">
                    @foreach ($chips as $chip)<li>{{ svg('heroicon-m-check-circle', '', ['aria-hidden' => 'true']) }} {{ $chip['text'] }}</li>@endforeach
                </ul>
            @endif
        </div>
        @if ($picture !== null)
            <div class="ps-hero-visual is-picture"><img src="{{ $picture->url() }}" alt="{{ ($d['image_alt'] ?? '') ?: ($picture->alt ?? '') }}" width="{{ $picture->width }}" height="{{ $picture->height }}" @if ($index === 0) fetchpriority="high" @else loading="lazy" @endif decoding="async"></div>
        @elseif ($hasVisual)
            <div class="ps-hero-visual" aria-hidden="true">@include('website.visuals.'.$visual)</div>
        @endif
    </div>
</section>
