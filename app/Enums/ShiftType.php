<?php

namespace App\Enums;

/**
 * As in HumIQ's shift master: a shift with a start and an end, or one where only the hours count.
 */
enum ShiftType: string
{
    case Fixed = 'fixed';
    case Flexible = 'flexible';

    public function label(): string
    {
        return match ($this) {
            self::Fixed => 'Fixed timing',
            self::Flexible => 'Flexible (hours only)',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $type): array => [$type->value => $type->label()])->all();
    }
}
