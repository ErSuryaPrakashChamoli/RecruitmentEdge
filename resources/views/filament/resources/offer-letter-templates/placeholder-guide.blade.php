{{-- The offer letter placeholder guide. $kinds and $rules: OfferLetterPlaceholderGuide --}}
<x-filament-panels::page>
    <x-filament::section heading="For every placeholder" icon="heroicon-o-information-circle">
        <ul class="list-disc space-y-1 ps-5 text-sm text-gray-700 dark:text-gray-300">
            @foreach ($rules as $rule)
                <li>{{ $rule }}</li>
            @endforeach
        </ul>
    </x-filament::section>

    @foreach ($kinds as $kind)
        <x-filament::section :heading="$kind['title']" :description="$kind['summary']" :id="'placeholders-'.$kind['key']" collapsible>
            <ul class="mb-4 list-disc space-y-1 ps-5 text-sm text-gray-700 dark:text-gray-300">
                @foreach ($kind['rules'] as $rule)
                    <li>{{ $rule }}</li>
                @endforeach
            </ul>

            @foreach ($kind['groups'] as $group)
                @if ($kind['key'] === \App\Services\OfferLetterPlaceholderGuide::WORDS)
                    <h3 class="mt-5 mb-2 text-sm font-semibold text-gray-950 dark:text-white">{{ $group['title'] }}</h3>
                @endif

                @if ($group['note'] !== null)
                    <p class="mb-2 text-xs text-gray-500 dark:text-gray-400">{{ $group['note'] }}</p>
                @endif

                <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-white/10">
                    <table class="w-full text-start text-sm">
                        <thead class="bg-gray-50 dark:bg-white/5">
                            <tr>
                                <th class="px-3 py-2 text-start font-medium text-gray-700 dark:text-gray-300">Placeholder</th>
                                <th class="px-3 py-2 text-start font-medium text-gray-700 dark:text-gray-300">Fills in</th>
                                <th class="px-3 py-2 text-start font-medium text-gray-700 dark:text-gray-300">Example</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-white/10">
                            @foreach ($group['placeholders'] as $placeholder)
                                <tr>
                                    <td class="px-3 py-2 align-top whitespace-nowrap">
                                        <span x-data="{ copied: false }" class="inline-flex items-center gap-1">
                                            <code class="font-mono text-gray-950 dark:text-white">{{ $placeholder['syntax'] }}</code>
                                            <button
                                                type="button"
                                                class="text-gray-400 hover:text-primary-600"
                                                x-on:click="window.navigator.clipboard.writeText(@js($placeholder['syntax'])); copied = true; setTimeout(() => copied = false, 1500)"
                                                x-bind:title="copied ? 'Copied' : 'Copy'"
                                                aria-label="Copy {{ $placeholder['syntax'] }}"
                                            >
                                                <x-filament::icon icon="heroicon-m-clipboard-document" class="h-4 w-4" x-show="! copied" />
                                                <x-filament::icon icon="heroicon-m-check" class="h-4 w-4 text-success-600" x-show="copied" x-cloak />
                                            </button>
                                        </span>
                                    </td>
                                    <td class="px-3 py-2 align-top text-gray-950 dark:text-white">
                                        {{ $placeholder['label'] }}
                                        @if ($placeholder['note'] !== null)
                                            <span class="mt-0.5 block text-xs text-gray-500 dark:text-gray-400">{{ $placeholder['note'] }}</span>
                                        @endif
                                    </td>
                                    <td class="px-3 py-2 align-top text-gray-600 dark:text-gray-400">{{ $placeholder['example'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endforeach
        </x-filament::section>
    @endforeach
</x-filament-panels::page>
