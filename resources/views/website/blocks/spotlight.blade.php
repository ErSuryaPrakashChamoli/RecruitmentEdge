{{-- One idea beside a picture or an illustration. --}}
@php
    use App\Services\Website\SiteDefaults;
    use App\Services\Website\SiteIcons;
    use App\Services\Website\SiteLink;
    use App\Services\Website\WebsiteMediaLibrary;
    $bullets = array_values(array_filter((array) ($d['bullets'] ?? []), fn ($bullet) => is_array($bullet) && filled($bullet['text'] ?? null)));
    $visual = (string) ($d['visual'] ?? 'none');
    $picture = app(WebsiteMediaLibrary::class)->find($d['image'] ?? null);
    $hasVisual = $visual !== 'none' && array_key_exists($visual, SiteDefaults::VISUALS);
@endphp
<section class="ps-section">
    <div @class(['ps-wrap ps-spot', 'is-reverse' => (bool) ($d['reverse'] ?? false), 'is-solo' => $picture === null && ! $hasVisual]) data-hue="{{ SiteIcons::hue($d['hue'] ?? null) }}">
        <div class="ps-spot-copy ps-reveal">
            @if (filled($d['eyebrow'] ?? null))<p class="ps-eyebrow">{{ $d['eyebrow'] }}</p>@endif
            @if (filled($d['heading'] ?? null))<h2 class="ps-h2">{{ $d['heading'] }}</h2>@endif
            @if (filled($d['text'] ?? null))<p class="ps-lead">{{ $d['text'] }}</p>@endif
            @if ($bullets !== [])
                <ul class="ps-checks">
                    @foreach ($bullets as $bullet)<li>{{ svg('heroicon-m-check', '', ['aria-hidden' => 'true']) }}<span>{{ $bullet['text'] }}</span></li>@endforeach
                </ul>
            @endif
            @if (filled($d['cta_label'] ?? null))
                <p class="ps-spot-link"><a class="ps-link" href="{{ SiteLink::href($d['cta_url'] ?? '') }}">{{ $d['cta_label'] }} <span class="ps-arrow" aria-hidden="true">→</span></a></p>
            @endif
        </div>
        @if ($picture !== null)
            <div class="ps-stage is-picture ps-reveal"><img src="{{ $picture->url() }}" alt="{{ ($d['image_alt'] ?? '') ?: ($picture->alt ?? '') }}" width="{{ $picture->width }}" height="{{ $picture->height }}" loading="lazy" decoding="async"></div>
        @elseif ($hasVisual)
            <div class="ps-stage ps-reveal" aria-hidden="true">@include('website.visuals.'.$visual)</div>
        @endif
    </div>
</section>
