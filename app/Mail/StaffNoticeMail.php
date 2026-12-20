<?php

namespace App\Mail;

use App\Services\NotificationDispatchService;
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
 * The email beside an urgent staff notice: the same words and the same link as in the bell, so that a decision does not
 * wait until the person opens the application. Sent only by NotificationDispatchService.
 *
 * @see NotificationDispatchService::alert()
 */
class StaffNoticeMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    /**
     * @var array<int, int>
     */
    public array $backoff = [30, 120];

    public function __construct(
        public readonly string $title,
        public readonly string $body,
        public readonly ?string $url,
        public readonly string $tenantName,
    ) {
        $this->onQueue('notifications');
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: "{$this->title} · {$this->tenantName}");
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.staff-notice', with: ['text' => self::plain($this->body)]);
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('queue.mail_failed', ['mail' => static::class, 'error' => $exception !== null ? $exception::class : null]);
    }

    /**
     * Names and reasons are typed by others, candidates included: Markdown in them must not become a link in the email.
     */
    private static function plain(string $text): string
    {
        return strtr(str($text)->squish()->toString(), ['\\' => '\\\\', '[' => '\\[']);
    }
}
