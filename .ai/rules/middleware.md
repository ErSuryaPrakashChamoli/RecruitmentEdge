---
paths:
<<<<<<< HEAD
  - 'app/Filament/Pages/Profile.php,app/Providers/Filament/AdminPanelProvider.php,app/Http/Middleware/SetWorkingTenantContext.php'
=======
  - 'app/Providers/Filament/AdminPanelProvider.php,app/Filament/Pages/Profile.php,app/Http/Middleware/SetWorkingTenantContext.php'
>>>>>>> production
---

# Middleware

<<<<<<< HEAD
## A tenant-less page sets its tenant in persistent route middleware, never in boot()
/admin/profile has no {tenant}, so SetTenantContextFromPanel never runs for it. Setting the tenant in the page's boot() covers only updates to that component: the notifications bell (polls every 30s), command palette etc. send their own Livewire updates that never boot the page, and DatabaseNotification threw MissingTenantContext (500 over the profile). The profile's working tenant is set by SetWorkingTenantContext: Profile::$routeMiddleware + AdminPanelProvider ->persistentMiddleware([...]) so Livewire re-runs it for every update whose snapshot path is the profile. Do the same for any new tenant-less page that works in a tenant. Test: TenantSwitchingTest "the profile's notifications bell refreshes in the working tenant" (replays Filament\Livewire\DatabaseNotifications — the panel's subclass, not 'database-notifications').
=======
## A tenant-less page sets its tenant in persistent route middleware, never in boot()/mount()
If a page outside /admin/{tenant} sets the tenant in its own boot() or mount(), only that page's requests get it. The topbar (notifications bell, command palette) still sees a tenant while rendering and mounts tenant-owned components. Their own Livewire requests (the bell's polling, the lazy load) never boot the page, so they ran with no tenant and threw MissingTenantContext (production 500 on /admin/profile, 2026-12-07). The profile page now uses SetWorkingTenantContext: route middleware via Profile::$routeMiddleware, registered with the panel's ->persistentMiddleware(), so every Livewire request from that page runs in the same working tenant. Test: TenantSwitchingTest "the notifications bell on the profile page polls in the working tenant".
>>>>>>> production
