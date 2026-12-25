<?php

namespace App\Enums;

/**
 * The two kinds of letter an offer goes out with (owner, 2026-12-23): an offer of employment, or the engagement of an
 * independent consultant. Since 2026-12-24 (owner) both are made the same way, with a salary structure, its breakup and
 * the salary approval: a consultant's structure is the one the administrator made for them (referral fees less TDS, a
 * fixed pay or a commission). The recruiter chooses the kind first, then a letter of that kind.
 */
enum OfferLetterType: string
{
    case Employment = 'employment';
    case Consultant = 'consultant';

    public function label(): string
    {
        return match ($this) {
            self::Employment => 'Employment offer letter',
            self::Consultant => 'Consultant engagement letter',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Employment => 'An employee, with a CTC and its salary breakup.',
            self::Consultant => 'An independent consultant, paid by the consultant\'s salary structure (referral fees less TDS).',
        };
    }

    /**
     * What an offer of this kind is hired as.
     */
    public function employmentType(): ?EmploymentType
    {
        return $this === self::Consultant ? EmploymentType::Consultant : null;
    }

    /**
     * The type a form or a record holds, as it holds it: the case itself, its value, or nothing (an employment letter, as
     * every letter and offer made before the types).
     */
    public static function of(mixed $value): self
    {
        return $value instanceof self ? $value : (self::tryFrom(is_scalar($value) ? (string) $value : '') ?? self::Employment);
    }

    /**
     * @return array<string, string> value => label
     */
    public static function options(): array
    {
        return array_column(array_map(fn (self $type): array => [$type->value, $type->label()], self::cases()), 1, 0);
    }

    /**
     * @return array<string, string> value => description
     */
    public static function descriptions(): array
    {
        return array_column(array_map(fn (self $type): array => [$type->value, $type->description()], self::cases()), 1, 0);
    }
}
