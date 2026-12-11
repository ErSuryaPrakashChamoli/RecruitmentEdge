<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Models\User;
use App\Services\Identity\TenantSelectionService;
use App\Services\Tenancy\TenantContext;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * SaaS-1/2: route middleware of a tenant-less panel page that still works in a tenant (the profile):
 * makes the person's working tenant — the one last entered in this session, else their default,
 * each re-checked against their membership (TenantSelectionService::workingTenant) — the request's
 * TenantContext. With no such tenant, none is set and the page shows the global identity only.
 *
 * Persistent (AdminPanelProvider), so every Livewire update from the page runs it too: the
 * notifications bell's poll and the command palette are their own requests, which never boot the
 * page component, and without this they would query tenant-owned data with no tenant.
 */
class SetWorkingTenantContext
{
    public function __construct(private readonly TenantSelectionService $selection) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = Filament::auth()->user();
        $tenant = $user instanceof User ? $this->selection->workingTenant($user, $request->hasSession() ? $request->session() : null) : null;

        if ($tenant instanceof Tenant) {
            TenantContext::current()->setTenant($tenant);
        }

        return $next($request);
    }
}
