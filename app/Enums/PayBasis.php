<?php

namespace App\Enums;

/**
 * How a salary structure pays (owner, 2026-12-24): a fixed amount, or a commission on what the person brings in. The
 * administrator marks each structure; the recruiter chooses the structure, and the letter can say which it is.
 */
enum PayBasis: string
{
    case Fixed = 'fixed';
    case Commission = 'commission';

    public function label(): string
    {
        return match ($this) {
            self::Fixed => 'Fixed pay',
            self::Commission => 'Commission basis',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Fixed => 'The same amount every month.',
            self::Commission => 'Worked out from what the person brings in, such as business times the commission rate.',
        };
    }

    /**
     * @return array<string, string> value => label
     */
    public static function options(): array
    {
        return array_column(array_map(fn (self $basis): array => [$basis->value, $basis->label()], self::cases()), 1, 0);
    }

    /**
     * @return array<string, string> value => description
     */
    public static function descriptions(): array
    {
        return array_column(array_map(fn (self $basis): array => [$basis->value, $basis->description()], self::cases()), 1, 0);
    }
}
