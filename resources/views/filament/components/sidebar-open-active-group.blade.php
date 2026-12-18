{{--
    Opens the menu group of the page you are on. Rarely used groups start collapsed and Filament remembers that per
    browser, which would otherwise hide where you are after following a link into one of them.
--}}
<div
    class="hidden"
    x-data
    x-init="
        $nextTick(() => {
            const label = $root.closest('.fi-sidebar-nav')?.querySelector('.fi-sidebar-group.fi-active')?.dataset.groupLabel

            if (label && $store.sidebar.groupIsCollapsed(label)) {
                $store.sidebar.toggleCollapsedGroup(label)
            }
        })
    "
></div>
