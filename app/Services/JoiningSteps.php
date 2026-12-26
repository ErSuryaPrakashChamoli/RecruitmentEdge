<?php

namespace App\Services;

use App\Enums\CandidateStage;
use App\Enums\JoiningStatus;
use App\Enums\JoiningStep;
use App\Models\CandidateApplication;
use App\Models\CandidateJoining;
use App\Services\Integrations\Humiq\HumiqConnectionService;
use App\Services\Integrations\Humiq\HumiqHandovers;
use DomainException;

/**
 * The order of the steps after an accepted offer (owner, 2026-12-26), which nobody can jump: the preboarding link is sent,
 * the joining confirmed, the details and documents collected, both verified by the recruiter, the person marked as joined
 * with the real date, and then handed over to HumIQ. CandidateJoiningService enforces it; StageTransitionService and the
 * stage dialog say from here what comes next. A joining HumIQ reports is a fact and is recorded as it is.
 *
 * No text names a person: the Copilot passes refusals on to the AI provider.
 */
class JoiningSteps
{
    private const string LINK_FIRST = 'Send the candidate the preboarding link first.';

    public function __construct(
        private readonly CandidateOnboardingService $onboarding,
        private readonly JoiningVerificationService $verification,
    ) {}

    /**
     * @throws DomainException while the preboarding link was not sent
     */
    public function ensureReadyToConfirm(CandidateJoining $joining): void
    {
        if (! $this->isLinkSent($joining)) {
            throw new DomainException(self::LINK_FIRST);
        }
    }

    /**
     * @throws DomainException naming what comes before the joining
     */
    public function ensureReadyToJoin(CandidateJoining $joining): void
    {
        $open = $this->beforeJoining($joining);

        if ($open !== []) {
            throw new DomainException('Not ready to be marked as joined: '.implode(' ', $open));
        }
    }

    /**
     * What still has to be done before the person can be marked as joined, one line each, the next step first.
     *
     * @return list<string>
     */
    public function beforeJoining(CandidateJoining $joining): array
    {
        if (! $this->isLinkSent($joining)) {
            return [self::LINK_FIRST];
        }

        $missing = $this->missing($joining);

        return [
            ...($joining->status === JoiningStatus::Confirmed ? [] : ['Confirm the joining.']),
            ...($missing !== [] ? $missing : $this->unverified($joining)),
        ];
    }

    /**
     * The next step of an application whose offer was accepted, or null when none is left.
     */
    public function next(CandidateApplication $application): ?JoiningStep
    {
        $joining = $application->joining()->first();

        return match (true) {
            $joining === null => JoiningStep::AddRecord,
            $joining->status === JoiningStatus::Joined => $this->nextOnceJoined($application, $joining),
            ! $joining->isToCome() => JoiningStep::Closed,
            ! $this->isLinkSent($joining) => JoiningStep::SendLink,
            $joining->status === JoiningStatus::Expected => JoiningStep::Confirm,
            $this->missing($joining) !== [] => JoiningStep::Collect,
            $this->unverified($joining) !== [] => JoiningStep::Verify,
            default => JoiningStep::Join,
        };
    }

    /**
     * The next step in words, for the stage dialog and for refusals.
     */
    public function describe(CandidateApplication $application, JoiningStep $step): string
    {
        $joining = $application->joining()->first();

        return match ($step) {
            JoiningStep::AddRecord => 'The offer is accepted, but there is no joining record yet. Add it under Joinings.',
            JoiningStep::SendLink => self::LINK_FIRST.' It asks for their details and documents.',
            JoiningStep::Confirm => 'The preboarding link was sent. Agree the joining date with the candidate, then confirm the joining.',
            JoiningStep::Collect => 'The details and documents are not complete yet. '.implode(' ', $this->missing($joining)),
            JoiningStep::Verify => 'Everything is in. Check it against the documents. '.implode(' ', $this->unverified($joining)),
            JoiningStep::Join => 'The documents and details are verified. On the day the candidate joins, mark them as joined with the date.',
            JoiningStep::HandOver => 'The candidate has joined. Hand them over to HumIQ, then mark the documents as completed.',
            JoiningStep::CompleteDocuments => 'The candidate has joined. Mark the documents as completed on the joining.',
            JoiningStep::CompleteOnboarding => 'The documents are completed. Mark the onboarding as completed on the joining.',
            JoiningStep::Closed => "The joining is {$joining?->status->label()}, so this application goes no further.",
        };
    }

    private function nextOnceJoined(CandidateApplication $application, CandidateJoining $joining): ?JoiningStep
    {
        return match (true) {
            $application->current_stage->order() >= CandidateStage::OnboardingCompleted->order() => null,
            $application->current_stage === CandidateStage::DocumentsCompleted => JoiningStep::CompleteOnboarding,
            HumiqConnectionService::current() !== null && $joining->awaitsHumiq() && HumiqHandovers::forJoining($joining) === null => JoiningStep::HandOver,
            default => JoiningStep::CompleteDocuments,
        };
    }

    private function isLinkSent(CandidateJoining $joining): bool
    {
        $candidate = $joining->candidateApplication?->candidate;

        return $candidate !== null && $this->onboarding->of($candidate)->requested_at !== null;
    }

    /**
     * @return list<string>
     */
    private function missing(CandidateJoining $joining): array
    {
        return OnboardingSections::lines($this->onboarding->missing($joining->candidateApplication->candidate, $this->onboarding->requiredSections()));
    }

    /**
     * @return list<string>
     */
    private function unverified(CandidateJoining $joining): array
    {
        $candidate = $joining->candidateApplication->candidate;

        return array_values(array_filter([
            HumiqHandovers::needsDocuments() ? $this->verification->documentProblem($joining, $candidate) : null,
            $this->onboarding->of($candidate)->details_verified_at === null ? 'The details are not verified yet.' : null,
        ]));
    }
}
