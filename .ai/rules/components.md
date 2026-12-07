---
paths:
  - 'app/Livewire/CommandPalette.php,app/Providers/Filament/AdminPanelProvider.php,resources/views/filament/components/command-palette-trigger.blade.php'
---

# Components

## The Ctrl+K command palette is the panel's only search
Filament's global search field is off (->globalSearch(false)). The top-bar Search box is command-palette-trigger.blade.php, rendered at GLOBAL_SEARCH_BEFORE; it dispatches the window event open-command-palette, which the palette listens for. Record search covers the four recruitment resources first, then every other panel resource that canGloballySearch(), so a new resource with a record title is found without editing the palette. Filament::getGlobalSearchProvider() is null: test search through Livewire::test(CommandPalette::class)->set('search', …)->get('results') (CrossTenantPanelTest does), or through Resource::getGlobalSearchResults() for one resource's own config.
