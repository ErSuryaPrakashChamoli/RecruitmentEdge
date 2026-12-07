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
 * SaaS-1/2: tenant middleware for the panel's tenant-less profile page (persistent — Livewire
 * updates run it too). The identity on that page is global, but the employee details, the photo
 * and the page's topbar (notifications bell, command palette) belong to a tenant: the working
 * tenant (TenantSelectionService::workingTenant — the one last entered in this session, else the
 * default, each re-checked against the membership on every request). Being persistent, it also
 * covers the bell's polling and the palette's updates, which never boot the page itself. With no
 * working tenant the request stays tenant-less: the page shows the identity only and no bell.
 */
class SetWorkingTenantContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Filament::auth()->user();
        $tenant = $user instanceof User ? app(TenantSelectionService::class)->workingTenant($user, $request->hasSession() ? $request->session() : null) : null;

        if ($tenant instanceof Tenant) {
            TenantContext::current()->setTenant($tenant);
        }

        return $next($request);
    }
}
