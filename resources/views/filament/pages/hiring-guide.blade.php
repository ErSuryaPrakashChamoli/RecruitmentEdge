<x-filament-panels::page>
    <p class="text-sm text-gray-600 dark:text-gray-400">
        Looking for a person or an action? Press <kbd class="re-key">Ctrl K</kbd> or <kbd class="re-key">/</kbd> on any page and type a name, a mobile number or what you want to do.
    </p>

    <div class="grid grid-cols-1 gap-4 lg:grid-cols-2 2xl:grid-cols-3">
        @foreach ($this->getJourney() as $step)
            <x-filament::section class="re-guide-step">
                <x-slot name="heading">
                    <span class="flex items-center gap-2.5">
                        <span class="grid h-7 w-7 place-items-center rounded-full bg-primary-600 text-xs font-semibold text-white">{{ $step['number'] }}</span>
                        {{ $step['title'] }}
                    </span>
                </x-slot>
                <x-slot name="description">{{ $step['guide']['purpose'] }}</x-slot>
                @if ($step['url'])
                    <x-slot name="afterHeader">
                        <x-filament::button tag="a" :href="$step['url']" size="sm" color="gray" icon="heroicon-m-arrow-right" icon-position="after">Open</x-filament::button>
                    </x-slot>
                @endif

                <ol class="re-guide-steps">
                    @foreach ($step['guide']['steps'] as $text)
                        <li>{{ $text }}</li>
                    @endforeach
                </ol>
            </x-filament::section>
        @endforeach
    </div>

    @foreach ($this->getChapters() as $chapter => $pages)
        <section aria-label="{{ $chapter }}">
            <h2 class="mb-2 text-sm font-semibold text-gray-950 dark:text-white">{{ $chapter }}</h2>
            <div class="grid grid-cols-1 gap-3 md:grid-cols-2 2xl:grid-cols-4">
                @foreach ($pages as $page)
                    <a href="{{ $page['url'] }}" class="re-guide-card">
                        <span class="block text-sm font-semibold text-gray-950 dark:text-white">{{ $page['title'] }}</span>
                        <span class="mt-0.5 block text-sm text-gray-600 dark:text-gray-400">{{ $page['guide']['purpose'] }}</span>
                    </a>
                @endforeach
            </div>
        </section>
    @endforeach
</x-filament-panels::page>
