<?php

namespace App\Notifications;

use Filament\Notifications\DatabaseNotification;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The in-app staff alert. NotificationDispatchService, its only sender, writes it at once (notifyNow) and queues nothing.
 *
 * Filament's notification is queueable, so the queue settings stay for alerts that a version before 2026-12-21 left waiting
 * and for anyone who queues it by mistake: Phase 8.7 (D8.7-001/003/004/017), the dedicated `notifications` queue, an
 * encrypted payload (alert text names candidates and requisitions), three tries with backoff, and a failure that is logged
 * without its content.
 */
class StaffDatabaseNotification extends DatabaseNotification implements ShouldBeEncrypted
{
    public int $tries = 3;

    /**
     * @var array<int, int>
     */
    public array $backoff = [10, 60];

    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(array $data)
    {
        parent::__construct($data);
        $this->onQueue('notifications');
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('queue.notification_failed', ['notification' => static::class, 'error' => $exception !== null ? $exception::class : null]);
    }
}
