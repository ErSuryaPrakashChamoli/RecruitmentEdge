<?php

namespace App\Jobs;

use App\Logging\SensitiveDataRedactor;
use App\Models\OfferAcceptance;
use App\Services\OfferLetterIssuanceService;
use App\Services\Tenancy\TenantUnavailable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Makes the candidate's signed copy of a Word offer letter on the `documents` queue (owner, 2026-12-23): the conversion
 * (LibreOffice, up to 120 s) never runs inside the candidate's request. Ids only; re-reads the acceptance and does nothing
 * once its signed copy is made.
 */
class MakeSignedOfferLetterJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /**
     * A lost job must not hold its uniqueness lock forever.
     */
    public int $uniqueFor = 3600;

    public function __construct(public readonly int $acceptanceId)
    {
        $this->onQueue('documents');
    }

    public function uniqueId(): string
    {
        return (string) $this->acceptanceId;
    }

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(OfferLetterIssuanceService $letters): void
    {
        $acceptance = OfferAcceptance::query()->find($this->acceptanceId);

        if ($acceptance !== null && $acceptance->signed_letter_status !== OfferAcceptance::READY) {
            $letters->makeSignedLetter($acceptance);
        }
    }

    public function failed(?Throwable $exception): void
    {
        // SaaS-7 (S7-02): refused only because the tenant is paused; PausedTenantWork runs it again when it is usable.
        if ($exception instanceof TenantUnavailable) {
            return;
        }

        app(OfferLetterIssuanceService::class)->failSignedLetter(
            $this->acceptanceId,
            (string) SensitiveDataRedactor::text(mb_substr((string) $exception?->getMessage(), 0, 250)),
        );
    }
}
