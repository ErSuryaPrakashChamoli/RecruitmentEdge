<?php

namespace App\Services\Notices;

use Closure;
use Throwable;

/**
 * Job middleware of the listeners that tell staff (TellsStaff). They run inside the request that did the work, after it
 * is saved: a notice that cannot be made is reported, and the person who did the work sees it done, not an error page.
 */
class ReportFailedNotice
{
    public function handle(object $listener, Closure $next): void
    {
        try {
            $next($listener);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
