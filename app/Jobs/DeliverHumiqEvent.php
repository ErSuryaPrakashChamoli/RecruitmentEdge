<?php

namespace App\Jobs;

use App\Services\Integrations\Humiq\HumiqDelivery;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One attempt at sending one HumIQ outbox event (HumiqDelivery), on the integrations queue. A tenant
 * job: it runs only while its tenant may run background work (TenantQueueGuard). Retries are
 * scheduled by HumiqDelivery, not the queue, and the event is claimed atomically, so a duplicate
 * job is a no-op. The payload carries the event's id only.
 */
class DeliverHumiqEvent implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /**
     * One queued job per event; released as the job starts, so a scheduled retry can be queued from inside it.
     */
    public int $uniqueFor = 3600;

    public int $tries = 1;

    /**
     * Only used if $tries is ever raised: HumiqDelivery schedules the real retries.
     */
    public int $backoff = 60;

    public int $timeout = 60;

    public function __construct(public readonly int $outboxEventId)
    {
        $this->onQueue('integrations');
    }

    public function uniqueId(): string
    {
        return (string) $this->outboxEventId;
    }

    public function handle(HumiqDelivery $delivery): void
    {
        $delivery->deliver($this->outboxEventId);
    }

    /**
     * The event stays claimed until its lease ends; integrations:sweep then queues it again.
     */
    public function failed(?Throwable $exception): void
    {
        Log::warning('humiq.delivery_job_failed', ['outbox_id' => $this->outboxEventId, 'exception' => $exception !== null ? $exception::class : null]);
    }
}
