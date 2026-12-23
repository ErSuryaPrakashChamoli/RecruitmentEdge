<?php

namespace App\Enums;

/**
 * Where a separation of a hire stands. One raised in RMS waits for HumIQ's HR to approve it (when HumIQ has the
 * employee), who then closes the employment and settles the full and final; one raised in HumIQ arrives already under
 * way. Without a HumIQ employee it is only recorded in RMS.
 */
enum HireSeparationStatus: string
{
    case Recorded = 'recorded';
    case AwaitingHumiq = 'awaiting_humiq';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Rejected = 'rejected';
    case Withdrawn = 'withdrawn';

    public function label(): string
    {
        return match ($this) {
            self::Recorded => 'Recorded in RMS',
            self::AwaitingHumiq => 'Waiting for HumIQ approval',
            self::InProgress => 'Exit under way in HumIQ',
            self::Completed => 'Employment closed',
            self::Rejected => 'Not approved by HumIQ',
            self::Withdrawn => 'Withdrawn',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Recorded, self::Completed => 'success',
            self::AwaitingHumiq => 'warning',
            self::InProgress => 'info',
            self::Rejected => 'danger',
            self::Withdrawn => 'gray',
        };
    }

    /**
     * Still counts as the person's separation: a joining has at most one of these.
     */
    public function isLive(): bool
    {
        return ! in_array($this, [self::Rejected, self::Withdrawn], true);
    }

    /**
     * Whether RMS may still withdraw it: HumIQ has not acted on it yet.
     */
    public function isWithdrawable(): bool
    {
        return in_array($this, [self::Recorded, self::AwaitingHumiq], true);
    }

    /**
     * @return list<string>
     */
    public static function liveValues(): array
    {
        return array_values(array_map(fn (self $case): string => $case->value, array_filter(self::cases(), fn (self $case): bool => $case->isLive())));
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $case) => [$case->value => $case->label()])->all();
    }
}
