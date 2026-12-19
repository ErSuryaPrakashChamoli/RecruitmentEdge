{{--
    The bell in the top bar, in place of Filament's own trigger: it offers the latest notifications (Filament's panel at
    the side) or the full list (Notification Center). Filament wraps this view in an element that opens the panel on any
    click, so clicks stop here and only the first option opens it.
--}}
<div x-on:click.stop>
    <x-filament::dropdown placement="bottom-end" teleport wire:key="notifications-menu">
        <x-slot name="trigger">
            <x-filament::icon-button
                :badge="$unreadNotificationsCount ?: null"
                color="gray"
                :icon="\Filament\Support\Icons\Heroicon::OutlinedBell"
                icon-size="lg"
                :label="$unreadNotificationsCount ? 'Notifications, '.$unreadNotificationsCount.' unread' : 'Notifications'"
                class="fi-topbar-database-notifications-btn"
            />
        </x-slot>

        <x-filament::dropdown.list>
            <x-filament::dropdown.list.item
                :icon="\Filament\Support\Icons\Heroicon::OutlinedBell"
                :badge="$unreadNotificationsCount ?: null"
                x-on:click="close(); $dispatch('open-modal', { id: 'database-notifications' })"
            >
                Latest notifications
            </x-filament::dropdown.list.item>

            <x-filament::dropdown.list.item
                tag="a"
                :href="\App\Filament\Pages\NotificationCenter::getUrl()"
                :icon="\Filament\Support\Icons\Heroicon::OutlinedQueueList"
            >
                Notification list
            </x-filament::dropdown.list.item>
        </x-filament::dropdown.list>
    </x-filament::dropdown>
</div>
