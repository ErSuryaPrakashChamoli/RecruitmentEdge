<?php

namespace App\Services;

use App\Services\Tenancy\TenantContext;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use NumberFormatter;

/**
 * How RecruitmentEdge writes an amount of money: in the client's own currency (tenants.currency). Rupees get Indian comma
 * places ("₹12,34,567.00"), every other currency thousands ("AED 1,234,567.00"). Nothing is ever converted: an amount is
 * a number in the currency the client had when it was entered. Typed amounts get the same commas from
 * App\Filament\Support\AmountInput. What the platform charges its clients is Billing\Money, with a currency of its own.
 */
final class ClientCurrency
{
    private const string RUPEES = 'INR';

    /**
     * Typed digits to their commas, for the browser (Alpine and information-form.js): where a comma goes, by currency.
     */
    private const string INDIAN_PLACES = '(?=(\d{2})*\d{3}$)';

    private const string THOUSANDS = '(?=(\d{3})+$)';

    /**
     * The client's currency (ISO 4217); rupees without a client.
     */
    public static function code(): string
    {
        $code = strtoupper((string) TenantContext::current()->tenant()?->currency);

        return preg_match('/^[A-Z]{3}$/', $code) === 1 ? $code : self::RUPEES;
    }

    /**
     * The number format that goes with the currency. English for all of them: the pages are in English.
     */
    public static function locale(): string
    {
        return self::code() === self::RUPEES ? 'en_IN' : 'en';
    }

    /**
     * "₹", "$", or the code where there is no sign of its own ("AED").
     */
    public static function symbol(): string
    {
        return (string) new NumberFormatter(self::locale().'@currency='.self::code(), NumberFormatter::CURRENCY)->getSymbol(NumberFormatter::CURRENCY_SYMBOL);
    }

    /**
     * @param  int|null  $decimals  null: as many as the currency has
     */
    public static function format(float|int|string $amount, ?int $decimals = null): string
    {
        $amount = $decimals === null ? (float) $amount : round((float) $amount, $decimals);

        return (string) Number::currency($amount, self::code(), self::locale(), $decimals);
    }

    /**
     * The amount in words, as letters and cheques give it: "Rupees Six Lakh Only", "USD Sixty Thousand and 50/100 Only".
     */
    public static function inWords(float $amount): string
    {
        [$whole, $fraction] = explode('.', number_format($amount, 2, '.', ''));
        $words = fn (string $number): string => Str::title(str_replace('-', ' ', (string) new NumberFormatter(self::locale(), NumberFormatter::SPELLOUT)->format((int) $number)));
        $isRupees = self::code() === self::RUPEES;
        $rest = match (true) {
            (int) $fraction === 0 => '',
            $isRupees => " and {$words($fraction)} Paise",
            default => " and {$fraction}/100",
        };

        return ($isRupees ? 'Rupees' : self::code())." {$words($whole)}{$rest} Only";
    }

    /**
     * The amount as it stands in a field: "12,34,567" or "1,02,880.58", without the sign of the currency.
     */
    public static function typed(float $amount): string
    {
        [$whole, $fraction] = explode('.', number_format($amount, 2, '.', ''));
        $fraction = rtrim($fraction, '0');

        return self::group($whole).($fraction !== '' ? ".{$fraction}" : '');
    }

    /**
     * Commas in their places in a whole number: "1234567" → "12,34,567" in rupees, "1,234,567" in any other currency.
     */
    public static function group(string $whole, ?string $currency = null): string
    {
        return (string) preg_replace('/\B'.self::commaPlaces($currency).'/', ',', $whole);
    }

    /**
     * The same places as a pattern for the browser.
     */
    public static function commaPlaces(?string $currency = null): string
    {
        return ($currency ?? self::code()) === self::RUPEES ? self::INDIAN_PLACES : self::THOUSANDS;
    }

    /**
     * The least and the most somebody can earn in a month: catches a yearly figure or a missing zero in rupees. What is
     * usual differs too much between other currencies to check (300 dinars, 15,000,000 dong).
     *
     * @return array{int, int}
     */
    public static function monthlyPayRange(): array
    {
        return self::code() === self::RUPEES ? [1000, 9_999_999] : [1, 9_999_999_999];
    }
}
