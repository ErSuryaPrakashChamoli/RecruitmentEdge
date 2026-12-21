<?php

namespace App\Services\Notices;

use App\Filament\Pages\QueueHealth;
use App\Services\Metrics\MetricPeriod;
use App\Services\NotificationDispatchService;
use App\Services\PlatformAlertService;
use App\Services\QueueHealthService;
use App\Services\SchedulerHeartbeat;
use App\Services\Tenancy\TenantCache;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;

/**
 * The reminders that no action of a person sets off (feedback that is due, an offer about to expire, the morning's summary)
 * come from notifications:dispatch-alerts, once an hour. It needs the scheduler and a queue worker on the server; where one
 * of them stands still nobody is reminded of anything, and nobody notices (owner, 2026-12-21).
 *
 * So when a client's reminders are late, the next page somebody opens there sends them after it has been shown
 * (RunLateReminders), and whoever manages the settings is told once a day that work is waiting on the server. While the
 * scheduler and the worker run, this does nothing.
 */
class LateReminders
{
    private const string TASK = 'notifications:dispatch-alerts';

    /**
     * An hourly run and some patience.
     */
    private const int LATE_AFTER_MINUTES = 75;

    private const int NEXT_TRY_MINUTES = 15;

    public function __construct(
        private readonly QueueHealthService $queues,
        private readonly SchedulerHeartbeat $scheduler,
        private readonly PlatformAlertService $administrators,
        private readonly NotificationDispatchService $notifications,
    ) {}

    /**
     * Called by the task itself, however it was started.
     */
    public function recordRun(): void
    {
        Cache::forever(TenantCache::key('reminders:last-run'), now()->getTimestamp());
    }

    public function sendIfLate(): void
    {
        if (! $this->areLate() || ! Cache::add(TenantCache::key('reminders:late-run'), true, now()->addMinutes(self::NEXT_TRY_MINUTES))) {
            return;
        }

        Artisan::call(self::TASK);
        $this->tellAdministrators();
    }

    private function areLate(): bool
    {
        return (int) Cache::get(TenantCache::key('reminders:last-run'), 0) < now()->subMinutes(self::LATE_AFTER_MINUTES)->getTimestamp();
    }

    /**
     * Said only when something shows that the server stands still: a scheduler that once ran and stopped, or work that has
     * been waiting. A cache that was just cleared shows neither.
     */
    private function tellAdministrators(): void
    {
        $lastTick = $this->scheduler->lastTick();
        $waitingMinutes = (int) collect($this->queues->queues())->max('oldest_minutes');

        $problems = array_filter([
            $lastTick?->lt(now()->subMinutes(QueueHealthService::HEARTBEAT_ALERT_MINUTES)) ? 'The scheduled tasks last ran '.$lastTick->diffForHumans().'.' : null,
            $waitingMinutes > QueueHealthService::OLDEST_JOB_ALERT_MINUTES ? 'Emails and other background work have been waiting for '.now()->subMinutes($waitingMinutes)->diffForHumans(syntax: true).'.' : null,
        ]);

        if ($problems === []) {
            return;
        }

        foreach ($this->administrators->recipients() as $administrator) {
            $this->notifications->alert(
                $administrator,
                'Platform',
                'Background work is not running',
                implode(' ', $problems).' Ask whoever looks after the server to start the queue worker and the scheduler. Notices in this bell still arrive.',
                'danger',
                QueueHealth::getUrl(),
                'background-work-stopped-'.MetricPeriod::now()->toDateString(),
            );
        }
    }
}
