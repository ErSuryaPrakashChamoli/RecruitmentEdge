<?php

namespace App\Services\InterviewRatings;

use App\Enums\InterviewRoundNumber;
use App\Models\Interview;

/**
 * One rated interview round of an application and what it adds to the final rating.
 */
final readonly class InterviewRoundRating
{
    public function __construct(
        public Interview $interview,
        public string $type,
        public float $percent,
        public int $weight,
        public ?int $passPercent,
        /** This round's part of the final rating, in percent, among the rounds rated so far. */
        public float $share,
    ) {}

    public function points(): float
    {
        return $this->percent * $this->share / 100;
    }

    public function belowMinimum(): bool
    {
        return $this->passPercent !== null && round($this->percent, 1) < $this->passPercent;
    }

    /**
     * "First round (HR Round)"
     */
    public function label(): string
    {
        $number = InterviewRoundNumber::tryFrom((int) $this->interview->round_number)?->label();

        return ($number !== null ? "{$number} round" : "Round {$this->interview->round_number}")." ({$this->type})";
    }
}
