{{--
    The menu shows one open module at a time. On load that is the module of the current page: the list of closed modules
    is written where Filament's own script, right after the menu, reads it before the first paint, so nothing jumps.
    Opening another module closes the one that was open, and its pages are scrolled into sight. A module in which the person has a single page goes straight to it.
--}}
@php
    $closed = collect(filament()->getNavigation())
        ->filter(fn (\Filament\Navigation\NavigationGroup $group): bool => $group->isCollapsible() && filled($group->getLabel()) && ! $group->isActive())
        ->map(fn (\Filament\Navigation\NavigationGroup $group): string => (string) $group->getLabel())
        ->values();
@endphp

<script>
    localStorage.setItem('filament:sidebar:collapsed_groups', JSON.stringify(@js($closed)));
</script>

<div
    class="hidden"
    x-data
    x-init="
        $watch('$store.sidebar.collapsedGroups', (closed, before) => {
            const modules = [...$root.parentElement.querySelectorAll('.re-module.fi-collapsible')]
            const opened = modules.find(({ dataset }) => before?.includes(dataset.groupLabel) && ! closed.includes(dataset.groupLabel))

            if (! opened) return

            const others = modules.filter((module) => module !== opened).map((module) => module.dataset.groupLabel)
            $store.sidebar.collapsedGroups = [...new Set([...closed, ...others])]

            const pages = opened.querySelectorAll('.fi-sidebar-group-items a[href]')

            if (pages.length === 1 && ! opened.classList.contains('fi-active')) return pages[0].click()

            // Once the modules have finished moving, pages that opened below the menu's edge come into sight.
            setTimeout(() => {
                const menu = $root.closest('.fi-sidebar-nav').getBoundingClientRect()
                const module = opened.getBoundingClientRect()
                const hidden = Math.min(module.bottom + 12 - menu.bottom, module.top - menu.top)
                const still = matchMedia('(prefers-reduced-motion: reduce)').matches

                if (hidden > 0) $root.closest('.fi-sidebar-nav').scrollBy({ top: hidden, behavior: still ? 'auto' : 'smooth' })
            }, 240)
        })
    "
></div>
