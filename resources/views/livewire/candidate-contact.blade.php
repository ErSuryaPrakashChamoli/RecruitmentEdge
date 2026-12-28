{{-- The person's own phone, WhatsApp and mail program, one click each; then "how did it go?" for those who log activity. --}}
<div @class(['re-person-contact' => $chips, 'flex items-center gap-1.5' => ! $chips])>
    @foreach ($links as $link)
        @php($ask = $canLog ? "mountAction('contactMade', { channel: '{$link['channel']}' })" : null)
        @if ($chips)
            <a href="{{ $link['url'] }}" title="{{ $link['tooltip'] }}" class="re-chip-link"
                @if ($link['newTab']) target="_blank" rel="noopener" @endif
                @if ($ask) wire:click="{{ $ask }}" @endif
            ><x-filament::icon :icon="'heroicon-m-'.$link['icon']" class="size-4" />{{ $link['text'] }}</a>
        @else
            <x-filament::icon-button
                :icon="'heroicon-o-'.$link['icon']"
                :label="$link['label']"
                :tooltip="$link['tooltip']"
                tag="a"
                :href="$link['url']"
                :target="$link['newTab'] ? '_blank' : null"
                :wire:click="$ask"
            />
        @endif
    @endforeach

    <x-filament-actions::modals />
</div>
