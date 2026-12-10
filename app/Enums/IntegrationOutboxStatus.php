<?php

namespace App\Enums;

/**
 * An integration outbox event. Pending → Processing (claimed by one worker) → Delivered, or Retrying
 * (network error, 429, 5xx) → … → Failed after the last attempt; a permanent refusal (any other 4xx)
 * fails at once. An administrator retries a failed event (same event id) or dismisses it, which lets
 * the candidate's later events go.
 */
enum IntegrationOutboxStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Retrying = 'retrying';
    case Delivered = 'delivered';
    case Failed = 'failed';
    case Dismissed = 'dismissed';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    public function color(): string
    {
        return match ($this) {
            self::Delivered => 'success',
            self::Failed => 'danger',
            self::Retrying => 'warning',
            self::Dismissed => 'gray',
            self::Pending, self::Processing => 'info',
        };
    }

    /**
     * Not yet delivered or dismissed: an event in one of these states holds back the candidate's later events.
     *
     * @return list<string>
     */
    public static function blockingValues(): array
    {
        return [self::Pending->value, self::Processing->value, self::Retrying->value, self::Failed->value];
    }
}
