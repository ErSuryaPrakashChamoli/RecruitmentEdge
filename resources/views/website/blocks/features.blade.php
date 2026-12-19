{{-- A grid of feature cards; a card with a link is one link from edge to edge. --}}
@php
    use App\Services\Website\SiteIcons;
    use App\Services\Website\SiteLink;
    $items = array_values(array_filter((array) ($d['items'] ?? []), fn ($item) => is_array($item) && filled($item['title'] ?? null)));
    $cols = in_array((string) ($d['columns'] ?? '3'), ['2', '3', '4'], true) ? (int) $d['columns'] : 3;
    $tone = in_array($d['tone'] ?? 'light', ['light', 'tint', 'ink'], true) ? ($d['tone'] ?? 'light') : 'light';
@endphp
<section @class(['ps-section', 'is-tint' => $tone === 'tint', 'is-ink ps-on-ink' => $tone === 'ink'])>
    <div class="ps-wrap">
        @include('website.blocks._head', ['d' => $d, 'center' => true])
        <ul class="ps-grid" style="--cols: {{ $cols }}">
            @foreach ($items as $n => $item)
                @php
                    $href = filled($item['url'] ?? null) ? SiteLink::href($item['url']) : null;
                    $element = $href ? 'a' : 'div';
                @endphp
                <li class="ps-reveal" style="--n: {{ $n % $cols }}">
                    <{{ $element }} class="ps-card" data-hue="{{ SiteIcons::hue($item['hue'] ?? null) }}" @if ($href) href="{{ $href }}" @endif>
                        @if (filled($item['icon'] ?? null))<span class="ps-tile">{{ SiteIcons::render($item['icon']) }}</span>@endif
                        <h3>{{ $item['title'] }}</h3>
                        @if (filled($item['text'] ?? null))<p>{{ $item['text'] }}</p>@endif
                        @if ($href)<span class="ps-link" aria-hidden="true">Learn more <span class="ps-arrow">→</span></span>@endif
                    </{{ $element }}>
                </li>
            @endforeach
        </ul>
    </div>
</section>
