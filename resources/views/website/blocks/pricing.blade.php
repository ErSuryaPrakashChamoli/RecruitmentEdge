{{-- Plans side by side. A plan without a price says "Talk to us": the site never shows a figure nobody entered. --}}
@php
    use App\Services\Website\SiteLink;
    $plans = array_values(array_filter((array) ($d['plans'] ?? []), fn ($plan) => is_array($plan) && filled($plan['name'] ?? null)));
@endphp
<section class="ps-section" id="plans">
    <div class="ps-wrap">
        @include('website.blocks._head', ['d' => $d, 'center' => true])
        <div class="ps-plans" style="--cols: {{ min(4, max(1, count($plans))) }}">
            @foreach ($plans as $n => $plan)
                @php
                    $featured = (bool) ($plan['highlighted'] ?? false);
                    $price = trim((string) ($plan['price'] ?? ''));
                    $hasFigure = preg_match('/\d/', $price) === 1;
                    $features = array_values(array_filter((array) ($plan['features'] ?? []), fn ($feature) => is_array($feature) && filled($feature['text'] ?? null)));
                @endphp
                <article @class(['ps-plan ps-reveal', 'is-featured ps-on-ink' => $featured]) style="--n: {{ $n }}">
                    <div class="ps-plan-top">
                        <h3>{{ $plan['name'] }}</h3>
                        @if (filled($plan['badge'] ?? null))<span class="ps-plan-badge">{{ $plan['badge'] }}</span>@endif
                    </div>
                    @if (filled($plan['description'] ?? null))<p class="ps-plan-desc">{{ $plan['description'] }}</p>@endif
                    <p class="ps-price">
                        <b @class(['is-text' => ! $hasFigure])>{{ $price !== '' ? $price : 'Talk to us' }}</b>
                        @if ($hasFigure && filled($plan['period'] ?? null))<span>{{ $plan['period'] }}</span>@endif
                    </p>
                    @if (filled($plan['note'] ?? null))<p class="ps-plan-note">{{ $plan['note'] }}</p>@endif
                    @if ($features !== [])
                        <ul class="ps-checks">
                            @foreach ($features as $feature)<li>{{ svg('heroicon-m-check', '', ['aria-hidden' => 'true']) }}<span>{{ $feature['text'] }}</span></li>@endforeach
                        </ul>
                    @endif
                    @if (filled($plan['cta_label'] ?? null))
                        <a class="ps-btn {{ $featured ? 'ps-btn-mint' : 'ps-btn-ghost' }}" href="{{ SiteLink::href($plan['cta_url'] ?? '') }}">{{ $plan['cta_label'] }}<span class="ps-sr"> for {{ $plan['name'] }}</span></a>
                    @endif
                </article>
            @endforeach
        </div>
        @if (filled($d['footnote'] ?? null))<p class="ps-footnote">{{ $d['footnote'] }}</p>@endif
    </div>
</section>
