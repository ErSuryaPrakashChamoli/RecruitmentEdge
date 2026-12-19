<?php

namespace App\Jobs;

use App\Services\Integrations\Humiq\HumiqCatalogues;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reads the lists HumIQ lets the tenant choose from (HumiqCatalogues), on the integrations queue. A tenant job
 * (TenantQueueGuard). One queued job per connection; a lost job is queued again by integrations:sweep, since the read
 * stays due until it was tried.
 */
class RefreshHumiqCatalogue implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 3600;

    public int $tries = 1;

    public int $backoff = 60;

    public int $timeout = 60;

    public function __construct(public readonly int $connectionId)
    {
        $this->onQueue('integrations');
    }

    public function uniqueId(): string
    {
        return (string) $this->connectionId;
    }

    public function handle(HumiqCatalogues $catalogues): void
    {
        $catalogues->refresh();
    }

    /** The read stays due, so integrations:sweep queues it again; only the class is logged. */
    public function failed(?Throwable $exception): void
    {
        Log::warning('humiq.lists_job_failed', ['connection_id' => $this->connectionId, 'exception' => $exception !== null ? $exception::class : null]);
    }
}
