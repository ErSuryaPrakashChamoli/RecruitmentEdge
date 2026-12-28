<?php

namespace App\Services;

use App\Enums\ApplicationStatus;
use App\Enums\CandidateStage;
use App\Enums\InterviewRoundNumber;
use App\Enums\InterviewStatus;
use App\Enums\JoiningStatus;
use App\Enums\JoiningStep;
use App\Enums\OfferStatus;
use App\Enums\OpeningStep;
use App\Enums\SalaryApprovalStatus;
use App\Enums\StageHistoryEvent;
use App\Enums\StageRequirement;
use App\Events\CandidateStageChanged;
use App\Models\AuditLog;
use App\Models\CandidateApplication;
use App\Models\CandidateJoining;
use App\Models\Employee;
use App\Models\Interview;
use App\Models\RecruitmentRejectionReason;
use App\Models\RequisitionPipelineStage;
use App\Services\InformationSheets\InformationFormGate;
use App\Services\InterviewRatings\InterviewRatingService;
use App\Services\Lifecycle\ApplicationClosureCascade;
use App\Services\Lifecycle\LifecycleGuard;
use App\Services\Lifecycle\RowLock;
use App\Services\Openings\RequisitionOpenings;
use App\Services\SalaryApprovals\SalaryApprovals;
use Closure;
use DomainException;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The only code path allowed to change a CandidateApplication's stage or status. Every change is
 * written atomically with a permanent `candidate_stage_histories` row (Section 13: the historical
 * recruitment journey is never overwritten) and announced with CandidateStageChanged once the
 * transaction commits.
 *
 * Two ways to move forward:
 * - transitionTo() takes a canonical CandidateStage — used by the domain services (interviews,
 *   offers, joining) and legacy callers. On a requisition with a configured pipeline the
 *   application's pipeline stage follows along to the matching configured stage.
 * - moveToStage() takes a configured RequisitionPipelineStage and enforces that pipeline's rules
 *   (allowed transitions, terminal stages, required remarks/actions). An authorised override
 *   (pipeline.override + remarks) may bypass those rules — never the forward-only milestone
 *   order — and is flagged on the history row and in the audit log.
 *
 * A person (or the Copilot, or an automation) moves a candidate ONE stage at a time (owner,
 * 2026-12-18): only the immediate next stage is offered and accepted, so every stage is passed
 * through and recorded in order. A stage with explicitly configured next stages (stage builder)
 * leads only to those. Domain services recording a fact (transitionTo) are not limited by this.
 *
 * Nobody is moved on from an interview stage before the interview's feedback is submitted (owner,
 * 2026-12-19): see interviewFeedbackBlocker(). Only an authorised override passes it.
 *
 * After the first interview the recruiter decides which rounds are still needed (owner, 2026-12-19):
 * the second and the final round may each be left out, and a round may be added before the final.
 * A round once chosen (`awaited_round`) must be held, with feedback, before the candidate moves on.
 * Rounds are booked in turn, and the Final may follow any of them (owner, 2026-12-22): see roundsOnOffer().
 *
 * Nobody enters the interview stages before the candidate's information form is received (owner,
 * 2026-12-19): see informationFormBlocker(). It is asked for once, ahead of the first interview, and not
 * even an override passes it.
 *
 * The offer stages follow the offer (owner, 2026-12-19): OfferService sets them when the offer is raised,
 * released and accepted, nobody sets them by hand, and nobody goes past them without an accepted offer: see
 * waitsForOffer(). Not even an override passes it; an answer given on paper is recorded on the offer.
 *
 * So do the stages after it (owner, 2026-12-26): they follow the joining, step by step (JoiningSteps), and only
 * CandidateJoiningService sets them: see waitsForJoining(). Not even an override passes it.
 *
 * Nobody moves ahead, and nobody becomes Selected by any path, on an interview rating below the pass mark
 * (InterviewRatingService). An override does not lift this by itself: someone with pipeline.override first allows the
 * candidate to go ahead, with a written reason (owner, 2026-12-20), see allowLowRating().
 *
 * Nobody becomes Selected, by any path, when every opening of the requisition is already taken by another candidate
 * (owner, 2026-12-20): see RequisitionOpenings. An override does not pass it.
 */
class StageTransitionService
{
    public function __construct(
        private readonly PipelineTemplateService $pipelines,
        private readonly StageConfigurationService $stageConfiguration,
        private readonly InformationFormGate $informationForms,
        private readonly InterviewRatingService $interviewRatings,
        private readonly RequisitionOpenings $openings,
        private readonly SalaryApprovals $salaryApprovals,
    ) {}

    /**
     * Move an application forward to a later pipeline stage. Backward moves are rejected — the
     * canonical stage order (CandidateStage::order()) exists precisely so funnel/conversion
     * analytics stay well-defined; correcting a mistaken stage is an explicit admin action, not a
     * silent regression through this method.
     */
    public function transitionTo(CandidateApplication $application, CandidateStage $stage, ?Employee $actor = null, ?string $remarks = null): CandidateApplication
    {
        return $this->locked($application, function () use ($application, $stage, $actor, $remarks): CandidateApplication {
            if ($application->status !== ApplicationStatus::Active) {
                throw new DomainException("Cannot change the stage of an application that is not active (current status: {$application->status->label()}).");
            }

            if ($stage->order() < $application->current_stage->order()) {
                throw new DomainException("Cannot move an application backward from {$application->current_stage->label()} to {$stage->label()}.");
            }

            if ($stage->order() >= CandidateStage::Selected->order()) {
                $this->guardInterviewRating($application, $stage);
            }

            $this->guardOpening($application, $stage);

            $pipelineStage = $this->pipelineStageFor($application, $stage);

            return $this->writeMove($application, $stage, $pipelineStage, $actor, $remarks, false);
        }, $stage);
    }

    /**
     * Phase 8.3: a user-, Copilot- or automation-initiated move to a canonical stage. On a
     * requisition with a configured pipeline the move goes through moveToStage(), so the
     * pipeline's rules (allowed transitions, non-skippable and terminal stages, required remarks)
     * apply exactly as on the configured board; a legacy application without a pipeline keeps the
     * canonical forward-only rule. transitionTo() stays reserved for domain services recording a
     * fact that already happened (an interview scheduled, an offer released, a joining).
     */
    public function advance(CandidateApplication $application, CandidateStage $stage, ?Employee $actor = null, ?string $remarks = null): CandidateApplication
    {
        return $this->locked($application, function () use ($application, $stage, $actor, $remarks): CandidateApplication {
            if ($application->current_stage === $stage) {
                throw new DomainException("The application is already at {$stage->label()}.");
            }

            if ($this->currentPipeline($application)->isEmpty()) {
                $next = $this->allowedNextCanonicalStages($application);

                if (! $next->contains($stage)) {
                    throw new DomainException($next->isEmpty()
                        ? "The application is already at the last stage ({$application->current_stage->label()})."
                        : "Candidates move one stage at a time. The next stage after {$application->current_stage->label()} is {$next->map(fn (CandidateStage $choice): string => $choice->label())->implode(' or ')}.");
                }

                $this->ensureInformationForm($application, $stage);
                $this->ensureInterviewFeedback($application);

                if ($application->status === ApplicationStatus::Active) {
                    $this->guardInterviewRating($application, $stage);
                }

                $this->ensureOfferAnswered($application, $stage);
                $this->ensureJoiningDone($application, $stage);

                $round = $this->roundToHoldAt($application, $stage);

                return $this->awaitRound($this->transitionTo($application, $stage, $actor, $remarks), $round);
            }

            $target = $this->pipelineStageFor($application, $stage);

            if ($target === null) {
                throw new DomainException("This requisition's pipeline has no stage for {$stage->label()}.");
            }

            return $this->moveToStage($application, $target, $actor, $remarks);
        }, $stage);
    }

    /**
     * Move an application to a configured stage of its requisition's pipeline, enforcing that
     * pipeline's transition rules unless $override is set by an authorised actor.
     */
    public function moveToStage(CandidateApplication $application, RequisitionPipelineStage $target, ?Employee $actor = null, ?string $remarks = null, bool $override = false): CandidateApplication
    {
        return $this->locked($application, function () use ($application, $target, $actor, $remarks, $override): CandidateApplication {
            if ($application->status !== ApplicationStatus::Active) {
                throw new DomainException("Cannot change the stage of an application that is not active (current status: {$application->status->label()}).");
            }

            if ($target->requisition_id !== $application->requisition_id || $target->superseded_at !== null) {
                throw new DomainException("\"{$target->name}\" is not a stage of this application's current pipeline.");
            }

            if ($target->milestone->order() < $application->current_stage->order()) {
                throw new DomainException("Cannot move an application backward from {$application->current_stage->label()} to {$target->name}.");
            }

            $current = $application->pipelineStage;

            if ($current !== null && $current->is($target)) {
                throw new DomainException("The application is already at \"{$target->name}\".");
            }

            $this->ensureInformationForm($application, $target->milestone);
            $this->ensureOfferAnswered($application, $target->milestone);
            $this->ensureJoiningDone($application, $target->milestone);

            if ($override) {
                if (! $this->canOverride($actor)) {
                    throw new DomainException('You are not allowed to override pipeline transition rules.');
                }

                if (blank($remarks)) {
                    throw new DomainException('A reason is required to override pipeline transition rules.');
                }
            } else {
                $this->guardConfiguredMove($application, $current, $target, $remarks);
            }

            $this->guardInterviewRating($application, $target->milestone);
            $this->guardOpening($application, $target->milestone);

            $round = $target->isInterviewRound() ? $this->roundToHoldAt($application, $target->milestone) : null;

            return $this->awaitRound($this->writeMove($application, $target->milestone, $target, $actor, $remarks, $override), $round);
        }, $target->milestone);
    }

    /**
     * Asks for one more interview round before the final one. The stage stays as it is, since no
     * stage stands for the extra round, and the candidate waits there until the round was held.
     */
    public function addInterviewRound(CandidateApplication $application, ?Employee $actor = null, ?string $remarks = null): CandidateApplication
    {
        return $this->locked($application, function () use ($application, $actor, $remarks): CandidateApplication {
            if ($application->status !== ApplicationStatus::Active) {
                throw new DomainException("Cannot add an interview round to an application that is not active (current status: {$application->status->label()}).");
            }

            $this->ensureInterviewFeedback($application);
            $this->guardInterviewRating($application, $application->current_stage);

            $round = $this->extraRoundOnOffer($application)
                ?? throw new DomainException("No further interview round can be added at {$application->current_stage->label()}.");

            $application->stageHistory()->create([
                'previous_stage' => $application->current_stage,
                'new_stage' => $application->current_stage,
                'event' => StageHistoryEvent::InterviewRoundAdded,
                'previous_pipeline_stage_id' => $application->pipeline_stage_id,
                'new_pipeline_stage_id' => $application->pipeline_stage_id,
                'changed_by' => $actor?->id,
                'remarks' => $round->label().' round'.(filled($remarks) ? ': '.$remarks : ''),
            ]);

            return $this->awaitRound($application, $round);
        });
    }

    /**
     * The permission of an authorised person, with their reason, to go ahead on the ratings given so far although they
     * are below the pass mark. The stage stays as it is; from here on every normal step is open again.
     */
    public function allowLowRating(CandidateApplication $application, ?Employee $actor, string $reason): CandidateApplication
    {
        $reason = trim($reason);

        return $this->locked($application, function () use ($application, $actor, $reason): CandidateApplication {
            if (! $this->canOverride($actor)) {
                throw new DomainException('You are not allowed to let a candidate go ahead on a low rating.');
            }

            if ($reason === '') {
                throw new DomainException('A reason is required to let a candidate go ahead on a low rating.');
            }

            if ($this->interviewRatings->awaitingPermission($application) === null) {
                throw new DomainException('This candidate does not need permission: no interview rating is holding them back.');
            }

            $summary = $this->interviewRatings->summary($application);

            $application->stageHistory()->create([
                'previous_stage' => $application->current_stage,
                'new_stage' => $application->current_stage,
                'event' => StageHistoryEvent::LowRatingAllowed,
                'previous_pipeline_stage_id' => $application->pipeline_stage_id,
                'new_pipeline_stage_id' => $application->pipeline_stage_id,
                'changed_by' => $actor->id,
                'remarks' => $reason,
                'is_override' => true,
            ]);
            AuditLog::record($application, 'low_rating_allowed', null, ['rating_percent' => $summary->percent(), 'pass_percent' => $summary->passPercent], $reason);

            return $application;
        });
    }

    /**
     * Records that an interview round was completed (InterviewService::complete()): the application
     * moves up to the stage that round stands for. A round chosen beforehand belongs to the stage the
     * candidate already waits at, and a round completed late never moves anyone back.
     */
    public function recordRoundHeld(CandidateApplication $application, int $roundNumber, ?Employee $actor = null): CandidateApplication
    {
        return $this->locked($application, function () use ($application, $roundNumber, $actor): CandidateApplication {
            if ($application->status !== ApplicationStatus::Active) {
                throw new DomainException("Cannot change the stage of an application that is not active (current status: {$application->status->label()}).");
            }

            $awaited = $application->awaited_round;
            $stage = InterviewRoundNumber::stageFor($roundNumber);

            // Staying at the stage writes no history: a second entry would restart its age and SLA.
            if ($awaited === null && $stage->order() > $application->current_stage->order()) {
                $this->transitionTo($application, $stage, $actor);
            }

            return $this->awaitRound($application, $awaited?->covers($roundNumber) ? null : $awaited);
        });
    }

    /**
     * Why this application waits for the candidate's information form before it can move on, or null when it does not:
     * the form is here, the next stage comes before the interviews, or an interview was already scheduled.
     */
    public function informationFormBlocker(CandidateApplication $application): ?string
    {
        $next = $this->nextMilestones($application);

        return $next->isNotEmpty() && $next->every(fn (CandidateStage $stage): bool => $stage->needsInformationForm())
            ? $this->informationForms->blocker($application)
            : null;
    }

    /**
     * @throws DomainException when moving to $target has to wait for the candidate's information form
     */
    public function ensureInformationForm(CandidateApplication $application, CandidateStage $target): void
    {
        if ($target->needsInformationForm()) {
            $this->informationForms->ensureNotMissing($application);
        }
    }

    /**
     * Why a person cannot move this application on from its interview stage yet, or null when they
     * can: every interview that was not cancelled or missed needs its feedback, the round chosen for
     * the candidate must have been held, and so must at least one interview. A completed interview counts as it is — completing one already requires
     * feedback (InterviewService::complete()), and none can be added to it afterwards. Names nobody:
     * the Copilot passes a refusal on to the AI provider.
     */
    public function interviewFeedbackBlocker(CandidateApplication $application): ?string
    {
        if (! $application->current_stage->isInterviewStage()) {
            return null;
        }

        $waiting = $this->interviewAwaitingFeedback($application);

        if ($waiting !== null) {
            return "Interview round {$waiting->round_number} on {$waiting->scheduled_at->format('d M Y, h:i A')} has no feedback yet. The candidate can go to the next stage once it is in.";
        }

        $unbooked = $this->roundToBook($application);

        if ($unbooked !== null) {
            return "The {$unbooked->label()} round was chosen for this candidate and has not been held yet. Schedule the interview and submit its feedback before moving the candidate to the next stage.";
        }

        return $this->interviewsThatCount($application)->exists()
            ? null
            : 'No interview has been held for this candidate yet. Schedule the interview and submit its feedback before moving the candidate to the next stage.';
    }

    /**
     * The earliest round still without feedback.
     */
    public function interviewAwaitingFeedback(CandidateApplication $application): ?Interview
    {
        return $this->interviewsThatCount($application)
            ->where('status', '!=', InterviewStatus::Completed)
            ->whereDoesntHave('feedback')
            ->with('interviewer')
            ->orderBy('round_number')
            ->orderBy('scheduled_at')
            ->first();
    }

    /**
     * @throws DomainException when the application's interview still needs its feedback
     */
    public function ensureInterviewFeedback(CandidateApplication $application): void
    {
        $blocker = $this->interviewFeedbackBlocker($application);

        if ($blocker !== null) {
            throw new DomainException($blocker);
        }
    }

    /**
     * Whether $target is a later stage only the offer itself leads to: an offer stage, or one after them while no
     * offer was accepted. A further stage of the same milestone claims nothing new, so it stays open.
     */
    public function waitsForOffer(CandidateApplication $application, CandidateStage $target): bool
    {
        return $target->order() > $application->current_stage->order()
            && $target->order() >= CandidateStage::OfferInitiated->order()
            && $application->current_stage->order() < CandidateStage::OfferAccepted->order();
    }

    /**
     * Why this application waits for its offer before it can move on, or null when it does not. Names nobody: the
     * Copilot passes a refusal on to the AI provider.
     */
    public function offerStageBlocker(CandidateApplication $application): ?string
    {
        $next = $this->nextMilestones($application);

        return $next->isNotEmpty() && $next->every(fn (CandidateStage $stage): bool => $this->waitsForOffer($application, $stage))
            ? $this->offerReason($application)
            : null;
    }

    /**
     * @throws DomainException when moving to $target has to wait for the offer
     */
    public function ensureOfferAnswered(CandidateApplication $application, CandidateStage $target): void
    {
        if ($this->waitsForOffer($application, $target)) {
            throw new DomainException($this->offerReason($application));
        }
    }

    /**
     * Puts an application back to the stage its joining record has really reached. Until 2026-12-26 the stages after an
     * accepted offer could be set by hand, so an application could say "Documents Completed" while nobody was marked as
     * joined; every step of the joining was then refused as a move backward. The joining record is what counts. It is a
     * correction, not a move: recorded as StageCorrected, which no metric counts, and announced to nobody. Called by
     * CandidateJoiningService before each change of a joining, and by joinings:align for all of them.
     *
     * @return bool whether the stage was ahead of the joining
     */
    public function putBackToJoining(CandidateJoining $joining, ?Employee $actor = null): bool
    {
        $application = $joining->candidateApplication;
        $reached = match ($joining->status) {
            JoiningStatus::Expected => CandidateStage::OfferAccepted,
            JoiningStatus::Confirmed => CandidateStage::JoiningConfirmed,
            default => null,
        };

        if ($application === null || $reached === null) {
            return false;
        }

        return DB::transaction(function () use ($application, $reached, $actor): bool {
            RowLock::fresh($application);

            if ($application->status !== ApplicationStatus::Active || $application->current_stage->order() <= $reached->order()) {
                return false;
            }

            $previousStage = $application->current_stage;
            $previousPipelineStageId = $application->pipeline_stage_id;
            $pipelineStageId = $this->pipelines->stageForMilestone($this->currentPipeline($application), $reached)->id ?? $previousPipelineStageId;

            LifecycleGuard::allow(fn () => $application->forceFill(['current_stage' => $reached, 'pipeline_stage_id' => $pipelineStageId])->save());
            $application->unsetRelation('pipelineStage');
            $application->stageHistory()->create([
                'previous_stage' => $previousStage,
                'new_stage' => $reached,
                'event' => StageHistoryEvent::StageCorrected,
                'previous_pipeline_stage_id' => $previousPipelineStageId,
                'new_pipeline_stage_id' => $pipelineStageId,
                'changed_by' => $actor?->id,
                'remarks' => "The stage had been set ahead of the joining, which is only at {$reached->label()}.",
            ]);

            return true;
        });
    }

    /**
     * Whether $target is a later stage only the joining leads to: confirmed, joined, documents and onboarding completed. A
     * further stage of the same milestone claims nothing new, so it stays open.
     */
    public function waitsForJoining(CandidateApplication $application, CandidateStage $target): bool
    {
        return $target->order() > $application->current_stage->order()
            && $target->order() >= CandidateStage::JoiningConfirmed->order();
    }

    /**
     * The step of the joining this application waits for before its stage changes, or null when it waits for none.
     */
    public function joiningStep(CandidateApplication $application): ?JoiningStep
    {
        return $this->onlyFollowsJoining($application) ? app(JoiningSteps::class)->next($application) : null;
    }

    /**
     * Whether only the joining could move this application on, and it has no step left: HumIQ has the person.
     */
    public function isFinishedWithJoining(CandidateApplication $application): bool
    {
        return $this->onlyFollowsJoining($application) && app(JoiningSteps::class)->next($application) === null;
    }

    private function onlyFollowsJoining(CandidateApplication $application): bool
    {
        if ($application->current_stage->order() < CandidateStage::OfferAccepted->order()) {
            return false;
        }

        $next = $this->nextMilestones($application);

        return $next->isNotEmpty() && $next->every(fn (CandidateStage $stage): bool => $this->waitsForJoining($application, $stage));
    }

    /**
     * @throws DomainException when moving to $target has to wait for a step of the joining
     */
    public function ensureJoiningDone(CandidateApplication $application, CandidateStage $target): void
    {
        if (! $this->waitsForJoining($application, $target)) {
            return;
        }

        // Asked for here, as the joining services lead back to this one.
        $steps = app(JoiningSteps::class);
        $step = $steps->next($application);

        throw new DomainException('The stages after an accepted offer follow the joining, nobody sets them by hand.'.($step !== null ? ' '.$steps->describe($application, $step) : ''));
    }

    private function offerReason(CandidateApplication $application): string
    {
        $offer = $application->offers()->latest('id')->first();

        return 'The offer stages follow the offer, nobody sets them by hand. '.match ($offer?->status) {
            OfferStatus::Draft, OfferStatus::Initiated => match (true) {
                $offer->latestSalaryApproval()?->status === SalaryApprovalStatus::Pending => "The salary of offer {$offer->offer_code} is waiting for approval. The offer can go to the candidate after that.",
                $offer->latestSalaryApproval()?->status === SalaryApprovalStatus::Approved => "The salary of offer {$offer->offer_code} is approved. Releasing the offer sends it to the candidate.",
                $this->salaryApprovals->areNeeded() => "The salary of offer {$offer->offer_code} has to be approved first. Send it for approval from the offer.",
                $offer->status === OfferStatus::Draft => "Offer {$offer->offer_code} is still a draft: change its status to Initiated, then release it.",
                default => "Offer {$offer->offer_code} is not released yet. Releasing it sends it to the candidate.",
            },
            OfferStatus::Released => "Offer {$offer->offer_code} is waiting for the candidate's answer. The stage changes as soon as they accept.",
            OfferStatus::Rejected => 'The candidate declined the last offer. Raise a new one to go on.',
            OfferStatus::Expired, OfferStatus::Withdrawn => "The last offer is {$offer->status->label()}. Raise a new one to go on.",
            default => $application->current_stage->order() < CandidateStage::Selected->order()
                ? 'Use "Select Candidate" on the interview first (or add a Selected stage to this pipeline), then raise the offer.'
                : 'Raise the offer to go on.',
        };
    }

    /**
     * The milestones this application can go to next without an override.
     *
     * @return Collection<int, CandidateStage>
     */
    private function nextMilestones(CandidateApplication $application): Collection
    {
        return $application->pipeline_stage_id !== null
            ? $this->allowedNextStages($application)->toBase()->map(fn (RequisitionPipelineStage $stage): CandidateStage => $stage->milestone)
            : collect([$this->nextCanonicalStage($application)])->filter();
    }

    /**
     * The round chosen for the candidate as long as no interview is booked for it. One that was
     * cancelled or missed leaves the round open.
     */
    public function roundToBook(CandidateApplication $application): ?InterviewRoundNumber
    {
        $awaited = $application->awaited_round;

        return $awaited === null || $this->hasRound($application, $awaited) ? null : $awaited;
    }

    /**
     * The rounds an interview can be booked for now (owner, 2026-12-22): the First round first, then the next round in turn
     * or the Final. So the Final may follow the First, Second or Third round, but no round is jumped over: no Fourth right
     * after the First. An earlier round may be held again. Cancelled and missed interviews do not count.
     *
     * @return list<InterviewRoundNumber>
     */
    public function roundsOnOffer(CandidateApplication $application): array
    {
        $held = $this->heldRounds($application);
        $lastBeforeFinal = (int) $held->reject(fn (int $round): bool => $round === InterviewRoundNumber::Final->value)->max();

        return array_values(array_filter(
            InterviewRoundNumber::cases(),
            fn (InterviewRoundNumber $round): bool => $round === InterviewRoundNumber::Final
                ? $held->isNotEmpty()
                : $round->value <= $lastBeforeFinal + 1,
        ));
    }

    /**
     * Why an interview cannot be booked for this round now, or null. Names nobody: the Copilot passes it to the AI provider.
     */
    public function roundBlocker(CandidateApplication $application, int $roundNumber): ?string
    {
        $onOffer = $this->roundsOnOffer($application);
        $round = InterviewRoundNumber::tryFrom($roundNumber);

        if ($round !== null && in_array($round, $onOffer, true)) {
            return null;
        }

        $choices = collect($onOffer)->map(fn (InterviewRoundNumber $choice): string => $choice->label())->join(', ', ' or ');

        return match (true) {
            $round === null => "There is no interview round {$roundNumber}. Choose the {$choices} round.",
            $onOffer === [InterviewRoundNumber::First] => 'A candidate\'s first interview is the First round. The Final round can follow it.',
            default => "The {$round->label()} round cannot be booked yet: the rounds are held in turn, and the Final round can follow any of them. Choose the {$choices} round.",
        };
    }

    /**
     * The round a new interview is when nobody says which: the one chosen for the candidate, else the one after the last
     * round held or booked (the Final after the Fourth), or the Final again once it was held.
     */
    public function nextRound(CandidateApplication $application): InterviewRoundNumber
    {
        $chosen = $this->roundToBook($application);

        if ($chosen !== null) {
            return $chosen;
        }

        $held = $this->heldRounds($application);

        return $held->contains(InterviewRoundNumber::Final->value)
            ? InterviewRoundNumber::Final
            : InterviewRoundNumber::tryFrom((int) $held->max() + 1) ?? InterviewRoundNumber::Final;
    }

    /**
     * The extra round that can be asked for before the final one, or null. Not while a stage ahead
     * stands for such a round: choosing that stage is how it is asked for.
     */
    public function extraRoundOnOffer(CandidateApplication $application): ?InterviewRoundNumber
    {
        $current = $application->current_stage;

        if (! $current->isInterviewStage() || $current === CandidateStage::FinalInterview) {
            return null;
        }

        $rounds = $application->pipeline_stage_id === null
            ? $this->allowedNextCanonicalStages($application)
            : $this->allowedNextStages($application)
                ->filter(fn (RequisitionPipelineStage $stage): bool => $stage->isInterviewRound())
                ->map(fn (RequisitionPipelineStage $stage): CandidateStage => $stage->milestone);

        return $rounds->contains(fn (CandidateStage $stage): bool => $stage->isInterviewStage() && $stage !== CandidateStage::FinalInterview)
            ? null
            : $this->nextRoundBeforeFinal($application);
    }

    /**
     * The canonical stages an application without a configured pipeline may move to next: the
     * immediate next one, and after an interview also what follows the rounds that may be left out.
     *
     * @return Collection<int, CandidateStage>
     */
    public function allowedNextCanonicalStages(CandidateApplication $application): Collection
    {
        $current = $application->current_stage;

        return $this->throughOptionalRounds(
            collect(CandidateStage::cases())->slice($current->order() + 1)->values(),
            fn (CandidateStage $stage): bool => $stage->isFurtherRoundAfter($current),
        );
    }

    /**
     * The canonical stage right after the application's current one (legacy applications without
     * a configured pipeline), or null at the last stage.
     */
    public function nextCanonicalStage(CandidateApplication $application): ?CandidateStage
    {
        return CandidateStage::cases()[$application->current_stage->order() + 1] ?? null;
    }

    /**
     * The configured stages an application may move to next without an override: the immediate next
     * stage of its pipeline (one stage at a time), or the stages its current stage explicitly lists.
     * After an interview the further rounds may be left out, so the stages up to and including the
     * first one that is not such a round are offered; a round marked as required is not passed.
     * For a legacy application with no pipeline stage it is the first stage at or beyond its milestone.
     *
     * @return Collection<int, RequisitionPipelineStage>
     */
    public function allowedNextStages(CandidateApplication $application): Collection
    {
        $pipeline = $this->currentPipeline($application);
        $current = $application->pipelineStage;
        $milestoneOrder = $application->current_stage->order();

        $forward = $pipeline->filter(fn (RequisitionPipelineStage $stage) => $stage->milestone->order() >= $milestoneOrder
            && ($current === null || $stage->sort_order > $current->sort_order));

        if ($current?->is_terminal) {
            return collect();
        }

        $explicit = $current?->allowedNextCodes();

        if ($explicit !== null) {
            return $forward->filter(fn (RequisitionPipelineStage $stage) => in_array($stage->code, $explicit, true))->values();
        }

        // Default rule: the immediate next stage only — no stage but a further interview round is skipped.
        return $this->throughOptionalRounds(
            $forward->values(),
            fn (RequisitionPipelineStage $stage): bool => $stage->is_skippable && $stage->isInterviewRound()
                && $stage->milestone->isFurtherRoundAfter($application->current_stage),
        );
    }

    /**
     * Why the interview rating keeps the application from its next stage, or null. Where several stages can be chosen
     * the nearest one decides, as it asks for the least.
     */
    public function nextStageRatingBlocker(CandidateApplication $application): ?string
    {
        $next = $this->nextMilestones($application)->first();

        return $next !== null ? $this->interviewRatings->stageBlocker($application, $next) : null;
    }

    /**
     * Why nobody else can be selected for this requisition now, or null. Where several stages can be chosen the move is
     * held up only when each of them is past the interviews.
     */
    public function openingBlocker(CandidateApplication $application): ?string
    {
        $next = $this->nextMilestones($application);

        return ! $application->current_stage->takesOpening() && $next->isNotEmpty() && $next->every(fn (CandidateStage $stage): bool => $stage->takesOpening())
            ? $this->openings->blocker($application, OpeningStep::Selected)
            : null;
    }

    /**
     * Every later stage an override may reach (forward-only on the canonical milestone order, never past an offer that is
     * not accepted, and never to a stage the joining leads to).
     *
     * @return Collection<int, RequisitionPipelineStage>
     */
    public function overridableStages(CandidateApplication $application): Collection
    {
        $current = $application->pipelineStage;

        return $this->currentPipeline($application)
            ->filter(fn (RequisitionPipelineStage $stage) => $stage->milestone->order() >= $application->current_stage->order()
                && ($current === null || ! $stage->is($current))
                && ! $this->waitsForOffer($application, $stage->milestone)
                && ! $this->waitsForJoining($application, $stage->milestone))
            ->values();
    }

    /**
     * Reject an application out of the pipeline. The stage is left as-is (it records where the
     * rejection happened) — only `status` and `rejection_reason_id` change.
     */
    public function reject(CandidateApplication $application, RecruitmentRejectionReason $reason, ?Employee $actor = null, ?string $remarks = null): CandidateApplication
    {
        return $this->setTerminalStatus($application, ApplicationStatus::Rejected, 'rejection_reason_id', $reason, $actor, $remarks);
    }

    /**
     * Mark a candidate as a dropout (e.g. withdrew, did not join). Distinct from rejection: the
     * candidate walked away rather than being screened out.
     */
    public function dropout(CandidateApplication $application, RecruitmentRejectionReason $reason, ?Employee $actor = null, ?string $remarks = null): CandidateApplication
    {
        return $this->setTerminalStatus($application, ApplicationStatus::Dropout, 'dropout_reason_id', $reason, $actor, $remarks);
    }

    /**
     * Park an active application without rejecting it (e.g. requisition paused, candidate asked
     * to wait). Remarks are mandatory since there is no reason list for holds — they are the only
     * record of why the application was parked. Like reject/dropout, the stage is left as-is.
     */
    public function hold(CandidateApplication $application, ?Employee $actor, string $remarks): CandidateApplication
    {
        return $this->locked($application, function () use ($application, $actor, $remarks): CandidateApplication {
            if ($application->status !== ApplicationStatus::Active) {
                throw new DomainException("Only an active application can be put on hold (current status: {$application->status->label()}).");
            }

            if (blank($remarks)) {
                throw new DomainException('Remarks are required to put an application on hold.');
            }

            return $this->writeStatus($application, ApplicationStatus::OnHold, [], $actor, ApplicationStatus::OnHold->label().': '.$remarks);
        });
    }

    /**
     * Reactivate a previously rejected/dropped-out/held application, clearing whichever reason
     * corresponds to the status it is leaving (a hold has no reason to clear).
     */
    public function reactivate(CandidateApplication $application, ?Employee $actor = null, ?string $remarks = null): CandidateApplication
    {
        return $this->locked($application, function () use ($application, $actor, $remarks): CandidateApplication {
            $previousStatus = $application->status;

            if ($previousStatus === ApplicationStatus::Active) {
                throw new DomainException('Application is already active.');
            }

            if ($application->current_stage->takesOpening()) {
                $this->openings->ensurePlace($application, OpeningStep::Selected);
            }

            $attributes = match ($previousStatus) {
                ApplicationStatus::Rejected => ['rejection_reason_id' => null],
                ApplicationStatus::Dropout => ['dropout_reason_id' => null],
                default => [],
            };

            return $this->writeStatus($application, ApplicationStatus::Active, $attributes, $actor, filled($remarks) ? $remarks : "Reactivated from {$previousStatus->label()}");
        }, $application->current_stage);
    }

    private function setTerminalStatus(
        CandidateApplication $application,
        ApplicationStatus $status,
        string $reasonColumn,
        RecruitmentRejectionReason $reason,
        ?Employee $actor,
        ?string $remarks,
    ): CandidateApplication {
        return $this->locked($application, function () use ($application, $status, $reasonColumn, $reason, $actor, $remarks): CandidateApplication {
            if ($application->status !== ApplicationStatus::Active) {
                throw new DomainException("Application is already {$application->status->label()}.");
            }

            if (! $reason->isSelectable()) {
                throw new DomainException("The reason \"{$reason->name}\" is no longer active and cannot be used.");
            }

            $pipelineStage = $application->pipelineStage;

            if ($pipelineStage !== null) {
                $allowed = $status === ApplicationStatus::Rejected ? $pipelineStage->allows_rejection : $pipelineStage->allows_dropout;

                if (! $allowed) {
                    throw new DomainException("The stage \"{$pipelineStage->name}\" does not allow marking an application as {$status->label()}.");
                }
            }

            // Phase 8.3: the closure and its cascade (open interviews, offers, joining) are one fact.
            return DB::transaction(function () use ($application, $status, $reasonColumn, $reason, $actor, $remarks): CandidateApplication {
                $this->writeStatus($application, $status, [$reasonColumn => $reason->id], $actor, $remarks ?? $status->label().': '.$reason->name);

                app(ApplicationClosureCascade::class)->close($application, $status, $reason, $actor);

                return $application;
            });
        });
    }

    /**
     * Phase 8.9 (P89-DQ-005): every move and status change runs in one transaction that first locks
     * the application and refreshes it from the locking read (RowLock), then validates on that latest
     * committed state — two concurrent moves (pipeline drag, a table action, an AI or automation
     * action) can no longer both pass, move a card backwards, or reject an application twice.
     * Re-entrant: domain services already holding the lock call in from inside their transaction.
     *
     * A change that takes up an opening locks the requisition before the application (RequisitionOpenings).
     *
     * @param  Closure(): CandidateApplication  $change
     * @param  CandidateStage|null  $target  the stage the application is going to hold
     */
    private function locked(CandidateApplication $application, Closure $change, ?CandidateStage $target = null): CandidateApplication
    {
        return DB::transaction(function () use ($application, $change, $target): CandidateApplication {
            if ($target?->takesOpening() && (! $application->current_stage->takesOpening() || $application->status !== ApplicationStatus::Active)) {
                $this->openings->lock($application->requisition_id);
            }

            RowLock::fresh($application);

            return $change();
        });
    }

    private function guardInterviewRating(CandidateApplication $application, CandidateStage $stage): void
    {
        $blocker = $this->interviewRatings->stageBlocker($application, $stage);

        if ($blocker !== null) {
            throw new DomainException($blocker);
        }
    }

    private function guardOpening(CandidateApplication $application, CandidateStage $stage): void
    {
        if ($stage->takesOpening() && ! $application->current_stage->takesOpening()) {
            $this->openings->ensurePlace($application, OpeningStep::Selected);
        }
    }

    private function guardConfiguredMove(CandidateApplication $application, ?RequisitionPipelineStage $current, RequisitionPipelineStage $target, ?string $remarks): void
    {
        if ($current?->is_terminal) {
            throw new DomainException("\"{$current->name}\" is a terminal stage; the application cannot move on from it.");
        }

        $allowed = $this->allowedNextStages($application);

        if (! $allowed->contains(fn (RequisitionPipelineStage $stage) => $stage->is($target))) {
            $from = $current?->name ?? $application->current_stage->label();
            $next = $allowed->map(fn (RequisitionPipelineStage $stage): string => "\"{$stage->name}\"")->implode(' or ');

            throw new DomainException("Moving from \"{$from}\" to \"{$target->name}\" is not an allowed transition in this pipeline. Candidates move one stage at a time".($next !== '' ? "; the next stage is {$next}." : '.'));
        }

        $this->ensureInterviewFeedback($application);

        if (blank($remarks) && ($target->requires(StageRequirement::Remarks) || ($current?->transitionRequiresRemarks($target) ?? false))) {
            throw new DomainException("Remarks are required to move to \"{$target->name}\".");
        }

        $unmet = $this->stageConfiguration->unmetRequirements($application, $target, $remarks);

        if ($unmet !== []) {
            $labels = implode(', ', array_map(fn (StageRequirement $r) => $r->label(), $unmet));

            throw new DomainException("\"{$target->name}\" requires: {$labels}.");
        }
    }

    private function writeMove(
        CandidateApplication $application,
        CandidateStage $stage,
        ?RequisitionPipelineStage $pipelineStage,
        ?Employee $actor,
        ?string $remarks,
        bool $override,
    ): CandidateApplication {
        $previousStage = $application->current_stage;
        $previousPipelineStageId = $application->pipeline_stage_id;
        $newPipelineStageId = $pipelineStage?->id ?? $previousPipelineStageId;

        DB::transaction(fn () => LifecycleGuard::allow(function () use ($application, $stage, $previousStage, $previousPipelineStageId, $newPipelineStageId, $actor, $remarks, $override): void {
            $application->forceFill([
                'current_stage' => $stage,
                'pipeline_stage_id' => $newPipelineStageId,
                'last_activity_at' => now(),
            ])->save();

            $application->stageHistory()->create([
                'previous_stage' => $previousStage,
                'new_stage' => $stage,
                'event' => StageHistoryEvent::StageEntered,
                'previous_pipeline_stage_id' => $previousPipelineStageId,
                'new_pipeline_stage_id' => $newPipelineStageId,
                'changed_by' => $actor?->id,
                'remarks' => $remarks,
                'is_override' => $override,
            ]);

            if ($override) {
                AuditLog::record(
                    $application,
                    'stage_override',
                    ['current_stage' => $previousStage->value, 'pipeline_stage_id' => $previousPipelineStageId],
                    ['current_stage' => $stage->value, 'pipeline_stage_id' => $newPipelineStageId, 'reason' => $remarks],
                );
            }
        }));

        $application->unsetRelation('pipelineStage');

        if ($stage->takesOpening() && ! $previousStage->takesOpening()) {
            $this->openings->announceTaken($application, $actor);
        }

        CandidateStageChanged::dispatch(
            $application, $previousStage, $stage, $application->status, $application->status,
            $previousPipelineStageId, $newPipelineStageId, $actor, $remarks, $override,
        );

        return $application;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function writeStatus(CandidateApplication $application, ApplicationStatus $status, array $attributes, ?Employee $actor, string $remarks): CandidateApplication
    {
        $previousStatus = $application->status;
        $heldOpening = $application->current_stage->takesOpening() && $this->openings->holds($application);

        DB::transaction(fn () => LifecycleGuard::allow(function () use ($application, $status, $attributes, $actor, $remarks): void {
            $application->forceFill([
                ...$attributes,
                'status' => $status,
                'last_activity_at' => now(),
            ])->save();

            $application->stageHistory()->create([
                'previous_stage' => $application->current_stage,
                'new_stage' => $application->current_stage,
                'event' => StageHistoryEvent::forStatus($status),
                'previous_pipeline_stage_id' => $application->pipeline_stage_id,
                'new_pipeline_stage_id' => $application->pipeline_stage_id,
                'changed_by' => $actor?->id,
                'remarks' => $remarks,
            ]);
        }));

        if ($application->current_stage->takesOpening() && $heldOpening !== $this->openings->holds($application)) {
            $heldOpening
                ? $this->openings->announceFreed($application->requisition_id, $application, $actor)
                : $this->openings->announceTaken($application, $actor);
        }

        CandidateStageChanged::dispatch(
            $application, $application->current_stage, $application->current_stage, $previousStatus, $status,
            $application->pipeline_stage_id, $application->pipeline_stage_id, $actor, $remarks,
        );

        return $application;
    }

    /**
     * The configured stage matching a canonical milestone move, or null when the requisition has
     * no configured pipeline (legacy behaviour: only current_stage changes).
     */
    private function pipelineStageFor(CandidateApplication $application, CandidateStage $stage): ?RequisitionPipelineStage
    {
        $pipeline = $this->currentPipeline($application);

        if ($pipeline->isEmpty()) {
            return null;
        }

        $current = $application->pipelineStage;

        if ($current !== null && $current->milestone === $stage) {
            return $current;
        }

        return $this->pipelines->stageForMilestone($pipeline, $stage, $current?->superseded_at === null ? $current : null);
    }

    /**
     * @return Collection<int, RequisitionPipelineStage>
     */
    private function currentPipeline(CandidateApplication $application): Collection
    {
        return RequisitionPipelineStage::query()
            ->where('requisition_id', $application->requisition_id)
            ->current()
            ->get();
    }

    /**
     * The application's interviews, leaving out those that never took place.
     *
     * @return HasMany<Interview, CandidateApplication>
     */
    private function interviewsThatCount(CandidateApplication $application): HasMany
    {
        return $application->interviews()->whereNotIn('status', [InterviewStatus::Cancelled, InterviewStatus::NoShow]);
    }

    /**
     * The first of the later stages, and as long as that is a round that may be left out, also the
     * one after it.
     *
     * @template TStage
     *
     * @param  Collection<int, TStage>  $later
     * @param  Closure(TStage): bool  $isOptionalRound
     * @return Collection<int, TStage>
     */
    private function throughOptionalRounds(Collection $later, Closure $isOptionalRound): Collection
    {
        $required = $later->search(fn (mixed $stage): bool => ! $isOptionalRound($stage));

        return $required === false ? $later : $later->take($required + 1);
    }

    /**
     * The round a chosen interview stage asks for, or null when it asks for none or was already held.
     * Moving between two configured stages of the same milestone always asks for one more round.
     */
    private function roundToHoldAt(CandidateApplication $application, CandidateStage $stage): ?InterviewRoundNumber
    {
        $round = match (true) {
            $stage === CandidateStage::FinalInterview => InterviewRoundNumber::Final,
            $stage === $application->current_stage && $stage->isInterviewStage() => $this->nextRoundBeforeFinal($application),
            $stage === CandidateStage::Interview2 => InterviewRoundNumber::Second,
            default => null,
        };

        return $round === null || $this->hasRound($application, $round) ? null : $round;
    }

    private function nextRoundBeforeFinal(CandidateApplication $application): ?InterviewRoundNumber
    {
        $last = (int) $this->interviewsThatCount($application)->where('round_number', '<', InterviewRoundNumber::Final->value)->max('round_number');
        $next = InterviewRoundNumber::tryFrom($last + 1);

        return $next === InterviewRoundNumber::Final ? null : $next;
    }

    /**
     * The round numbers of the interviews that count: held or booked, not cancelled or missed.
     *
     * @return Collection<int, int>
     */
    private function heldRounds(CandidateApplication $application): Collection
    {
        return $this->interviewsThatCount($application)->pluck('round_number')->map(fn (mixed $round): int => (int) $round)->toBase();
    }

    private function hasRound(CandidateApplication $application, InterviewRoundNumber $round): bool
    {
        return $this->interviewsThatCount($application)->pluck('round_number')
            ->contains(fn (int $roundNumber): bool => $round->covers($roundNumber));
    }

    private function awaitRound(CandidateApplication $application, ?InterviewRoundNumber $round): CandidateApplication
    {
        if ($application->awaited_round !== $round) {
            LifecycleGuard::allow(fn () => $application->forceFill(['awaited_round' => $round, 'last_activity_at' => now()])->save());
        }

        return $application;
    }

    private function canOverride(?Employee $actor): bool
    {
        return (bool) $actor?->user?->can('pipeline.override');
    }
}
