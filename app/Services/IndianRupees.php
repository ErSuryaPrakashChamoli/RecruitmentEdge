<?php

namespace App\Services;

use Illuminate\Support\Number;

/**
 * How RecruitmentEdge writes an amount of money: rupees with Indian comma placement, "₹12,34,567.00".
 * Typed amounts get the same commas from App\Filament\Support\RupeeInput.
 */
final class IndianRupees
{
    public const string LOCALE = 'en_IN';

    public static function format(float|int|string $amount, int $decimals = 2): string
    {
        return (string) Number::currency(round((float) $amount, $decimals), 'INR', self::LOCALE, $decimals);
    }

    /**
     * The amount as it stands in a field: "12,34,567" or "1,02,880.58", without the sign of the currency.
     */
    public static function typed(float $amount): string
    {
        [$whole, $paise] = explode('.', number_format($amount, 2, '.', ''));
        $paise = rtrim($paise, '0');

        return self::group($whole).($paise !== '' ? ".{$paise}" : '');
    }

    /**
     * Commas in their Indian places in a whole number: "1234567" → "12,34,567".
     */
    public static function group(string $whole): string
    {
        return (string) preg_replace('/\B(?=(\d{2})*\d{3}$)/', ',', $whole);
    }
}
