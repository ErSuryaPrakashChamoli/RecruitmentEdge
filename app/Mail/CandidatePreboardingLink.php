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
 * Asks a selected candidate for the details the HR team needs before they join (CandidateOnboardingService::request()),
 * reminds them of it, or tells them what to correct.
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

    /** Asked after they joined, because HumIQ sent something back: the text no longer speaks of joining to come. */
    public bool $hasJoined = false;

    /**
     * @param  list<string>  $corrections  what the recruiter asked to put right, in their words
     */
    public function __construct(
        public readonly string $candidateName,
        public readonly string $url,
        public readonly bool $hasPassword,
        public readonly ?string $joiningDate,
        public readonly array $corrections = [],
        public readonly bool $isReminder = false,
    ) {
        $this->onQueue('security');
        $this->organisationName = Branding::tenantName();
    }

    public function envelope(): Envelope
    {
        $subject = match (true) {
            $this->hasJoined => "{$this->organisationName}: please ".($this->corrections !== [] ? 'correct' : 'check').' your joining details',
            $this->corrections !== [] => "Before you join {$this->organisationName}: please correct your details",
            default => "Before you join {$this->organisationName}: please fill in your details",
        };

        return new Envelope(subject: ($this->isReminder ? 'Reminder: ' : '').$subject);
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
