<?php

namespace App\Services;

use App\Services\Tenancy\TenantContext;

/**
 * Mobile numbers of any country. People write their own country's numbers without a country code, so a number is read
 * in the client's country (tenants.country); a number from abroad carries its code ("+971 50 123 4567", "00971…").
 *
 * - international(): the full number for WhatsApp and text messages ("+971501234567") — or null when it cannot be
 *   completed for certain: a message to a guessed number reaches a stranger.
 * - key(): what duplicate detection, search and opt-outs compare, the same for every way of writing a number and in
 *   every client. Indian numbers keep the ten digits they have always had; all others are the full number.
 * - stored(): the form a number typed by a candidate is saved in.
 */
final class PhoneNumber
{
    /**
     * ISO country => [calling code, how its mobile numbers start, fewest and most digits], without the 0 dialled in
     * front at home. A country that is not listed needs the calling code on every number; countries whose home numbers
     * do not follow this shape (a 0 that belongs to the number, or 8 or 06 dialled in front) are left out on purpose.
     *
     * @var array<string, array{string, string, int, int}>
     */
    private const array COUNTRIES = [
        'IN' => ['91', '[6-9]', 10, 10],
        // Gulf and Middle East
        'AE' => ['971', '5', 9, 9], 'SA' => ['966', '5', 9, 9], 'QA' => ['974', '[3-7]', 8, 8], 'KW' => ['965', '[4-9]', 8, 8],
        'BH' => ['973', '[36]', 8, 8], 'OM' => ['968', '[79]', 8, 8], 'JO' => ['962', '7', 9, 9], 'LB' => ['961', '[378]', 7, 8],
        'IQ' => ['964', '7', 10, 10], 'IL' => ['972', '5', 9, 9], 'TR' => ['90', '5', 10, 10],
        // South and South-East Asia
        'LK' => ['94', '7', 9, 9], 'BD' => ['880', '1', 10, 10], 'NP' => ['977', '9', 10, 10], 'PK' => ['92', '3', 10, 10],
        'BT' => ['975', '[17]', 8, 8], 'MV' => ['960', '[79]', 7, 7], 'SG' => ['65', '[89]', 8, 8], 'MY' => ['60', '1', 9, 10],
        'ID' => ['62', '8', 9, 12], 'PH' => ['63', '9', 10, 10], 'TH' => ['66', '[689]', 9, 9], 'VN' => ['84', '[35789]', 9, 9],
        'KH' => ['855', '[1-9]', 8, 9], 'BN' => ['673', '[278]', 7, 7],
        // East Asia and Pacific
        'CN' => ['86', '1', 11, 11], 'HK' => ['852', '[4-9]', 8, 8], 'MO' => ['853', '6', 8, 8], 'TW' => ['886', '9', 9, 9],
        'JP' => ['81', '[789]', 10, 10], 'KR' => ['82', '1', 9, 10], 'AU' => ['61', '[45]', 9, 9], 'NZ' => ['64', '2', 8, 10],
        // Americas
        'US' => ['1', '[2-9]', 10, 10], 'CA' => ['1', '[2-9]', 10, 10], 'MX' => ['52', '[1-9]', 10, 10], 'BR' => ['55', '[1-9]', 11, 11],
        'CL' => ['56', '9', 9, 9], 'CO' => ['57', '3', 10, 10], 'PE' => ['51', '9', 9, 9],
        // Europe
        'GB' => ['44', '7', 10, 10], 'IE' => ['353', '8', 9, 9], 'DE' => ['49', '1', 10, 11], 'FR' => ['33', '[67]', 9, 9],
        'ES' => ['34', '[67]', 9, 9], 'IT' => ['39', '3', 9, 10], 'PT' => ['351', '9', 9, 9], 'NL' => ['31', '6', 9, 9],
        'BE' => ['32', '4', 9, 9], 'LU' => ['352', '6', 9, 9], 'CH' => ['41', '7', 9, 9], 'AT' => ['43', '6', 10, 13],
        'SE' => ['46', '7', 9, 9], 'NO' => ['47', '[49]', 8, 8], 'DK' => ['45', '[2-9]', 8, 8], 'FI' => ['358', '[45]', 9, 10],
        'PL' => ['48', '[4-8]', 9, 9], 'CZ' => ['420', '[67]', 9, 9], 'SK' => ['421', '9', 9, 9], 'RO' => ['40', '7', 9, 9],
        'BG' => ['359', '[89]', 8, 9], 'GR' => ['30', '6', 10, 10], 'CY' => ['357', '9', 8, 8], 'MT' => ['356', '[79]', 8, 8],
        'HR' => ['385', '9', 8, 9], 'UA' => ['380', '[3-9]', 9, 9],
        // Africa
        'ZA' => ['27', '[6-8]', 9, 9], 'KE' => ['254', '[17]', 9, 9], 'UG' => ['256', '[2-7]', 9, 9], 'TZ' => ['255', '[67]', 9, 9],
        'RW' => ['250', '7', 9, 9], 'ET' => ['251', '[79]', 9, 9], 'NG' => ['234', '[789]', 10, 10], 'GH' => ['233', '[25]', 9, 9],
        'EG' => ['20', '1', 10, 10], 'MA' => ['212', '[67]', 9, 9], 'ZM' => ['260', '[79]', 9, 9], 'ZW' => ['263', '7', 9, 9],
        'MU' => ['230', '[5-9]', 8, 8], 'BW' => ['267', '7', 8, 8], 'MZ' => ['258', '8', 9, 9],
    ];

    private const string INDIA = 'IN';

    /** The longest and shortest a full number can be, country code included (E.164). */
    private const int MIN_DIGITS = 8;

    private const int MAX_DIGITS = 15;

    /**
     * The full number with "+" and its country code; null when there is none, or when it is incomplete.
     *
     * @param  ?string  $country  ISO code of the country a number without a code belongs to; null: the client's
     */
    public static function international(?string $number, ?string $country = null): ?string
    {
        // "+44 (0)7911 123456": the bracketed 0 is dialled only at home.
        $number = str_replace('(0)', '', (string) $number);
        $digits = ltrim((string) preg_replace('/\D+/', '', $number), '0');

        $home = self::COUNTRIES[self::country($country)] ?? null;
        $afterCode = $home !== null && str_starts_with($digits, $home[0]) ? ltrim(substr($digits, strlen($home[0])), '0') : '';

        if ($home !== null && self::isNational($afterCode, $home) && ! self::isNational($digits, $home)) {
            return "+{$home[0]}{$afterCode}";
        }

        if (self::startsWithCode($number)) {
            return strlen($digits) >= self::MIN_DIGITS && strlen($digits) <= self::MAX_DIGITS ? "+{$digits}" : null;
        }

        if ($home === null) {
            return self::withForgottenPlus($digits);
        }

        [$code, , $min, $max] = $home;

        return match (true) {
            // Also one that does not start as mobile numbers do, a landline perhaps: the length is right.
            strlen($digits) >= $min && strlen($digits) <= $max => "+{$code}{$digits}",
            strlen($digits) > $max => self::withForgottenPlus($digits),
            default => null,
        };
    }

    /**
     * What two numbers are compared by; null when there are no digits. What cannot be completed is compared by its last
     * ten digits.
     */
    public static function key(?string $number, ?string $country = null): ?string
    {
        $digits = (string) preg_replace('/\D+/', '', (string) $number);

        if ($digits === '') {
            return null;
        }

        $full = self::international($number, $country);

        return $full === null ? substr($digits, -10) : (self::indian($full) ?? $full);
    }

    /**
     * How a number somebody typed is saved: ten digits for an Indian number of an Indian client, otherwise the full
     * number. What cannot be completed is returned as typed, without the punctuation, for isMobile() to refuse.
     */
    public static function stored(?string $number, ?string $country = null): ?string
    {
        $full = self::typed($number, $country);

        if ($full === null) {
            $typed = (string) preg_replace('/[^\d+]/', '', (string) $number);

            return $typed === '' ? null : $typed;
        }

        return (self::country($country) === self::INDIA ? self::indian($full) : null) ?? $full;
    }

    /**
     * Whether it is a mobile number: one of the client's own country, or one from abroad with its country code.
     */
    public static function isMobile(?string $number, ?string $country = null): bool
    {
        $full = self::typed($number, $country);
        $home = self::COUNTRIES[self::country($country)] ?? null;

        return $full !== null
            && ($home === null || ! str_starts_with($full, "+{$home[0]}") || self::isNational(substr($full, strlen($home[0]) + 1), $home));
    }

    /**
     * Whether it is a whole number, a landline too. How long landlines are is known here for India only (ten digits with
     * the area code); elsewhere it has to be long enough for a telephone number.
     */
    public static function isContact(?string $number, ?string $country = null): bool
    {
        $length = strlen((string) preg_replace('/\D+/', '', (string) $number));

        return self::typed($number, $country) !== null
            || (self::country($country) !== self::INDIA && $length >= self::MIN_DIGITS && $length <= self::MAX_DIGITS);
    }

    /**
     * Digits enough for a whole number of the client's country, so a search may look for exactly that number.
     */
    public static function isWhole(string $digits, ?string $country = null): bool
    {
        return strlen($digits) >= (self::COUNTRIES[self::country($country)][3] ?? 10);
    }

    /**
     * For a form that checks numbers in the browser as isMobile() does here: the calling code and the pattern of the
     * client's own mobile numbers, or null when every number needs its country code. "digits" is how many the box takes,
     * for an Indian client only.
     *
     * @return array{code: string, pattern: string, digits: ?int}|null
     */
    public static function formRule(?string $country = null): ?array
    {
        $home = self::COUNTRIES[self::country($country)] ?? null;

        return $home === null ? null : [
            'code' => $home[0],
            'pattern' => self::pattern($home),
            'digits' => self::country($country) === self::INDIA ? $home[3] : null,
        ];
    }

    /**
     * What to tell somebody whose number is refused.
     */
    public static function message(?string $country = null): string
    {
        return match (true) {
            self::country($country) === self::INDIA => 'Enter a 10-digit mobile number.',
            isset(self::COUNTRIES[self::country($country)]) => 'Enter a valid mobile number. A number from another country starts with + and its country code.',
            default => 'Enter the mobile number with + and its country code.',
        };
    }

    /**
     * The same for a number that may also be a landline.
     */
    public static function contactMessage(?string $country = null): string
    {
        return self::country($country) === self::INDIA ? 'Enter a 10-digit phone number, a landline with its area code.' : 'Enter the complete phone number.';
    }

    public static function placeholder(?string $country = null): string
    {
        return self::country($country) === self::INDIA ? '10-digit mobile number' : 'Mobile number';
    }

    private static function country(?string $country): string
    {
        return strtoupper($country ?? TenantContext::current()->tenant()?->country ?? self::INDIA);
    }

    /**
     * The full number of what somebody types in now. An Indian client's numbers have ten digits (owner, 2026-12-21), so a
     * longer one is a slip of the finger, not a number from abroad, unless it starts with + or 00. international() stays
     * kinder, for the numbers that were saved before.
     */
    private static function typed(?string $number, ?string $country): ?string
    {
        $full = self::international($number, $country);
        $isSlip = $full !== null && self::country($country) === self::INDIA && ! str_starts_with($full, '+91') && ! self::startsWithCode((string) $number);

        return $isSlip ? null : $full;
    }

    private static function startsWithCode(string $number): bool
    {
        return preg_match('/^[\s(]*(\+|00)/', $number) === 1;
    }

    /**
     * "971501234567": a whole number of another country, only its + is missing.
     */
    private static function withForgottenPlus(string $digits): ?string
    {
        foreach (self::COUNTRIES as $country) {
            if (str_starts_with($digits, $country[0]) && self::isNational(substr($digits, strlen($country[0])), $country)) {
                return "+{$digits}";
            }
        }

        return null;
    }

    /**
     * The ten digits of an Indian mobile number; null for any other number.
     */
    private static function indian(string $full): ?string
    {
        $national = str_starts_with($full, '+91') ? substr($full, 3) : '';

        return strlen($national) === 10 ? $national : null;
    }

    /**
     * @param  array{string, string, int, int}  $country
     */
    private static function isNational(string $digits, array $country): bool
    {
        return preg_match('/^'.self::pattern($country).'$/', $digits) === 1;
    }

    /**
     * @param  array{string, string, int, int}  $country
     */
    private static function pattern(array $country): string
    {
        return $country[1].'\d{'.($country[2] - 1).','.($country[3] - 1).'}';
    }
}
