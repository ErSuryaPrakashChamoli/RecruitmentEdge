<?php

namespace App\Services;

use App\Enums\FeedbackRecommendation;
use App\Events\InterviewFeedbackSubmitted;
use App\Models\AuditLog;
use App\Models\Interview;
use App\Models\InterviewFeedback;
use App\Models\User;
use App\Services\Lifecycle\LifecycleGuard;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Phase 8.3: the only writer of interview feedback.
 *
 * - Only the interviewer the interview is assigned to gives and corrects its feedback (owner, 2026-12-21): not the
 *   recruiter who scheduled it, a manager or an administrator. When the interviewer cannot, the interview is given to
 *   somebody else first (InterviewService::changeInterviewer()).
 * - Feedback is submitted while the interview is still open; completing the interview (the round's
 *   decision) locks it.
 * - A correction never edits the original: it adds a new version with a reason, the original stays
 *   as history, and the correction inherits the lock.
 * - Every factor of the interview's round type must be rated; the round's rating is worked out from them and their
 *   weightage, never typed. The factors are copied onto the feedback, and a correction is rated on the same ones.
 * - The interviewer of the final round may propose the candidate's net pay for a month: a reference for HR, which no offer
 *   is worked out from (owner, 2026-12-21).
 *
 * Audit rows carry ids, the recommendation and the rating — never the feedback text or the proposed pay.
 */
class InterviewFeedbackService
{
    /**
     * @param  array{recommendation: FeedbackRecommendation|string, feedback: string, ratings: array<string, mixed>, proposed_net_salary?: float|int|string|null}  $data
     */
    public function submit(Interview $interview, array $data, User $actor): InterviewFeedback
    {
        if (! $this->canSubmit($actor, $interview)) {
            throw new DomainException('Only the assigned interviewer can give the feedback of this interview.');
        }

        if ($interview->status->isTerminal()) {
            throw new DomainException("Feedback can no longer be added: the interview is {$interview->status->label()}. Use a correction instead.");
        }

        if ($interview->feedback()->where('interviewer_id', $interview->interviewer_id)->exists()) {
            throw new DomainException('Feedback from this interviewer is already recorded — use a correction to change it.');
        }

        return DB::transaction(fn (): InterviewFeedback => LifecycleGuard::allow(function () use ($interview, $data, $actor): InterviewFeedback {
            $scorecard = $interview->ratingScorecard();

            $feedback = InterviewFeedback::query()->create([
                ...$this->content($data, $scorecard->snapshot(), $interview),
                'scorecard_id' => $scorecard->id,
                'interview_id' => $interview->id,
                'interviewer_id' => $interview->interviewer_id,
                'submitted_by' => $actor->id,
                'version' => 1,
                'is_current' => true,
            ]);

            AuditLog::record($feedback, 'interview_feedback_submitted', null, $this->auditFacts($feedback, $actor));

            InterviewFeedbackSubmitted::dispatch($interview->id, $feedback->id, $actor->id);

            return $feedback;
        }));
    }

    /**
     * @param  array{recommendation: FeedbackRecommendation|string, feedback: string, ratings: array<string, mixed>, proposed_net_salary?: float|int|string|null}  $data
     */
    public function correct(InterviewFeedback $feedback, array $data, string $reason, User $actor): InterviewFeedback
    {
        $reason = trim($reason);

        if (! $this->canCorrect($actor, $feedback)) {
            throw new DomainException('Only the interviewer who gave this feedback can correct it.');
        }

        if ($reason === '') {
            throw new DomainException('A reason is required to correct feedback.');
        }

        return DB::transaction(fn (): InterviewFeedback => LifecycleGuard::allow(function () use ($feedback, $data, $reason, $actor): InterviewFeedback {
            $current = InterviewFeedback::query()->whereKey($feedback->id)->lockForUpdate()->firstOrFail();

            if (! $current->is_current) {
                throw new DomainException('This feedback has already been corrected — correct the current version.');
            }

            $current->update(['is_current' => false]);

            $correction = InterviewFeedback::query()->create([
                ...$this->content($data, $current->scorecardSnapshot(), $current->interview),
                'scorecard_id' => $current->scorecard_id,
                'interview_id' => $current->interview_id,
                'interviewer_id' => $current->interviewer_id,
                'submitted_by' => $actor->id,
                'version' => $current->version + 1,
                'is_current' => true,
                'supersedes_id' => $current->id,
                'correction_reason' => mb_substr($reason, 0, 255),
                'locked_at' => $current->locked_at,
            ]);

            AuditLog::record($correction, 'interview_feedback_corrected', $this->auditFacts($current, $actor), [...$this->auditFacts($correction, $actor), 'reason' => $correction->correction_reason]);

            return $correction;
        }));
    }

    /**
     * Locks every current feedback entry of an interview (called when the interview is completed —
     * the round's hiring decision). Idempotent.
     */
    public function lock(Interview $interview): int
    {
        return LifecycleGuard::allow(fn (): int => InterviewFeedback::query()
            ->where('interview_id', $interview->id)
            ->whereNull('locked_at')
            ->get()
            ->each(fn (InterviewFeedback $feedback) => $feedback->update(['locked_at' => now()]))
            ->count());
    }

    public function canSubmit(User $user, Interview $interview): bool
    {
        return $interview->isInterviewer($user);
    }

    public function canCorrect(User $user, InterviewFeedback $feedback): bool
    {
        return $feedback->is_current
            && $user->employee_id !== null
            && (int) $user->employee_id === (int) $feedback->interviewer_id;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array{factors: list<array{key: string, name: string, weight: int}>}  $snapshot
     * @return array<string, mixed>
     */
    private function content(array $data, array $snapshot, Interview $interview): array
    {
        $recommendation = $data['recommendation'] instanceof FeedbackRecommendation ? $data['recommendation'] : FeedbackRecommendation::tryFrom((string) ($data['recommendation'] ?? ''));

        if ($recommendation === null || blank($data['feedback'] ?? null)) {
            throw new DomainException('Feedback needs a recommendation and written comments.');
        }

        $ratings = InterviewFeedback::normalizeRatings($data['ratings'] ?? null, $snapshot['factors']) ?? [];
        $missing = collect($snapshot['factors'])->reject(fn (array $factor): bool => isset($ratings[$factor['key']]))->pluck('name');

        if ($missing->isNotEmpty()) {
            throw new DomainException('Rate every factor from 1 to '.InterviewFeedback::RATING_MAX.'. Still missing: '.$missing->implode(', ').'.');
        }

        return [
            'recommendation' => $recommendation,
            'feedback' => trim((string) $data['feedback']),
            'proposed_net_salary' => $this->proposedPay($data['proposed_net_salary'] ?? null, $interview),
            'ratings' => $ratings,
            'scorecard_snapshot' => $snapshot,
        ];
    }

    private function proposedPay(mixed $amount, Interview $interview): ?float
    {
        if (blank($amount)) {
            return null;
        }

        if (! $interview->isFinalRound()) {
            throw new DomainException('The net pay can only be proposed with the feedback of the final round.');
        }

        [$least, $most] = ClientCurrency::monthlyPayRange();

        if (! is_numeric($amount) || $amount < $least || $amount > $most) {
            throw new DomainException('Enter the proposed net pay for one month, between '.ClientCurrency::format($least, 0).' and '.ClientCurrency::format($most, 0).'.');
        }

        return round((float) $amount, 2);
    }

    /**
     * @return array<string, mixed>
     */
    private function auditFacts(InterviewFeedback $feedback, User $actor): array
    {
        return [
            'interview_id' => $feedback->interview_id,
            'interviewer_id' => $feedback->interviewer_id,
            'version' => $feedback->version,
            'recommendation' => $feedback->recommendation?->value,
            'score' => $feedback->score,
            'rating_percent' => $feedback->score_percent,
            'by_user_id' => $actor->id,
        ];
    }
}
