<x-filament-panels::page>
    <ol class="grid grid-cols-1 gap-3 rounded-xl border border-gray-200 bg-white p-4 text-sm sm:grid-cols-3 dark:border-white/10 dark:bg-gray-900" aria-label="How the library works">
        @foreach ([
            ['Choose', 'Pick a kind of template below and open the preview.'],
            ['Add', 'One click copies it to your workspace. Nothing you have is changed.'],
            ['Make it yours', 'Open it on the screen named on the card and edit the wording.'],
        ] as [$step, $explanation])
            <li class="flex items-start gap-3">
                <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-primary-600 text-xs font-semibold text-white" aria-hidden="true">{{ $loop->iteration }}</span>
                <span class="text-gray-600 dark:text-gray-300"><strong class="font-semibold text-gray-950 dark:text-white">{{ $step }}.</strong> {{ $explanation }}</span>
            </li>
        @endforeach
    </ol>

    <x-filament::tabs label="Kinds of template">
        @foreach (static::visibleCategories() as $tab)
            <x-filament::tabs.item
                :active="$tab === $category"
                wire:key="template-tab-{{ $tab->value }}"
                wire:click="showCategory('{{ $tab->value }}')"
            >
                {{ $tab->label() }}
            </x-filament::tabs.item>
        @endforeach
    </x-filament::tabs>

    <x-filament::section :heading="$category->label()" :description="$category->howToUse()" compact>
        <x-slot name="afterHeader">
            <x-filament::button tag="a" :href="$url" size="sm" color="gray" icon="heroicon-o-arrow-top-right-on-square">
                Open {{ \Illuminate\Support\Str::afterLast($location, '→ ') }}
            </x-filament::button>
            @if ($category->isInstallable() && $templates->sum('missing') > 0)
                <x-filament::button size="sm" icon="heroicon-o-plus" wire:click="mountAction('addAll', { category: '{{ $category->value }}' })">Add all</x-filament::button>
            @endif
        </x-slot>

        <div class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
            @foreach ($templates as $template)
                @php
                    $arguments = "{ category: '{$category->value}', key: '{$template['key']}' }";
                @endphp

                <article wire:key="template-{{ $category->value }}-{{ $template['key'] }}" class="flex flex-col gap-3 rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900">
                    <div class="flex items-start justify-between gap-2">
                        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ $template['name'] }}</h3>
                        @if ($category->isInstallable() && $template['missing'] === 0)
                            <x-filament::badge color="success" size="sm" icon="heroicon-m-check">Added</x-filament::badge>
                        @endif
                    </div>

                    <p class="text-sm text-gray-600 dark:text-gray-300">{{ $template['use_when'] }}</p>

                    <div class="flex flex-wrap items-center gap-2">
                        @switch($category)
                            @case(\App\Enums\TemplateLibraryCategory::Messages)
                                @foreach ($template['channels'] as $channel)
                                    <x-filament::badge color="gray" size="sm">{{ $channel->label() }}</x-filament::badge>
                                @endforeach
                                <x-filament::badge :color="$template['automatic'] ? 'info' : 'gray'" size="sm">{{ $template['automatic'] ? 'Sent automatically when Active' : 'You choose when to send' }}</x-filament::badge>
                                @break
                            @case(\App\Enums\TemplateLibraryCategory::Pipelines)
                                <x-filament::badge color="gray" size="sm">{{ count($template['stages']) }} stages</x-filament::badge>
                                @break
                            @case(\App\Enums\TemplateLibraryCategory::CandidateSources)
                            @case(\App\Enums\TemplateLibraryCategory::RejectionReasons)
                                <x-filament::badge color="gray" size="sm">{{ count($template['records']) }} in this set</x-filament::badge>
                                @break
                            @case(\App\Enums\TemplateLibraryCategory::Automation)
                                <x-filament::badge color="gray" size="sm">{{ count($template['recipes']) }} recipes</x-filament::badge>
                                @break
                            @case(\App\Enums\TemplateLibraryCategory::ImportFiles)
                                <x-filament::badge color="gray" size="sm">CSV, opens in Excel</x-filament::badge>
                                @break
                        @endswitch
                    </div>

                    <p class="mt-auto text-xs text-gray-500 dark:text-gray-400">Find it later: <span class="font-medium text-gray-700 dark:text-gray-300">{{ $location }}</span></p>

                    <div class="flex flex-wrap items-center gap-2">
                        <x-filament::button size="sm" color="gray" icon="heroicon-o-eye" wire:click="mountAction('preview', {{ $arguments }})" aria-label="Preview {{ $template['name'] }}">Preview</x-filament::button>

                        @if ($category->isInstallable())
                            @if ($template['missing'] === 0)
                                <x-filament::button size="sm" color="gray" icon="heroicon-o-check" disabled>Already added</x-filament::button>
                            @else
                                <x-filament::button size="sm" icon="heroicon-o-plus" wire:click="mountAction('addTemplate', {{ $arguments }})" aria-label="Add {{ $template['name'] }} to your workspace">
                                    {{ $template['missing'] < $template['total'] ? "Add the missing {$template['missing']}" : 'Add to workspace' }}
                                </x-filament::button>
                            @endif
                        @elseif ($category === \App\Enums\TemplateLibraryCategory::JobDescriptions)
                            <x-filament::button size="sm" icon="heroicon-o-megaphone" wire:click="mountAction('useJobDescription', {{ $arguments }})">Use for a position</x-filament::button>
                        @elseif ($category === \App\Enums\TemplateLibraryCategory::ImportFiles)
                            <x-filament::button size="sm" icon="heroicon-o-arrow-down-tray" wire:click="mountAction('downloadImportFile', {{ $arguments }})">Download blank file</x-filament::button>
                        @else
                            <x-filament::button tag="a" :href="$url" size="sm" icon="heroicon-o-bolt">Choose a recipe</x-filament::button>
                        @endif
                    </div>
                </article>
            @endforeach
        </div>
    </x-filament::section>
</x-filament-panels::page>
