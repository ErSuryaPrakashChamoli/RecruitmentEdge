<?php

namespace App\Enums;

enum InterviewRoundNumber: int
{
    case First = 1;
    case Second = 2;
    case Third = 3;
    case Fourth = 4;
    case Final = 5;

    public function label(): string
    {
        return match ($this) {
            self::First => 'First',
            self::Second => 'Second',
            self::Third => 'Third',
            self::Fourth => 'Fourth',
            self::Final => 'Final',
        };
    }

    /**
     * Whether an interview with this round number is the round meant here. Any later round before the
     * final counts for an earlier one; only the final counts as the final.
     */
    public function covers(int $roundNumber): bool
    {
        return $roundNumber >= $this->value && ($this === self::Final || $roundNumber < self::Final->value);
    }

    /**
     * The stage a finished round stands for. Extra rounds before the final stay at Interview 2.
     */
    public static function stageFor(int $roundNumber): CandidateStage
    {
        return match (true) {
            $roundNumber <= self::First->value => CandidateStage::Interview1,
            $roundNumber < self::Final->value => CandidateStage::Interview2,
            default => CandidateStage::FinalInterview,
        };
    }
}
