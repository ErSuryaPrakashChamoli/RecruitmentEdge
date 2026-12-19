{{-- The hiring lifecycle: numbered stages on one track, each linking to its page. --}}
@php
    use App\Services\Website\SiteIcons;
    use App\Services\Website\SiteLink;
    $items = array_values(array_filter((array) ($d['items'] ?? []), fn ($item) => is_array($item) && filled($item['title'] ?? null)));
@endphp
@if ($items !== [])
    <section class="ps-section ps-journey-section">
        <div class="ps-wrap">
            @include('website.blocks._head', ['d' => $d, 'center' => true])
            <ol class="ps-journey" style="--cols: {{ count($items) }}">
                @foreach ($items as $n => $item)
                    @php
                        $href = filled($item['url'] ?? null) ? SiteLink::href($item['url']) : null;
                        $element = $href ? 'a' : 'div';
                    @endphp
                    <li class="ps-reveal" style="--n: {{ $n }}">
                        <{{ $element }} class="ps-stage-card" @if ($href) href="{{ $href }}" @endif>
                            <span class="ps-stage-node">{{ SiteIcons::render($item['icon'] ?? null) }}<b>{{ $n + 1 }}</b></span>
                            <span class="ps-stage-words">
                                <strong>{{ $item['title'] }}</strong>
                                @if (filled($item['text'] ?? null))<span>{{ $item['text'] }}</span>@endif
                            </span>
                        </{{ $element }}>
                    </li>
                @endforeach
            </ol>
        </div>
    </section>
@endif
