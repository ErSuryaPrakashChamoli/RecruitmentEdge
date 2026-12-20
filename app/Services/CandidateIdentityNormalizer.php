<?php

namespace App\Services;

/**
 * Deterministic normalisation of candidate identifiers for duplicate detection. The same
 * rules run in the model's saving hook, the backfill migration and the detector; a mobile number is
 * read in the current client's country (PhoneNumber). Future AI duplicate intelligence (Phase 7) sits on top of these, never instead of them.
 */
class CandidateIdentityNormalizer
{
    /**
     * One form for every way of writing a number — "+91 98765-43210", "098765 43210" and "9876543210" match, and so do
     * "+971 50 123 4567" and "050 123 4567" for a client in the Emirates (PhoneNumber::key()).
     */
    public static function mobile(?string $mobile): ?string
    {
        return PhoneNumber::key($mobile);
    }

    /**
     * Lower-cased and trimmed, with plus-addressing tags removed ("a+jobs@x.com" → "a@x.com") and
     * Gmail's ignored dots dropped, since those all deliver to the same inbox.
     */
    public static function email(?string $email): ?string
    {
        $email = strtolower(trim((string) $email));

        if ($email === '' || ! str_contains($email, '@')) {
            return $email === '' ? null : $email;
        }

        [$local, $domain] = explode('@', $email, 2);
        $local = explode('+', $local, 2)[0];

        if (in_array($domain, ['gmail.com', 'googlemail.com'], true)) {
            $local = str_replace('.', '', $local);
            $domain = 'gmail.com';
        }

        return "{$local}@{$domain}";
    }

    /**
     * Letters only, lower-cased, with name parts sorted — "Sharma, Rahul" and "rahul  sharma" match.
     */
    public static function name(?string $name): ?string
    {
        $parts = preg_split('/\s+/', trim(preg_replace('/[^\pL\s]+/u', ' ', mb_strtolower((string) $name)) ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($parts === []) {
            return null;
        }

        sort($parts);

        return implode(' ', $parts);
    }

    /**
     * Masks all but the last 3 digits ("XXXXXXX210") for showing a possible duplicate to a user who
     * may not be allowed to see that candidate.
     */
    public static function maskMobile(?string $mobile): string
    {
        $digits = ltrim(self::mobile($mobile) ?? '', '+');

        return $digits === '' ? '—' : str_repeat('X', max(0, strlen($digits) - 3)).substr($digits, -3);
    }

    public static function maskEmail(?string $email): string
    {
        if (blank($email) || ! str_contains((string) $email, '@')) {
            return '—';
        }

        [$local, $domain] = explode('@', (string) $email, 2);

        return mb_substr($local, 0, 1).str_repeat('•', max(1, mb_strlen($local) - 1)).'@'.$domain;
    }
}
