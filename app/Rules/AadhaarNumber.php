<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * A whole Aadhaar number: 12 digits, the first 2 to 9, the last a check digit (Verhoeff) that gives away a wrong or a
 * swapped digit.
 */
class AadhaarNumber implements ValidationRule
{
    public const string MESSAGE = 'Enter the 12 digits of your Aadhaar card.';

    /** What each digit counts as, by its place from the right (Verhoeff). */
    private const array PLACES = ['0123456789', '1576283094', '5803796142', '8916043527', '9453126870', '4286573901', '2793806415', '7046913258'];

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || preg_match('/^[2-9]\d{11}$/', $value) !== 1) {
            $fail(self::MESSAGE);

            return;
        }

        $check = 0;

        foreach (str_split(strrev($value)) as $place => $digit) {
            $check = self::combine($check, (int) self::PLACES[$place % 8][(int) $digit]);
        }

        if ($check !== 0) {
            $fail('This is not a valid Aadhaar number. Please check every digit.');
        }
    }

    /**
     * The multiplication of the dihedral group D5, which Verhoeff's check digit is built on.
     */
    private static function combine(int $left, int $right): int
    {
        return match (true) {
            $left < 5 => ($left + $right) % 5 + ($right < 5 ? 0 : 5),
            default => ($left - $right + 10) % 5 + ($right < 5 ? 5 : 0),
        };
    }
}
