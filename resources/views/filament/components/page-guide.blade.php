{{-- The line under a page's title: what the page is for, with its steps and the next page one click away. $guide: PageGuide entry or null --}}
@if ($guide)
    @php
        $next = $guide['next'] ?? null;
        $next = $next !== null && $next::canAccess() ? $next : null;
    @endphp

    <div class="fi-header-subheading re-guide">
        <span>{{ $guide['purpose'] }}</span>

        <x-filament::modal width="lg" icon="heroicon-o-light-bulb">
            <x-slot name="trigger">
                <button type="button" class="re-guide-trigger">How it works</button>
            </x-slot>
            <x-slot name="heading">How this page works</x-slot>
            <x-slot name="description">{{ $guide['purpose'] }}</x-slot>

            <ol class="re-guide-steps">
                @foreach ($guide['steps'] as $step)
                    <li>{{ $step }}</li>
                @endforeach
            </ol>

            @if ($next)
                <x-slot name="footer">
                    <x-filament::button tag="a" :href="$next::getUrl()" icon="heroicon-m-arrow-right" icon-position="after" color="gray">
                        Next: {{ $next::getNavigationLabel() }}
                    </x-filament::button>
                </x-slot>
            @endif
        </x-filament::modal>
    </div>
@endif
