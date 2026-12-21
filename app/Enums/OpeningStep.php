<?php

namespace App\Enums;

/**
 * How far the candidate who takes up one of a requisition's openings has come, in order. See
 * App\Services\Openings\RequisitionOpenings.
 */
enum OpeningStep: int
{
    case Selected = 1;
    case Offered = 2;
    case Released = 3;
    case Accepted = 4;
    case Joined = 5;

    public function label(): string
    {
        return match ($this) {
            self::Selected => 'Selected',
            self::Offered => 'Offer being prepared',
            self::Released => 'Offer released',
            self::Accepted => 'Offer accepted',
            self::Joined => 'Joined',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Selected, self::Offered => 'info',
            self::Released => 'warning',
            self::Accepted, self::Joined => 'success',
        };
    }

    /**
     * "2 offers released", as part of a sentence.
     */
    public function counted(int $count): string
    {
        $offers = str('offer')->plural($count);

        return match ($this) {
            self::Selected => "{$count} selected",
            self::Offered => "{$count} {$offers} being prepared",
            self::Released => "{$count} {$offers} released",
            self::Accepted => "{$count} {$offers} accepted",
            self::Joined => "{$count} joined",
        };
    }

    /**
     * What cannot be done any more while every opening is taken by somebody who has come this far.
     */
    public function refusal(): string
    {
        return match ($this) {
            self::Selected => 'No other candidate can be selected',
            self::Offered => 'No other offer can be made',
            self::Released => 'No other offer can be released',
            self::Accepted => 'No other offer can be accepted',
            self::Joined => 'Nobody else can be marked as joined',
        };
    }
}
