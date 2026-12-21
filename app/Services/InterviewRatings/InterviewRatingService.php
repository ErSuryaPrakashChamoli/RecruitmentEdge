<?php

namespace App\Services\InterviewRatings;

use App\Enums\ApplicationStatus;
use App\Enums\CandidateStage;
use App\Enums\StageHistoryEvent;
use App\Models\CandidateApplication;
use App\Models\CandidateStageHistory;
use App\Models\Interview;
use App\Models\RecruitmentSetting;
use Illuminate\Support\Collection;

/**
 * The final interview rating of an application and whether it is high enough to go ahead.
 *
 * - A round's rating is its factors' 1–5 ratings by weightage, as a percentage (InterviewFeedback).
 * - The final rating is the rounds' ratings by each round type's weightage. Only rated rounds count, so it is meaningful
 *   after every round; a round held again replaces its earlier attempt.
 * - Until a candidate is Selected they go ahead only while the rating so far reaches the pass mark (setting
 *   `interview_pass_percent`, 0 = none) and every rated round reaches its own minimum. InterviewService and
 *   StageTransitionService enforce this on every path, pipeline overrides included. The way out is a corrected rating,
 *   a changed pass mark, or the written permission of someone with `pipeline.override` (owner, 2026-12-20:
 *   StageTransitionService::allowLowRating()), all of which are recorded. A permission covers the ratings given before
 *   it: a later round or correction that leaves the candidate too low needs a new one.
 */
class InterviewRatingService
{
    public function passPercent(): int
    {
        return (int) RecruitmentSetting::get('interview_pass_percent', 0);
    }

    /**
     * @param  int|null  $upToRound  count only rounds up to this number
     */
    public function summary(CandidateApplication $application, ?int $upToRound = null): InterviewRatingSummary
    {
        $rated = $application->interviews()->with(['feedback.interviewer', 'interviewer'])->orderBy('id')->get()
            ->filter(fn (Interview $interview): bool => ! $interview->status->didNotTakePlace()
                && $interview->ratingPercent() !== null
                && ($upToRound === null || $interview->round_number <= $upToRound))
            ->keyBy('round_number')
            ->sortKeys()
            ->values();

        $snapshots = $rated->map(fn (Interview $interview): array => $interview->feedback->whereNotNull('score_percent')->last()->scorecardSnapshot());
        $totalWeight = $snapshots->sum('weight');

        $rounds = $rated->map(fn (Interview $interview, int $position): InterviewRoundRating => new InterviewRoundRating(
            interview: $interview,
            type: $snapshots[$position]['name'],
            percent: $interview->ratingPercent(),
            weight: $snapshots[$position]['weight'],
            passPercent: $snapshots[$position]['pass_percent'],
            share: $snapshots[$position]['weight'] / $totalWeight * 100,
        ));
        $summary = new InterviewRatingSummary($rounds, $this->passPercent());

        return $summary->shortfall() === null
            ? $summary
            : new InterviewRatingSummary($rounds, $summary->passPercent, $this->permissionFor($application, $rounds));
    }

    /**
     * The low rating someone authorised could let this candidate go ahead on, or null when nothing needs permission.
     */
    public function awaitingPermission(CandidateApplication $application): ?string
    {
        return $application->status === ApplicationStatus::Active && ! $this->alreadySelected($application)
            ? $this->summary($application)->blocker()
            : null;
    }

    /**
     * Why the application may not move to this stage because of its interview rating, or null.
     */
    public function stageBlocker(CandidateApplication $application, CandidateStage $target): ?string
    {
        if ($this->alreadySelected($application)) {
            return null;
        }

        $summary = $this->summary($application);

        if ($target->order() >= CandidateStage::Selected->order() && $summary->passPercent > 0 && $summary->rounds->isEmpty()) {
            return "No interview round has been rated yet. A rating of at least {$summary->passPercent}% is needed before the candidate can be selected.";
        }

        return $summary->blocker();
    }

    /**
     * Why a further round may not be scheduled because of the rounds before it, or null. The same round may always be
     * held again.
     */
    public function nextRoundBlocker(CandidateApplication $application, int $roundNumber): ?string
    {
        return $this->alreadySelected($application) ? null : $this->summary($application, $roundNumber - 1)->blocker();
    }

    /**
     * Why this round may not be completed as Selected, or null.
     */
    public function completionBlocker(Interview $interview): ?string
    {
        $application = $interview->candidateApplication;

        if ($this->alreadySelected($application)) {
            return null;
        }

        $summary = $this->summary($application, (int) $interview->round_number);

        if ($summary->passPercent > 0 && $interview->feedback()->exists() && $interview->feedback()->whereNotNull('score_percent')->doesntExist()) {
            return 'This round\'s feedback has no ratings. Use "Correct" on the feedback to add them.';
        }

        return $summary->blocker();
    }

    /**
     * The latest permission, as long as none of these rounds was rated after it.
     *
     * @param  Collection<int, InterviewRoundRating>  $rounds
     */
    private function permissionFor(CandidateApplication $application, Collection $rounds): ?CandidateStageHistory
    {
        $permission = $application->stageHistory()->where('event', StageHistoryEvent::LowRatingAllowed)->with('changedBy')->first();
        $lastRatedAt = $rounds->flatMap(fn (InterviewRoundRating $round): Collection => $round->interview->feedback->whereNotNull('score_percent'))->max('created_at');

        return $permission !== null && ($lastRatedAt === null || $permission->created_at->gte($lastRatedAt)) ? $permission : null;
    }

    private function alreadySelected(CandidateApplication $application): bool
    {
        return $application->current_stage->order() >= CandidateStage::Selected->order();
    }
}
