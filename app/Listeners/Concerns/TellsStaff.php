<?php

namespace App\Listeners\Concerns;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What every listener that tells staff about a change needs to run on the `notifications` queue. The class using it
 * implements ShouldQueue and ShouldBeEncrypted.
 */
trait TellsStaff
{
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
     * Recorded with the event and the kind of error only, never the content.
     */
    public function failed(object $event, Throwable $exception): void
    {
        Log::error('queue.listener_failed', ['listener' => static::class, 'event' => $event::class, 'error' => $exception::class]);
    }
}
