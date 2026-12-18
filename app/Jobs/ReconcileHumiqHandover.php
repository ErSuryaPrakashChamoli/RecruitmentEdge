<?php

namespace App\Jobs;

use App\Services\Integrations\Humiq\HumiqReconciliation;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reads one hand-over back from HumIQ's status endpoint (HumiqReconciliation), on the integrations
 * queue. A tenant job (TenantQueueGuard). One queued job per hand-over; a lost job is queued again by
 * integrations:sweep, since the hand-over stays due until a read succeeds. The payload carries the
 * hand-over's id only.
 */
class ReconcileHumiqHandover implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 3600;

    public int $tries = 1;

    public int $backoff = 60;

    public int $timeout = 60;

    public function __construct(public readonly int $handoverId)
    {
        $this->onQueue('integrations');
    }

    public function uniqueId(): string
    {
        return (string) $this->handoverId;
    }

    public function handle(HumiqReconciliation $reconciliation): void
    {
        $reconciliation->reconcileSafely($this->handoverId);
    }

    /** The hand-over stays due, so integrations:sweep queues the read again; only the class is logged. */
    public function failed(?Throwable $exception): void
    {
        Log::warning('humiq.reconcile_job_failed', ['handover_id' => $this->handoverId, 'exception' => $exception !== null ? $exception::class : null]);
    }
}
