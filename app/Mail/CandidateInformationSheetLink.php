<?php

namespace App\Mail;

use App\Services\Branding;
use App\Services\InformationSheets\InformationSheetLinks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Asks a candidate to fill in their information sheet before the interview (InformationSheetLinks::send()). Queued and
 * encrypted: the link opens their own form.
 */
class CandidateInformationSheetLink extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    /**
     * @var array<int, int>
     */
    public array $backoff = [10, 60];

    public readonly string $organisationName;

    public readonly int $validDays;

    public function __construct(
        public readonly string $candidateName,
        public readonly string $url,
        public readonly string $recruiterName,
    ) {
        $this->onQueue('notifications');
        $this->organisationName = Branding::tenantName();
        $this->validDays = InformationSheetLinks::VALID_DAYS;
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: "{$this->organisationName}: please fill in your information form");
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.candidate-information-sheet-link');
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('queue.mail_failed', ['mail' => static::class, 'error' => $exception !== null ? $exception::class : null]);
    }
}
