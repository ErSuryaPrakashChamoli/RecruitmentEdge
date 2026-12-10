{{--
    The top-bar Search box. It opens the Ctrl/Cmd+K command palette (App\Livewire\CommandPalette),
    which replaces Filament's own global search field, so the panel has one search.
--}}
@php
    $shortcut = \Filament\Support\Enums\Platform::detect() === \Filament\Support\Enums\Platform::Mac ? '⌘K' : 'Ctrl K';
@endphp

<div class="fi-global-search-ctn">
    <div class="fi-global-search">
        <div class="fi-global-search-field" x-data>
            <x-filament::input.wrapper
                :prefix-icon="\Filament\Support\Icons\Heroicon::MagnifyingGlass"
                inline-prefix
                :suffix="$shortcut"
                inline-suffix
            >
                <input
                    type="search"
                    readonly
                    placeholder="{{ __('filament-panels::global-search.field.placeholder') }}"
                    aria-label="{{ __('filament-panels::global-search.field.label') }} ({{ $shortcut }})"
                    aria-haspopup="dialog"
                    data-command-palette-trigger
                    x-on:click="$dispatch('open-command-palette')"
                    x-on:keydown.enter.prevent="$dispatch('open-command-palette')"
                    class="fi-input fi-input-has-inline-prefix cursor-pointer"
                />
            </x-filament::input.wrapper>
        </div>
    </div>
</div>
