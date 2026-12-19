<?php

namespace App\Jobs;

use App\Enums\CommunicationChannel;
use App\Filament\Resources\InformationSheets\InformationSheetResource;
use App\Logging\SensitiveDataRedactor;
use App\Models\AuditLog;
use App\Models\CandidateInformationSheet;
use App\Services\Communication\CommunicationProviderManager;
use App\Services\Communication\Data\OutboundMessage;
use App\Services\InformationSheets\InformationSheetLinks;
use App\Services\NotificationDispatchService;
use App\Services\Tenancy\TenantUnavailable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Texts somebody the link to their information sheet. They are often not a candidate yet, so there is no candidate
 * record for CommunicationService to write to: the sheet itself remembers the request, and the recruiter is told when
 * the message could not be sent.
 */
class SendInformationSheetSmsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var array<int, int>
     */
    public array $backoff = [30, 120];

    public function __construct(public readonly int $sheetId)
    {
        $this->onQueue(config('communications.queue', 'communications'));
    }

    public function handle(CommunicationProviderManager $providers, InformationSheetLinks $links): void
    {
        $sheet = CandidateInformationSheet::query()->with('recruiter')->find($this->sheetId);
        $number = InformationSheetLinks::internationalNumber($sheet?->mobile);

        if ($sheet === null || $sheet->submitted_at !== null || $number === null) {
            return;
        }

        $provider = $providers->for(CommunicationChannel::Sms);
        $result = $provider?->send(new OutboundMessage(
            channel: CommunicationChannel::Sms,
            recipient: $number,
            body: $links->message($links->forSheet($sheet), $sheet->full_name),
            reference: $sheet->public_id,
        ));

        if ($result?->accepted) {
            AuditLog::record($sheet, 'information_sheet_texted', null, ['provider' => $provider->key(), 'provider_message_id' => $result->providerMessageId]);

            return;
        }

        $error = new RuntimeException('Text message not accepted: '.SensitiveDataRedactor::text((string) ($result?->error ?? 'no provider')));

        $result?->retryable ? throw $error : $this->fail($error);
    }

    public function failed(?Throwable $exception): void
    {
        // SaaS-7 (S7-02): refused only because the tenant is paused — not a failure to report, as PausedTenantWork runs it
        // again when the tenant is usable (D-S3-15).
        if ($exception instanceof TenantUnavailable) {
            return;
        }

        Log::warning('information_sheet.sms_failed', ['sheet_id' => $this->sheetId, 'error' => $exception !== null ? $exception::class : null]);

        $sheet = CandidateInformationSheet::query()->with('recruiter.user')->find($this->sheetId);

        if ($sheet === null) {
            return;
        }

        app(NotificationDispatchService::class)->alert(
            $sheet->recruiter?->user,
            'Candidates',
            'Text message not sent',
            "The form link could not be texted to {$sheet->full_name}. Send it by email or share it on WhatsApp.",
            'warning',
            InformationSheetResource::getUrl('view', ['record' => $sheet]),
            "information-sheet-sms-{$sheet->id}-{$sheet->sent_at?->timestamp}",
        );
    }
}
