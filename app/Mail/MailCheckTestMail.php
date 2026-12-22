<?php

namespace App\Mail;

use App\Services\Communication\MailCheckService;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The test email of the email (SMTP) check. Sent at once, never queued, so the page can show the mail server's answer.
 *
 * @see MailCheckService::sendTestEmail()
 */
class MailCheckTestMail extends Mailable
{
    public function __construct(
        public readonly string $sentBy,
        public readonly string $server,
        public readonly string $sentAt,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Test email from '.config('app.name'));
    }

    public function content(): Content
    {
        // A name is typed by people: Markdown in it must not become a link in the email.
        return new Content(markdown: 'mail.mail-check-test', with: ['sender' => strtr(str($this->sentBy)->squish()->toString(), ['\\' => '\\\\', '[' => '\\['])]);
    }
}
