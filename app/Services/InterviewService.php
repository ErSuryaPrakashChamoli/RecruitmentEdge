<?php

namespace App\Services;

use App\Enums\ApplicationStatus;
use App\Enums\CandidateStage;
use App\Enums\InterviewMode;
use App\Enums\InterviewResult;
use App\Enums\InterviewStatus;
use App\Events\InterviewCancelled;
use App\Events\InterviewCompleted;
use App\Events\InterviewConfirmed;
use App\Events\InterviewerChanged;
use App\Events\InterviewMarkedNoShow;
use App\Events\InterviewRescheduled;
use App\Events\InterviewScheduled;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\Interview;
use App\Models\Interviewer;
use App\Models\InterviewScorecard;
use App\Models\RecruitmentRejectionReason;
use App\Models\User;
use App\Services\Automation\RecipientResolver;
use App\Services\InformationSheets\InformationFormGate;
use App\Services\InterviewRatings\InterviewRatingService;
use App\Services\Lifecycle\LifecycleGuard;
use App\Services\Lifecycle\RowLock;
use App\Services\Notices\StaffNotices;
use App\Services\Openings\RequisitionOpenings;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The only code path allowed to schedule, reschedule, hold, confirm, cancel, mark a no-show or
 * complete an interview (Phase 8.3: the model refuses any other write).
 * Section 15: "Interview feedback must be mandatory before completing the interview" — enforced
 * here, not just as a UI validation, so it can't be bypassed by any other write path. Scheduling
 * also keeps the application's pipeline stage in sync (forward-only) inside the same transaction.
 */
class InterviewService
{
    public function __construct(
        private readonly StageTransitionService $stageTransitions,
        private readonly StaffNotices $notices,
        private readonly InformationFormGate $informationForms,
        private readonly InterviewRatingService $ratings,
        private readonly RequisitionOpenings $openings,
        private readonly RecipientResolver $reachable,
    ) {}

    /**
     * Schedules a new interview round for an active application, advancing the application to
     * Interview Scheduled when it hasn't reached that stage yet (an application already past it —
     * e.g. scheduling round 2 after Interview 1 — keeps its stage), then notifies the interviewer
     * and the application's recruiter. The first interview is refused until the candidate's
     * information form is received. The round type is given as scorecard_id, or by its
     * name in round_name. The rounds go in turn, the Final after any of them (StageTransitionService::roundsOnOffer()). A
     * further round is refused while the rounds before it are rated below the pass mark, and every interview once all
     * openings of the requisition are filled or the candidate was selected.
     *
     * @param  array{interviewer_id: int|string, scheduled_at: CarbonInterface|string, mode: InterviewMode|string, round_number?: int|string|null, scorecard_id?: int|string|null, round_name?: string|null, location?: string|null, meeting_link?: string|null, meeting_provider?: string|null, remarks?: string|null}  $data
     */
    public function schedule(CandidateApplication $application, array $data, ?Employee $actor = null): Interview
    {
        if ($application->status !== ApplicationStatus::Active) {
            throw new DomainException("Cannot schedule an interview for an application that is not active (current status: {$application->status->label()}).");
        }

        if ($application->current_stage->isAfterInterviews()) {
            throw new DomainException('The candidate has already been selected, so no further interview can be scheduled.');
        }

        if (($blocker = $this->openings->filledBlocker($application)) !== null) {
            throw new DomainException($blocker);
        }

        $this->informationForms->ensureNotMissing($application);

        $mode = ($data['mode'] ?? null) instanceof InterviewMode ? $data['mode'] : InterviewMode::tryFrom((string) ($data['mode'] ?? ''));

        if ($mode === null) {
            throw new DomainException('A valid interview mode is required.');
        }

        if (blank($data['interviewer_id'] ?? null) || blank($data['scheduled_at'] ?? null)) {
            throw new DomainException('An interviewer and a scheduled date/time are required to schedule an interview.');
        }

        if (($blocker = $this->interviewerBlocker((int) $data['interviewer_id'])) !== null) {
            throw new DomainException($blocker);
        }

        $interview = DB::transaction(function () use ($application, $data, $mode, $actor): Interview {
            $roundNumber = filled($data['round_number'] ?? null)
                ? (int) $data['round_number']
                : $this->nextRoundNumber($application);

            if (($blocker = $this->stageTransitions->roundBlocker($application, $roundNumber) ?? $this->ratings->nextRoundBlocker($application, $roundNumber)) !== null) {
                throw new DomainException($blocker);
            }

            $interview = $application->interviews()->create([
                'round_number' => $roundNumber,
                'round_name' => $data['round_name'] ?? null,
                'scorecard_id' => $data['scorecard_id'] ?? InterviewScorecard::findByName($data['round_name'] ?? null)?->id,
                'interviewer_id' => $data['interviewer_id'],
                'scheduled_at' => Carbon::parse($data['scheduled_at']),
                'mode' => $mode,
                'location' => $data['location'] ?? null,
                'meeting_link' => $data['meeting_link'] ?? null,
                'meeting_provider' => filled($data['meeting_provider'] ?? null) ? $data['meeting_provider'] : null,
                'remarks' => $data['remarks'] ?? null,
                'status' => InterviewStatus::Scheduled,
                'created_by' => $actor?->id,
            ]);

            if ($application->current_stage->order() < CandidateStage::InterviewScheduled->order()) {
                $this->stageTransitions->transitionTo($application, CandidateStage::InterviewScheduled, $actor, "Interview round {$roundNumber} scheduled");
            }

            return $interview;
        });

        InterviewScheduled::dispatch($interview, $actor);

        $this->notifyParticipants(
            $interview,
            'Interview scheduled',
            "Interview round {$interview->round_number} with {$application->candidate->full_name} is scheduled for {$interview->scheduled_at->format('d M Y, h:i A')}.{$this->whereabouts($interview)}",
            'info',
            "interview-scheduled-{$interview->id}",
            $actor,
            isTheirs: true,
        );

        return $interview;
    }

    /**
     * Why this employee cannot be given an interview, or null: a new interview goes to someone on the active interviewer
     * list (Phase 8.6, D8.6-009) who can sign in. Only the interviewer gives the feedback (owner, 2026-12-21), so without
     * a login they would neither be told of the interview nor could the candidate ever go on. Names nobody: the Copilot
     * passes it to the AI provider.
     */
    public function interviewerBlocker(int $employeeId): ?string
    {
        if (! Interviewer::isActiveInterviewer($employeeId)) {
            return 'The interviewer must be on the active interviewer list (Templates & Setup → Interviewers).';
        }

        return $this->reachable->isReachable(Employee::query()->find($employeeId))
            ? null
            : 'This interviewer cannot sign in to RMS, so they could not be told about the interview or give its feedback. Invite them under Administration → Users first, or choose another interviewer.';
    }

    /**
     * @param  array{interviewer_id?: int|null, mode?: InterviewMode|null, location?: string|null, meeting_link?: string|null}  $changes  optional slot details that move with the new time (e.g. a self-scheduled slot with another interviewer)
     */
    public function reschedule(Interview $interview, CarbonInterface $scheduledAt, ?string $remarks = null, ?Employee $actor = null, array $changes = []): Interview
    {
        $previousInterviewerId = null;
        $wasSoon = false;

        DB::transaction(function () use ($interview, $scheduledAt, $remarks, $actor, $changes, &$previousInterviewerId, &$wasSoon): void {
            $this->lockFresh($interview);
            $this->ensureNotTerminal($interview, 'reschedule');
            $this->ensureNotSettled($interview);
            $previousInterviewerId = $interview->interviewer_id;
            $wasSoon = $interview->isSoon();
            $this->ensureMayBeGivenTo($interview, $changes['interviewer_id'] ?? null);

            LifecycleGuard::allow(fn () => $interview->forceFill([
                ...array_filter(array_intersect_key($changes, array_flip(['interviewer_id', 'mode', 'location', 'meeting_link'])), fn ($value) => $value !== null),
                'scheduled_at' => $scheduledAt,
                'status' => InterviewStatus::Rescheduled,
                'remarks' => $this->appendRemarks($interview, 'Rescheduled', $remarks, $actor),
            ])->save());
            $interview->unsetRelation('interviewer');

            InterviewRescheduled::dispatch($interview, $actor, now()->getTimestamp());
        });

        $this->notifyParticipants(
            $interview,
            'Interview rescheduled',
            "The interview for {$interview->candidateApplication->candidate->full_name} has been rescheduled to {$interview->scheduled_at->format('d M Y, h:i A')}.{$this->whereabouts($interview)}",
            'warning',
            "interview-rescheduled-{$interview->id}-{$interview->scheduled_at->getTimestamp()}",
            $actor,
            alsoByEmail: $wasSoon || $interview->isSoon(),
            isTheirs: true,
        );

        if ($previousInterviewerId !== null && (int) $previousInterviewerId !== (int) $interview->interviewer_id) {
            $this->tellPreviousInterviewer($interview, (int) $previousInterviewerId, 'The interview was moved and given to another interviewer.', $actor, $wasSoon);
        }

        return $interview;
    }

    /**
     * Gives an interview to somebody else and leaves its time and place as they are. For an interviewer who cannot make it,
     * and for one who cannot give the feedback the candidate is waiting for: nobody else may give it for them.
     */
    public function changeInterviewer(Interview $interview, int $interviewerId, ?string $remarks = null, ?Employee $actor = null): Interview
    {
        $previousInterviewerId = null;

        DB::transaction(function () use ($interview, $interviewerId, $remarks, $actor, &$previousInterviewerId): void {
            $this->lockFresh($interview);
            $this->ensureNotTerminal($interview, 'change the interviewer of');
            $this->ensureNotSettled($interview);

            if ($interviewerId === (int) $interview->interviewer_id) {
                throw new DomainException('This interview already belongs to that interviewer. Choose somebody else, or a new time.');
            }

            $this->ensureMayBeGivenTo($interview, $interviewerId);
            $previousInterviewerId = $interview->interviewer_id;

            LifecycleGuard::allow(fn () => $interview->forceFill([
                'interviewer_id' => $interviewerId,
                'remarks' => $this->appendRemarks($interview, 'Interviewer changed', $remarks, $actor),
            ])->save());
            $interview->unsetRelation('interviewer');

            InterviewerChanged::dispatch($interview->id);
        });

        $isOver = $interview->scheduled_at->isPast();
        $round = "round {$interview->round_number} with {$interview->candidateApplication->candidate->full_name}, {$interview->scheduled_at->format('d M Y, h:i A')}";

        $this->notifyParticipants(
            $interview,
            'Interviewer changed',
            "{$interview->interviewer?->fullName()} is now the interviewer of {$round}.".($isOver ? '' : $this->whereabouts($interview)),
            'warning',
            "interviewer-changed-{$interview->id}-{$interviewerId}-{$interview->updated_at?->getTimestamp()}",
            $actor,
            isTheirs: true,
        );

        if ($previousInterviewerId !== null) {
            $this->tellPreviousInterviewer($interview, (int) $previousInterviewerId, 'The interview was given to another interviewer.', $actor, $interview->isSoon());
        }

        return $interview;
    }

    private function tellPreviousInterviewer(Interview $interview, int $previousInterviewerId, string $why, ?Employee $actor, bool $alsoByEmail): void
    {
        $this->notices->tell(
            [Employee::query()->find($previousInterviewerId)?->user],
            'Interviews',
            'Interview given to someone else',
            "You no longer interview {$interview->candidateApplication->candidate->full_name}. {$why}",
            'info',
            $interview,
            "interview-released-{$interview->id}-{$interview->interviewer_id}-{$interview->scheduled_at->getTimestamp()}",
            $actor?->user?->id,
            alsoByEmail: $alsoByEmail,
        );
    }

    /**
     * Cancels a not-yet-finished interview (e.g. the candidate cancelled a self-scheduled slot).
     * The application's stage is left as-is — cancelling a meeting is not a pipeline decision.
     * $cause is set when the cancellation is a consequence of the application closing (Phase 8.3
     * cascade); listeners use it so the candidate isn't sent a separate cancellation message.
     */
    public function cancel(Interview $interview, string $remarks, ?Employee $actor = null, ?string $cause = null): Interview
    {
        if (blank($remarks)) {
            throw new DomainException('Remarks are required to cancel an interview.');
        }

        DB::transaction(function () use ($interview, $remarks, $actor, $cause): void {
            $this->lockFresh($interview);
            $this->ensureNotTerminal($interview, 'cancel');

            // An application that closes takes its interviews with it, settled ones too.
            if ($cause === null) {
                $this->ensureNotSettled($interview);
            }

            LifecycleGuard::allow(fn () => $interview->forceFill([
                'status' => InterviewStatus::Cancelled,
                'remarks' => $this->appendRemarks($interview, 'Cancelled', $remarks, $actor),
            ])->save());

            InterviewCancelled::dispatch($interview, $actor, $cause);
        });

        // When the application closed, its recruiter hears of that instead, and an interview that is past takes nobody's time.
        if ($cause === null || $interview->scheduled_at->isFuture()) {
            $this->notifyParticipants(
                $interview,
                'Interview cancelled',
                "The interview for {$interview->candidateApplication->candidate->full_name} on {$interview->scheduled_at->format('d M Y, h:i A')} was cancelled.",
                'danger',
                "interview-cancelled-{$interview->id}",
                $actor,
                tellRecruiter: $cause === null,
            );
        }

        return $interview;
    }

    public function hold(Interview $interview, string $remarks, ?Employee $actor = null): Interview
    {
        if (blank($remarks)) {
            throw new DomainException('Remarks are required to put an interview on hold.');
        }

        DB::transaction(function () use ($interview, $remarks, $actor): void {
            $this->lockFresh($interview);
            $this->ensureNotTerminal($interview, 'put on hold');
            $this->ensureNotSettled($interview);

            LifecycleGuard::allow(fn () => $interview->forceFill([
                'status' => InterviewStatus::Hold,
                'remarks' => $this->appendRemarks($interview, 'On hold', $remarks, $actor),
            ])->save());
        });

        $this->notifyParticipants(
            $interview,
            'Interview put on hold',
            "The interview for {$interview->candidateApplication->candidate->full_name} on {$interview->scheduled_at->format('d M Y, h:i A')} is on hold and will not take place as planned.".StaffNotices::reason($remarks),
            'warning',
            "interview-hold-{$interview->id}-{$interview->updated_at->getTimestamp()}",
            $actor,
        );

        return $interview;
    }

    /**
     * Phase 8.3: the candidate did not attend. Recorded once (a finished interview cannot become a
     * no-show), announced after commit and the recruiter is alerted. The application's stage is
     * left as-is — a no-show is a fact about the meeting, not a hiring decision.
     */
    public function markNoShow(Interview $interview, ?Employee $actor = null, ?string $remarks = null): Interview
    {
        DB::transaction(function () use ($interview, $actor, $remarks): void {
            $this->lockFresh($interview);
            $this->ensureNotTerminal($interview, 'mark as a no-show');
            $this->ensureNotSettled($interview);

            LifecycleGuard::allow(fn () => $interview->forceFill([
                'status' => InterviewStatus::NoShow,
                'remarks' => $this->appendRemarks($interview, 'No-show', $remarks ?? 'Candidate did not attend', $actor),
            ])->save());

            InterviewMarkedNoShow::dispatch($interview->id, $interview->candidate_application_id, $actor?->id);
        });

        $application = $interview->candidateApplication;

        $this->notices->tell(
            [$application->recruiter?->user],
            'Interviews',
            'Candidate no-show',
            "{$application->candidate->full_name} did not show up for their interview.",
            'danger',
            $interview,
            "interview-no-show-{$interview->id}",
            $actor?->user?->id,
        );

        return $interview;
    }

    public function confirm(Interview $interview): Interview
    {
        DB::transaction(function () use ($interview): void {
            $this->lockFresh($interview);

            if (! $interview->status->awaitsConfirmation()) {
                throw new DomainException("Only a scheduled or rescheduled interview can be confirmed (current status: {$interview->status->label()}).");
            }

            $this->ensureNotSettled($interview);

            LifecycleGuard::allow(fn () => $interview->forceFill(['status' => InterviewStatus::Confirmed])->save());

            InterviewConfirmed::dispatch($interview);
        });

        return $interview;
    }

    public function complete(
        Interview $interview,
        InterviewResult $result,
        ?Employee $actor = null,
        ?RecruitmentRejectionReason $rejectionReason = null,
    ): Interview {
        if ($interview->status->isTerminal()) {
            throw new DomainException("Cannot complete an interview that is already {$interview->status->label()}.");
        }

        if ($interview->feedback()->doesntExist()) {
            throw new DomainException('At least one interview feedback entry is required before completing an interview.');
        }

        if ($result === InterviewResult::Rejected && $rejectionReason === null) {
            throw new DomainException('A rejection reason is required to complete an interview as Rejected.');
        }

        return DB::transaction(function () use ($interview, $result, $actor, $rejectionReason): Interview {
            $this->lockFresh($interview);

            if ($interview->status->isTerminal()) {
                throw new DomainException("Cannot complete an interview that is already {$interview->status->label()}.");
            }

            $this->ensureNotSettled($interview);

            if ($result === InterviewResult::Selected && ($blocker = $this->ratings->completionBlocker($interview)) !== null) {
                throw new DomainException($blocker.' Complete this round as On Hold or Rejected.');
            }

            LifecycleGuard::allow(fn () => $interview->forceFill([
                'status' => InterviewStatus::Completed,
                'result' => $result,
                'rejection_reason_id' => $result === InterviewResult::Rejected ? $rejectionReason->id : null,
            ])->save());

            // Phase 8.3: the round's decision locks its feedback; later changes are corrections.
            app(InterviewFeedbackService::class)->lock($interview);

            $application = $interview->candidateApplication;

            if ($result === InterviewResult::Rejected) {
                $this->stageTransitions->reject($application, $rejectionReason, $actor, 'Rejected at interview round '.$interview->round_number);
            } else {
                $this->stageTransitions->recordRoundHeld($application, $interview->round_number, $actor);
            }

            InterviewCompleted::dispatch($interview, $actor);

            return $interview;
        });
    }

    /**
     * Marks an application Selected outright — a distinct, explicit decision from any single
     * round's result, since an org may run further rounds even after a positive round outcome.
     * Refused while another round of the candidate is still to be held or has no feedback, and when every opening of the
     * requisition is taken.
     */
    public function selectCandidate(Interview $interview, ?Employee $actor = null): void
    {
        if (! $this->canSelectCandidateFrom($interview)) {
            throw new DomainException('A candidate can only be selected from a completed interview that was not rejected.');
        }

        $application = $interview->candidateApplication;

        DB::transaction(function () use ($interview, $application, $actor): void {
            $this->openings->lock($application->requisition_id);
            RowLock::fresh($application);

            $this->stageTransitions->ensureInterviewFeedback($application);
            $this->stageTransitions->transitionTo($application, CandidateStage::Selected, $actor, 'Selected after interview round '.$interview->round_number);
        });
    }

    /**
     * The round a new interview is when nobody says which: the one chosen for the candidate, else the next one in turn
     * (StageTransitionService::nextRound()).
     */
    public function nextRoundNumber(CandidateApplication $application): int
    {
        return $this->stageTransitions->nextRound($application)->value;
    }

    public function canSelectCandidateFrom(Interview $interview): bool
    {
        return $interview->status === InterviewStatus::Completed
            && $interview->result !== InterviewResult::Rejected;
    }

    /**
     * Phase 8.7 (D8.7-005): a transition takes the interview's row lock and re-reads it inside its
     * transaction, so two concurrent requests (a double click, the candidate portal and a recruiter)
     * decide on the current status — the second sees the first one's result and is refused.
     *
     * Phase 8.9: the application is locked first — the same order as the closure cascade
     * (application → interviews → offers → joining), so completing an interview while the
     * application is rejected waits instead of deadlocking (P89-PERF-021) — and the interview is
     * rebuilt from its locking read, never from a REPEATABLE READ snapshot (RowLock, P89-DQ-013).
     */
    private function lockFresh(Interview $interview): void
    {
        RowLock::key(CandidateApplication::class, $interview->candidate_application_id);
        RowLock::fresh($interview);
    }

    private function ensureNotTerminal(Interview $interview, string $verb): void
    {
        if ($interview->status->isTerminal()) {
            throw new DomainException("Cannot {$verb} an interview that is already {$interview->status->label()}.");
        }
    }

    /**
     * Read again rather than from what is loaded: the page may be older than the candidate's selection. Names nobody.
     */
    private function ensureNotSettled(Interview $interview): void
    {
        if ($interview->fresh(['candidateApplication', 'feedback'])?->isSettled()) {
            throw new DomainException('This interview was held and the candidate has since been selected, so it can no longer be changed.');
        }
    }

    /**
     * Whether an interview may change hands: the new interviewer has to be able to take it, and feedback once given stays
     * with the person who gave it.
     */
    private function ensureMayBeGivenTo(Interview $interview, int|string|null $interviewerId): void
    {
        if ($interviewerId === null || (int) $interviewerId === (int) $interview->interviewer_id) {
            return;
        }

        if ($interview->feedback()->exists()) {
            throw new DomainException('The interviewer has already given their feedback, so this interview cannot be given to somebody else.');
        }

        if (($blocker = $this->interviewerBlocker((int) $interviewerId)) !== null) {
            throw new DomainException($blocker);
        }
    }

    private function appendRemarks(Interview $interview, string $prefix, ?string $remarks, ?Employee $actor): ?string
    {
        if (blank($remarks)) {
            return $interview->remarks;
        }

        $line = "{$prefix}: {$remarks}".($actor !== null ? " ({$actor->fullName()})" : '');

        return filled($interview->remarks) ? $interview->remarks."\n".$line : $line;
    }

    /**
     * Tells the interviewer and the recruiter, once when they are the same person, and not the one who made the change.
     * By email too when the interview is today or tomorrow: otherwise somebody may turn up for nothing, or not at all.
     *
     * @param  bool  $isTheirs  the interviewer has this interview to take, and so its feedback to give
     */
    private function notifyParticipants(Interview $interview, string $title, string $body, string $color, string $key, ?Employee $actor, bool $tellRecruiter = true, ?bool $alsoByEmail = null, bool $isTheirs = false): void
    {
        $tell = fn (?User $person, string $text) => $this->notices->tell(
            [$person],
            'Interviews',
            $title,
            $text,
            $color,
            $interview,
            $key,
            $actor?->user?->id,
            alsoByEmail: $alsoByEmail ?? $interview->isSoon(),
        );

        $tell($interview->interviewer?->user, $body.($isTheirs ? $this->feedbackDuty($interview) : ''));

        if ($tellRecruiter) {
            $tell($interview->candidateApplication->recruiter?->user, $body);
        }
    }

    private function feedbackDuty(Interview $interview): string
    {
        return $interview->scheduled_at->isPast()
            ? ' Please open it and add your feedback: only you can give it.'
            : ' When it is over, open it and add your feedback: only you can give it.';
    }

    /**
     * How and where, in the notice itself: the interviewer needs it without opening the interview.
     */
    private function whereabouts(Interview $interview): string
    {
        $place = $interview->mode === InterviewMode::VideoCall ? $interview->meeting_link : $interview->location;

        return " {$interview->mode->label()}".(filled($place) ? ": {$place}" : '').'.';
    }
}
