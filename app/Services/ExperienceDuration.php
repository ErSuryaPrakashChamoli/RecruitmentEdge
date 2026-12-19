<?php

namespace App\Services;

/**
 * Experience is entered as years and months and stored as decimal years (two places, so every
 * month round-trips: 2 years 5 months = 2.42). One place converts both ways and labels it.
 */
final class ExperienceDuration
{
    public static function toYears(int|string|null $years, int|string|null $months): ?float
    {
        if (blank($years) && blank($months)) {
            return null;
        }

        return round((int) $years + ((int) $months / 12), 2);
    }

    /**
     * @return array{years: int, months: int}|null
     */
    public static function fromYears(float|string|null $value): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }

        $totalMonths = (int) round((float) $value * 12);

        return ['years' => intdiv($totalMonths, 12), 'months' => $totalMonths % 12];
    }

    public static function label(float|string|null $value): ?string
    {
        $parts = self::fromYears($value);

        if ($parts === null) {
            return null;
        }

        if ($parts['years'] === 0 && $parts['months'] === 0) {
            return 'Fresher';
        }

        return collect([
            $parts['years'] > 0 ? $parts['years'].' '.str('yr')->plural($parts['years']) : null,
            $parts['months'] > 0 ? $parts['months'].' '.str('mo')->plural($parts['months']) : null,
        ])->filter()->implode(' ');
    }
}
