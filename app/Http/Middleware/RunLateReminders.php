<?php

namespace App\Http\Middleware;

use App\Services\Notices\LateReminders;
use App\Services\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

use function Illuminate\Support\defer;

/**
 * After a panel page has been sent, sends the client's reminders if the server has not done so in time (LateReminders).
 * The page never waits for them.
 */
class RunLateReminders
{
    public function handle(Request $request, Closure $next): Response
    {
        $tenant = TenantContext::current()->tenant();

        if ($tenant !== null && config('queue.late_reminders', true)) {
            defer(fn () => TenantContext::current()->run($tenant, function (): void {
                app(LateReminders::class)->sendIfLate();
            }));
        }

        return $next($request);
    }
}
