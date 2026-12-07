---
paths:
  - 'app/Providers/Filament/AdminPanelProvider.php,app/Filament/Pages/Profile.php,app/Http/Middleware/SetWorkingTenantContext.php'
---

# Middleware

## A tenant-less page sets its tenant in persistent route middleware, never in boot()/mount()
If a page outside /admin/{tenant} sets the tenant in its own boot() or mount(), only that page's requests get it. The topbar (notifications bell, command palette) still sees a tenant while rendering and mounts tenant-owned components. Their own Livewire requests (the bell's polling, the lazy load) never boot the page, so they ran with no tenant and threw MissingTenantContext (production 500 on /admin/profile, 2026-12-07). The profile page now uses SetWorkingTenantContext: route middleware via Profile::$routeMiddleware, registered with the panel's ->persistentMiddleware(), so every Livewire request from that page runs in the same working tenant. Test: TenantSwitchingTest "the notifications bell on the profile page polls in the working tenant".
