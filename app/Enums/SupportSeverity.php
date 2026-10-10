<?php

namespace App\Enums;

/**
 * Programme PB-015: how bad a reported problem is for the customer.
 */
enum SupportSeverity: string
{
    case Critical = 'critical';
    case High = 'high';
    case Medium = 'medium';
    case Low = 'low';

    public function label(): string
    {
        return match ($this) {
            self::Critical => 'S1 · Critical — the customer cannot work',
            self::High => 'S2 · High — a main workflow is broken',
            self::Medium => 'S3 · Medium — a workaround exists',
            self::Low => 'S4 · Low — a question or a cosmetic issue',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Critical => 'danger',
            self::High => 'warning',
            self::Medium => 'info',
            self::Low => 'gray',
        };
    }
}
