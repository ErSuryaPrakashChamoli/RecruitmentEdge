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
 * Asks a selected candidate for the details the HR team needs before they join (CandidateOnboardingService::request()).
 * Queued and encrypted like CandidatePortalLink: without a password yet, the link is the signed one that sets it.
 */
class CandidatePreboardingLink extends Mailable implements ShouldBeEncrypted, ShouldQueue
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
        public readonly bool $hasPassword,
        public readonly ?string $joiningDate,
    ) {
        $this->onQueue('security');
        $this->organisationName = Branding::tenantName();
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Before you join {$this->organisationName}: please fill in your details");
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.candidate-preboarding-link');
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('queue.mail_failed', ['mail' => static::class, 'error' => $exception !== null ? $exception::class : null]);
    }
}
