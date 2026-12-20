<?php

namespace App\Mail;

use App\Services\Branding;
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
 * The link a candidate reads and answers their offer with (OfferResponseService::sendLink()). Queued and encrypted: the
 * link is the credential. Names no salary.
 */
class CandidateOfferLink extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    /**
     * @var array<int, int>
     */
    public array $backoff = [10, 60];

    public readonly string $organisationName;

    public function __construct(
        public readonly string $candidateName,
        public readonly string $url,
        public readonly string $position,
        public readonly ?string $lastDate,
    ) {
        $this->onQueue('notifications');
        $this->organisationName = Branding::tenantName();
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Your offer from {$this->organisationName}: please read and answer");
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.candidate-offer-link');
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('queue.mail_failed', ['mail' => static::class, 'error' => $exception !== null ? $exception::class : null]);
    }
}
