@php
    $items = array_values(array_filter((array) ($d['items'] ?? []), fn ($item) => is_array($item) && filled($item['value'] ?? null)));
@endphp
@if ($items !== [])
    <section class="ps-section">
        <div class="ps-wrap">
            @if (filled($d['heading'] ?? null))<div class="ps-section-head is-center ps-reveal"><h2 class="ps-h2">{{ $d['heading'] }}</h2></div>@endif
            <dl class="ps-stats ps-reveal" style="--cols: {{ min(4, count($items)) }}">
                @foreach ($items as $item)
                    <div class="ps-stat"><dt>{{ $item['label'] ?? '' }}</dt><dd>{{ $item['value'] }}</dd></div>
                @endforeach
            </dl>
        </div>
    </section>
@endif
