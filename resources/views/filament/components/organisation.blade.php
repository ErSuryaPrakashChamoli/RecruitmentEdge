{{--
    The organisation you are working in: in the top bar, and on a phone in the menu drawer (theme.css shows one of them).
    It opens the switcher for a person who belongs to more than one; for everyone else it is a plain name, not a button
    that opens nothing. $this is the Filament Livewire component around it, Topbar or Sidebar.
--}}
@php
    $tenant = filament()->getTenant();
    $hasMenu = filled($this->getSwitchableTenants()) || filled($this->getTenantMenuItems());
@endphp

<div class="re-organisation" title="{{ filament()->getTenantName($tenant) }}">
    @if ($hasMenu)
        <x-filament-panels::tenant-menu teleport />
    @else
        <x-filament-panels::avatar.tenant :tenant="$tenant" loading="lazy" />
        <span class="re-organisation-name">{{ filament()->getTenantName($tenant) }}</span>
    @endif
</div>
