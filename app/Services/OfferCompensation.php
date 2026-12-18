<?php

namespace App\Services;

use App\Models\Offer;
use DomainException;
use Illuminate\Support\Number;

/**
 * What the pay figures of an offer mean — the same in RMS and in HumIQ (owner, 2026-12-18):
 *
 * - `offered_ctc` is the CTC of one year: everything the person costs the company in a year, the employer's PF and other
 *   contributions included, before any deduction. It is the one figure HumIQ receives (`offer.ctc`, its "Annual CTC"),
 *   and HumIQ's salary structure works out the breakup from it.
 * - `variable_salary` is the part of that CTC paid on performance, per year. Never on top of the CTC.
 * - `fixed_salary` is the rest of the CTC. Always worked out here, never typed, so the parts add up to the CTC.
 * - `joining_bonus` is paid once and is outside the CTC.
 *
 * OfferService applies this to every offer and every revision; the forms only show it while typing.
 */
final class OfferCompensation
{
    /** The largest amount the offer columns (decimal 12,2) hold. */
    public const float MAXIMUM = 9_999_999_999.99;

    public const string VARIABLE_ABOVE_CTC = 'Variable pay is part of the CTC, so it cannot be more than the CTC.';

    /**
     * The terms with the fixed pay worked out from the CTC and the variable pay. A revision that leaves both as they
     * were released does not touch the fixed pay.
     *
     * @param  array<string, mixed>  $terms  any of Offer::TERMS
     * @return array<string, mixed>
     *
     * @throws DomainException when the figures contradict each other
     */
    public static function settle(array $terms, ?Offer $offer = null): array
    {
        unset($terms['fixed_salary']);

        if (self::amount($terms['joining_bonus'] ?? null) < 0) {
            throw new DomainException('The joining bonus cannot be negative.');
        }

        if (! array_key_exists('offered_ctc', $terms) && ! array_key_exists('variable_salary', $terms)) {
            return $terms;
        }

        $ctc = self::amount(array_key_exists('offered_ctc', $terms) ? $terms['offered_ctc'] : $offer?->getRawOriginal('offered_ctc'));
        $variable = self::amount(array_key_exists('variable_salary', $terms) ? $terms['variable_salary'] : $offer?->getRawOriginal('variable_salary'));

        if ($offer !== null && ! $offer->termsAreEditable() && $ctc === self::amount($offer->getRawOriginal('offered_ctc')) && ($variable ?? 0.0) === (self::amount($offer->getRawOriginal('variable_salary')) ?? 0.0)) {
            return $terms;
        }

        if ($ctc !== null && ($ctc <= 0 || $ctc > self::MAXIMUM)) {
            throw new DomainException('Enter the CTC for one year, above zero.');
        }

        if ($variable !== null && $variable < 0) {
            throw new DomainException('The variable pay cannot be negative.');
        }

        if ($variable !== null && $variable > 0 && $ctc === null) {
            throw new DomainException('Enter the CTC first: the variable pay is a part of it.');
        }

        if (($variable ?? 0) > ($ctc ?? 0)) {
            throw new DomainException(self::VARIABLE_ABOVE_CTC);
        }

        return [...$terms, 'fixed_salary' => self::fixedPay($ctc, $variable)];
    }

    /**
     * What keeps an offer's pay from being released or handed over, or null.
     */
    public static function blocker(Offer $offer): ?string
    {
        $ctc = self::amount($offer->offered_ctc);

        return match (true) {
            $ctc === null || $ctc <= 0 => 'The offer has no CTC. Enter the CTC for one year.',
            $offer->fixed_salary !== null && self::amount($offer->fixed_salary) !== self::fixedPay($ctc, self::amount($offer->variable_salary)) => 'The fixed and variable pay on this offer do not add up to its CTC.',
            default => null,
        };
    }

    public static function fixedPay(?float $ctc, ?float $variable): ?float
    {
        return $ctc === null ? null : round($ctc - ($variable ?? 0), 2);
    }

    public static function perMonth(float $yearly): float
    {
        return round($yearly / 12, 2);
    }

    public static function perYear(float $monthly): float
    {
        return round($monthly * 12, 2);
    }

    /**
     * "₹12,00,000 a year (₹1,00,000 a month)".
     */
    public static function describe(float $yearly): string
    {
        return self::money($yearly).' a year ('.self::money($yearly / 12).' a month)';
    }

    public static function money(float $amount): string
    {
        return (string) Number::currency($amount, 'INR', 'en_IN', 0);
    }

    private static function amount(mixed $value): ?float
    {
        return is_numeric($value) ? round((float) $value, 2) : null;
    }
}
