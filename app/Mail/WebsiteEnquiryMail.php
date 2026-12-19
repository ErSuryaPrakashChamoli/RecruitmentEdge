<?php

namespace App\Mail;

use App\Models\WebsiteEnquiry;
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
 * A new "talk to sales" enquiry from the public website, mailed to WEBSITE_ENQUIRY_NOTIFY_EMAIL (never sent without
 * one). Carries the enquiry id only (encrypted on the queue); the details are read when it is sent, so an enquiry
 * erased in the meantime is never mailed.
 */
class WebsiteEnquiryMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    /**
     * @var array<int, int>
     */
    public array $backoff = [30, 120];

    public function __construct(public readonly int $enquiryId)
    {
        $this->onQueue('notifications');
    }

    public function envelope(): Envelope
    {
        $enquiry = WebsiteEnquiry::query()->find($this->enquiryId);

        return new Envelope(subject: '['.Branding::platformName().' website] New enquiry'.($enquiry?->company ? ' from '.$enquiry->company : ''));
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.website-enquiry', with: ['enquiry' => WebsiteEnquiry::query()->find($this->enquiryId)]);
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('queue.mail_failed', ['mail' => static::class, 'error' => $exception !== null ? $exception::class : null]);
    }
}
