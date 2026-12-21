<?php

namespace App\Listeners\Concerns;

use App\Services\Notices\ReportFailedNotice;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What every listener that tells staff about a change needs. It runs as soon as the change is committed, in the same
 * request, so that the notice is in the bell at once and arrives whether or not a queue worker is running (owner,
 * 2026-12-21). The class using it implements ShouldQueue and ShouldBeEncrypted: what it does stays a job, on the `sync`
 * connection.
 */
trait TellsStaff
{
    public string $connection = 'sync';

    /**
     * Used only by a job that was left waiting before the notices stopped using a worker.
     */
    public string $queue = 'notifications';

    public int $tries = 3;

    /**
     * @var array<int, int>
     */
    public array $backoff = [10, 60];

    /**
     * Nobody needs a notice about a record that is gone.
     */
    public bool $deleteWhenMissingModels = true;

    /**
     * @return list<object>
     */
    public function middleware(object $event): array
    {
        return [new ReportFailedNotice];
    }

    /**
     * Recorded with the event and the kind of error only, never the content.
     */
    public function failed(object $event, Throwable $exception): void
    {
        Log::error('queue.listener_failed', ['listener' => static::class, 'event' => $event::class, 'error' => $exception::class]);
    }
}
