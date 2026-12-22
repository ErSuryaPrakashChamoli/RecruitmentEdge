<?php

namespace App\Enums;

/**
 * Where a separation of a hire was raised: in RMS (then sent to HumIQ for approval) or in HumIQ (then told to RMS).
 */
enum HireSeparationSource: string
{
    case Rms = 'rms';
    case Humiq = 'humiq';

    public function label(): string
    {
        return match ($this) {
            self::Rms => 'Raised in RMS',
            self::Humiq => 'Raised in HumIQ',
        };
    }
}
