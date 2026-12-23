<?php

namespace App\Enums;

enum EmploymentType: string
{
    case Permanent = 'permanent';
    case Contract = 'contract';
    case Temporary = 'temporary';
    case Internship = 'internship';
    case Consultant = 'consultant';

    public function label(): string
    {
        return match ($this) {
            self::Permanent => 'Permanent',
            self::Contract => 'Contract',
            self::Temporary => 'Temporary',
            self::Internship => 'Internship',
            self::Consultant => 'Consultant',
        };
    }

    /**
     * The types an employment offer can be for: a consultant is engaged with a consultant engagement letter instead.
     *
     * @return array<string, string> value => label
     */
    public static function ofEmployees(): array
    {
        return collect(self::cases())->reject(fn (self $type): bool => $type === self::Consultant)->mapWithKeys(fn (self $type): array => [$type->value => $type->label()])->all();
    }
}
