<?php

namespace App\Services;

use Illuminate\Support\Str;

/**
 * How a name is written, however it was typed (owner, 2026-12-20): "ASHA kumari verma" is Asha Kumari Verma.
 * Applied where something is entered (NameInput, the public forms' requests, the API), so every list, letter and message
 * shows it the same way. resources/js/name-case.js does the same while the form is being filled in.
 *
 * - person(): people and places. Every word starts with a capital and the rest is small.
 * - words(): companies, schools, job titles and addresses. Only a word without any capital gets one, because TCS, IIT
 *   and "HR Executive" are spelled with theirs.
 */
final class NameCase
{
    /** Stay small inside a name: "Bank of India". */
    private const array SMALL_WORDS = ['a', 'an', 'and', 'at', 'by', 'for', 'in', 'of', 'on', 'or', 'the', 'to'];

    public static function person(?string $name): ?string
    {
        return self::squished($name, fn (string $name): string => (string) preg_replace_callback(
            '/(^|[^\p{L}\p{M}\p{N}])(\p{L})/u',
            fn (array $match): string => $match[1].mb_strtoupper($match[2]),
            mb_strtolower($name),
        ));
    }

    public static function words(?string $name): ?string
    {
        return self::squished($name, fn (string $name): string => implode(' ', array_map(
            fn (string $word, int $place): string => self::word($word, isFirst: $place === 0),
            $words = explode(' ', $name),
            array_keys($words),
        )));
    }

    private static function word(string $word, bool $isFirst): string
    {
        // "e.g. booking.com" and a word that already has a capital are left as they were typed.
        if (preg_match('/\p{Lu}|\p{L}[.@]\p{L}{2}/u', $word) === 1 || (! $isFirst && in_array($word, self::SMALL_WORDS, true))) {
            return $word;
        }

        return (string) preg_replace_callback('/(^[^\p{L}\p{N}]*|\/)(\p{L})/u', fn (array $match): string => $match[1].mb_strtoupper($match[2]), $word);
    }

    /**
     * @param  callable(string): string  $write
     */
    private static function squished(?string $name, callable $write): ?string
    {
        $name = Str::squish((string) $name);

        return $name === '' ? null : $write($name);
    }
}
