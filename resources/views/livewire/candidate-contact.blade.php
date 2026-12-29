{{-- The person's own phone, WhatsApp and mail app, one click each; then "how did it go?" for those who log activity. --}}
<div @class(['re-person-contact' => $chips, 'flex items-center gap-1.5' => ! $chips])>
    @foreach ($links as $link)
        @php($ask = $canLog ? "mountAction('contactMade', { channel: '{$link['channel']}' })" : ($link['url'] === null ? "mountAction('scanToCall')" : null))
        @if ($chips)
            @if ($link['url'] === null)
                <button type="button" title="{{ $link['tooltip'] }}" class="re-chip-link" wire:click="{{ $ask }}"><x-filament::icon :icon="'heroicon-m-'.$link['icon']" class="size-4" />{{ $link['text'] }}</button>
            @else
                <a href="{{ $link['url'] }}" title="{{ $link['tooltip'] }}" class="re-chip-link"
                    @if ($link['newTab']) target="_blank" rel="noopener" @endif
                    @if ($ask) wire:click="{{ $ask }}" @endif
                ><x-filament::icon :icon="'heroicon-m-'.$link['icon']" class="size-4" />{{ $link['text'] }}</a>
            @endif
        @else
            <x-filament::icon-button
                :icon="'heroicon-o-'.$link['icon']"
                :label="$link['label']"
                :tooltip="$link['tooltip']"
                :tag="$link['url'] === null ? 'button' : 'a'"
                :href="$link['url']"
                :target="$link['newTab'] ? '_blank' : null"
                :wire:click="$ask"
            />
        @endif
    @endforeach

    @if ($showSettings)
        <x-filament::icon-button
            icon="heroicon-o-cog-6-tooth"
            color="gray"
            label="My contact settings"
            tooltip="Choose which apps open"
            wire:click="mountAction('contactSettings')"
        />
    @endif

    <x-filament-actions::modals />
</div>
