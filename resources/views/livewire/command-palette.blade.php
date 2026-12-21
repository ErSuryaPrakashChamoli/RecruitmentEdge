<<<<<<< HEAD
<<<<<<< HEAD
<div
    x-data
    @keydown.window.prevent.cmd.k="$wire.open()"
    @keydown.window.prevent.ctrl.k="$wire.open()"
    @keydown.window.escape="$wire.close()"
    @open-command-palette.window="$wire.open()"
>
    @if ($isOpen)
        <div class="fixed inset-0 z-[100] flex items-start justify-center bg-gray-950/50 pt-24" wire:click.self="close">
            <div class="w-full max-w-xl overflow-hidden rounded-xl border border-gray-200 bg-white shadow-2xl dark:border-white/10 dark:bg-gray-900">
                <div class="flex items-center gap-2 border-b border-gray-100 px-4 py-3 dark:border-white/5">
                    <x-filament::icon icon="heroicon-o-magnifying-glass" class="h-5 w-5 text-gray-400" />
                    <input
                        type="text"
                        wire:model.live.debounce.300ms="search"
                        placeholder="Search candidates, applications, requisitions, offers, pages, or run a command..."
                        autofocus
                        class="w-full border-0 bg-transparent text-sm text-gray-950 placeholder:text-gray-400 focus:outline-none focus:ring-0 dark:text-white"
                    />
                    <kbd class="rounded border border-gray-200 px-1.5 py-0.5 text-xs text-gray-400 dark:border-white/10">Esc</kbd>
                </div>
=======
{{-- The command search: one box for candidates, actions and pages. Opening, closing and moving happen in the browser (reCommandSearch). --}}
<div x-data="reCommandSearch()" x-on:command-search-open.window="open()" x-on:keydown.window="shortcut($event)">
    <div x-show="isOpen" x-cloak x-on:click="close()" x-transition.opacity.duration.120ms class="re-command-overlay" aria-hidden="true"></div>
>>>>>>> main
=======
{{-- The command search: one box for candidates, actions and pages. Opening, closing and moving happen in the browser (reCommandSearch). --}}
<div x-data="reCommandSearch()" x-on:command-search-open.window="open()" x-on:keydown.window="shortcut($event)">
    <div x-show="isOpen" x-cloak x-on:click="close()" x-transition.opacity.duration.120ms class="re-command-overlay" aria-hidden="true"></div>
>>>>>>> main

    <div x-show="isOpen" x-cloak x-trap.noscroll="isOpen" x-on:keydown.escape.prevent.stop="close()" class="re-command" role="dialog" aria-modal="true" aria-label="Search candidates, actions and pages">
        <div class="re-command-head">
            <x-filament::icon icon="heroicon-m-magnifying-glass" class="re-command-glyph" />
            <input
                x-ref="input"
                type="text"
                wire:model.live.debounce.200ms="search"
                class="re-command-input"
                autocomplete="off"
                spellcheck="false"
                role="combobox"
                aria-expanded="true"
                aria-controls="re-command-list"
                x-bind:aria-activedescendant="activeId"
                placeholder="{{ $picking ? 'Type a name to narrow the list' : match ($mode) { 'actions' => 'What do you want to do?', 'candidates' => 'Candidate name, mobile, email or code', default => 'Search a candidate, or type what you want to do' } }}"
                x-on:keydown.arrow-down.prevent="move(1)"
                x-on:keydown.arrow-up.prevent="move(-1)"
                x-on:keydown.enter.prevent="choose()"
                x-on:keydown.tab="nextMode($event)"
                x-on:keydown.backspace="if ($el.value === '' && $wire.picking) pick(null)"
            />
            <span wire:loading.delay.short class="re-command-busy" role="status"><span class="sr-only">Searching</span></span>
            <button type="button" class="re-command-close" x-on:click="close()" aria-label="Close search"><kbd>Esc</kbd></button>
        </div>

        @if ($picking)
            <div class="re-command-pick" role="status">
                <span><strong>{{ $this->pickTitle() }}</strong>: choose which one</span>
                <button type="button" x-on:click="pick(null)">Back to search</button>
            </div>
        @else
            <div class="re-command-modes" role="tablist" aria-label="What to search">
                @foreach (['all' => 'Everything', 'candidates' => 'Candidates', 'actions' => 'Actions'] as $key => $label)
                    <button type="button" role="tab" tabindex="-1" aria-selected="{{ $mode === $key ? 'true' : 'false' }}" x-on:click="setMode(@js($key))">{{ $label }}</button>
                @endforeach
            </div>
        @endif

        <div id="re-command-list" class="re-command-list" role="listbox" aria-label="Results" x-ref="list">
            @forelse ($groups as $group)
                <div role="group" aria-label="{{ $group['label'] }}" wire:key="group-{{ $group['key'] }}">
                    <p class="re-command-group" aria-hidden="true">{{ $group['label'] }}</p>
                    @foreach ($group['items'] as $item)
                        @php $domId = 're-command-'.md5($group['key'].$item['id']); @endphp
                        <div
                            id="{{ $domId }}"
                            wire:key="{{ $domId }}"
                            role="option"
                            class="re-command-item"
                            data-url="{{ $item['url'] ?? '' }}"
                            data-pick="{{ $item['pick'] ?? '' }}"
                            x-bind:aria-selected="(activeId === @js($domId)).toString()"
                            x-on:mousemove="activeId = @js($domId)"
                            x-on:click="choose($el, $event)"
                        >
                            @if (isset($item['avatar']))
                                <x-recruitment.avatar-initials :name="$item['avatar']" />
                            @else
                                <span class="re-command-icon"><x-filament::icon :icon="$item['icon']" class="size-4" /></span>
                            @endif
                            <span class="re-command-text">
                                <span class="re-command-title">{{ $item['title'] }}</span>
                                @if (filled($item['subtitle'] ?? null))
                                    <span class="re-command-sub">{{ $item['subtitle'] }}</span>
                                @endif
                            </span>
                            @if (($item['shortcuts'] ?? []) !== [])
                                <span class="re-command-shortcuts">
                                    @foreach ($item['shortcuts'] as $shortcut)
                                        <a href="{{ $shortcut['url'] }}" tabindex="-1" x-on:click.stop="close()">{{ $shortcut['label'] }}</a>
                                    @endforeach
                                </span>
                            @endif
                        </div>
                    @endforeach
                </div>
            @empty
                <p class="re-command-empty" role="status">
                    @if (! $isOpen)
                        Loading…
                    @elseif ($picking)
                        {{ filled($search) ? 'Nobody by that name is ready for this step.' : 'Nothing is ready for this step right now, or you don’t have permission for it.' }}
                    @elseif (filled($search))
                        Nothing found for “{{ $search }}”. Only what you have access to is searched.
                    @else
                        Start typing to search.
                    @endif
                </p>
            @endforelse
        </div>

        <p class="re-command-foot" aria-hidden="true">
            <span><kbd>↑</kbd><kbd>↓</kbd> move</span>
            <span><kbd>Enter</kbd> open</span>
            <span><kbd>Tab</kbd> everything, candidates or actions</span>
            <span><kbd>/</kbd> or <kbd>Ctrl K</kbd> opens this anywhere</span>
        </p>
    </div>
</div>
