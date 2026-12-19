<?php

namespace App\Mail;

use App\Services\Branding;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * An invitation to the website team: a link to choose a password for the Website studio (/studio). Sent directly,
 * never queued, so the link's token never sits in the jobs table (like the tenant invitation).
 */
class WebsiteTeamInvitationMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly string $memberName,
        public readonly string $roleLabel,
        #[\SensitiveParameter] public readonly string $url,
        public readonly int $hours,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'You\'re invited to edit the '.Branding::platformName().' website');
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.website-team-invitation');
    }
}
