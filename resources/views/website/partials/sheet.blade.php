{{-- The phone menu: every menu as an accordion, then the call to action and sign-in pinned at the bottom. --}}
@php
    use App\Services\Website\SiteIcons;
    use App\Services\Website\SiteLink;
@endphp
<div class="ps-sheet" id="ps-sheet" data-ps-sheet role="dialog" aria-modal="true" aria-label="Menu" aria-hidden="true">
    <div class="ps-sheet-head">
        @include('website.partials.brand', ['site' => $site])
        <button type="button" class="ps-burger is-shown" data-ps-sheet-close aria-label="Close menu">{{ svg('heroicon-o-x-mark', '', ['aria-hidden' => 'true']) }}</button>
    </div>
    <nav class="ps-sheet-body" aria-label="Menu">
        @foreach ($menus as $menu)
            @php
                $columns = array_values(array_filter((array) ($menu['columns'] ?? []), fn ($column) => is_array($column) && ! empty($column['links'])));
            @endphp
            @if ($columns === [])
                @if (filled($menu['url'] ?? null))<a class="ps-sheet-link" href="{{ SiteLink::href($menu['url']) }}">{{ $menu['label'] }}</a>@endif
            @else
                <details>
                    <summary>{{ $menu['label'] }} {{ svg('heroicon-m-chevron-down', 'ps-chev', ['aria-hidden' => 'true']) }}</summary>
                    <div class="ps-sheet-group">
                        @foreach ($columns as $column)
                            @if (filled($column['heading'] ?? null))<p class="ps-mega-heading">{{ $column['heading'] }}</p>@endif
                            @foreach ((array) $column['links'] as $link)
                                @continue(! is_array($link) || blank($link['label'] ?? null))
                                <a href="{{ SiteLink::href($link['url'] ?? '') }}" data-hue="{{ SiteIcons::hue($link['hue'] ?? null) }}">
                                    @if (filled($link['icon'] ?? null))<span class="ps-tile is-small">{{ SiteIcons::render($link['icon']) }}</span>@endif
                                    <span>{{ $link['label'] }}</span>
                                </a>
                            @endforeach
                        @endforeach
                        @if (filled($menu['url'] ?? null))
                            <a class="ps-link" href="{{ SiteLink::href($menu['url']) }}">Overview <span class="ps-sr">of {{ $menu['label'] }}</span> <span class="ps-arrow" aria-hidden="true">→</span></a>
                        @endif
                    </div>
                </details>
            @endif
        @endforeach
    </nav>
    <div class="ps-sheet-foot">
        @if ($cta)<a class="ps-btn ps-btn-primary" href="{{ $cta['url'] }}">{{ $cta['label'] }}</a>@endif
        @if ($signIn)<a class="ps-btn ps-btn-ghost" href="{{ $signIn['url'] }}">{{ $signIn['label'] }}</a>@endif
    </div>
</div>
