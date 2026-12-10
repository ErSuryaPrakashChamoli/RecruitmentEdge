---
paths:
  - 'app/Filament/Pages/Profile.php,app/Providers/Filament/AdminPanelProvider.php,app/Http/Middleware/SetWorkingTenantContext.php'
---

# Middleware

## A tenant-less page sets its tenant in persistent route middleware, never in boot()
/admin/profile has no {tenant}, so SetTenantContextFromPanel never runs for it. Setting the tenant in the page's boot() covers only updates to that component: the notifications bell (polls every 30s), command palette etc. send their own Livewire updates that never boot the page, and DatabaseNotification threw MissingTenantContext (500 over the profile). The profile's working tenant is set by SetWorkingTenantContext: Profile::$routeMiddleware + AdminPanelProvider ->persistentMiddleware([...]) so Livewire re-runs it for every update whose snapshot path is the profile. Do the same for any new tenant-less page that works in a tenant. Test: TenantSwitchingTest "the profile's notifications bell refreshes in the working tenant" (replays Filament\Livewire\DatabaseNotifications — the panel's subclass, not 'database-notifications').
