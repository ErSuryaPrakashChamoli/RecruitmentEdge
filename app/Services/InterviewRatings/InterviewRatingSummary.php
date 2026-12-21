<?php

namespace App\Services\InterviewRatings;

use App\Models\CandidateStageHistory;
use App\Services\Metrics\MetricPeriod;
use Illuminate\Support\Collection;

/**
 * An application's interview rounds rated so far and the final rating they add up to.
 */
final readonly class InterviewRatingSummary
{
    /**
     * @param  Collection<int, InterviewRoundRating>  $rounds  in round order
     * @param  int  $passPercent  the pass mark in force now; 0 = none set
     * @param  CandidateStageHistory|null  $permission  the permission to go ahead on these ratings although they are too low
     */
    public function __construct(public Collection $rounds, public int $passPercent, public ?CandidateStageHistory $permission = null) {}

    /**
     * The rounds' ratings by their weightage, to one decimal: the figure shown is the figure compared.
     */
    public function percent(): ?float
    {
        return $this->rounds->isEmpty() ? null : round($this->rounds->sum(fn (InterviewRoundRating $round): float => $round->points()), 1);
    }

    /**
     * Whether these ratings are high enough; null while there is nothing to judge.
     */
    public function passes(): ?bool
    {
        if ($this->rounds->isEmpty() || ($this->passPercent === 0 && $this->rounds->every(fn (InterviewRoundRating $round): bool => $round->passPercent === null))) {
            return null;
        }

        return $this->shortfall() === null;
    }

    /**
     * Why these ratings are too low to go ahead, or null.
     */
    public function shortfall(): ?string
    {
        $low = $this->rounds->first(fn (InterviewRoundRating $round): bool => $round->belowMinimum());

        if ($low !== null) {
            return "{$low->label()} was rated ".self::format($low->percent)."; it needs at least {$low->passPercent}%.";
        }

        $percent = $this->percent();

        return $percent !== null && $percent < $this->passPercent
            ? 'The interview rating so far is '.self::format($percent)."; at least {$this->passPercent}% is needed to go ahead."
            : null;
    }

    /**
     * Why the candidate cannot go ahead: too low, and nobody authorised has allowed it. Null when they can.
     */
    public function blocker(): ?string
    {
        return $this->permission === null ? $this->shortfall() : null;
    }

    /**
     * "Allowed to go ahead by Asha Rao on 20 Dec 2026: Strong references", dated by the client's calendar; or null.
     */
    public function permissionNote(): ?string
    {
        return $this->permission !== null
            ? 'Allowed to go ahead by '.($this->permission->changedBy?->fullName() ?? 'System')." on {$this->permission->created_at->copy()->setTimezone(MetricPeriod::timezone())->format('d M Y')}: {$this->permission->remarks}"
            : null;
    }

    /**
     * 72.0 as "72%", 72.46 as "72.5%".
     */
    public static function format(float $percent): string
    {
        return round($percent, 1).'%';
    }
}
