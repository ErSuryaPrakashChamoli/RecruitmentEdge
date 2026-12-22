<?php

namespace App\Enums;

use Carbon\CarbonInterface;

/**
 * How early a hire left (owner, 2026-12-22): within 10 days of joining is a high alert, within a month a medium one,
 * anything later a normal one. Counted from the joining day to the last working day, both as business dates.
 */
enum HireSeparationAlert: string
{
    case High = 'high';
    case Medium = 'medium';
    case Normal = 'normal';

    /**
     * Days after the joining day that still count as a high alert.
     */
    public const int HIGH_WITHIN_DAYS = 10;

    public static function for(CarbonInterface $joinedOn, CarbonInterface $lastWorkingDay): self
    {
        $joined = $joinedOn->copy()->startOfDay();
        $left = $lastWorkingDay->copy()->startOfDay();

        return match (true) {
            $joined->diffInDays($left) <= self::HIGH_WITHIN_DAYS => self::High,
            $left->lt($joined->copy()->addMonthNoOverflow()) => self::Medium,
            default => self::Normal,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::High => 'High alert',
            self::Medium => 'Medium alert',
            self::Normal => 'Normal',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::High => 'Left within '.self::HIGH_WITHIN_DAYS.' days of joining',
            self::Medium => 'Left within a month of joining',
            self::Normal => 'Left a month or more after joining',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::High => 'danger',
            self::Medium => 'warning',
            self::Normal => 'info',
        };
    }

    public function priority(): ActionPriority
    {
        return match ($this) {
            self::High => ActionPriority::High,
            self::Medium => ActionPriority::Medium,
            self::Normal => ActionPriority::Low,
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $case) => [$case->value => $case->label()])->all();
    }
}
