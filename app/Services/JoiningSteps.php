<?php

namespace App\Services;

use App\Enums\CandidateStage;
use App\Enums\JoiningStatus;
use App\Enums\JoiningStep;
use App\Models\CandidateApplication;
use App\Models\CandidateJoining;
use App\Services\Integrations\Humiq\HumiqConnectionService;
use App\Services\Integrations\Humiq\HumiqCorrections;
use App\Services\Integrations\Humiq\HumiqHandovers;
use DomainException;

/**
 * The order of the steps after an accepted offer (owner, 2026-12-26), which nobody can jump: the preboarding link is sent,
 * the joining confirmed, the asset team asked for the assets (owner, 2026-12-28), the details and documents collected, both
 * verified by the recruiter, the assets ready, the person marked as joined with the real date, and then handed over to
 * HumIQ, which is the last step (owner, 2026-12-28): documents and onboarding are only completed here without HumIQ.
 * CandidateJoiningService enforces it; StageTransitionService, the stage dialog and the joining's own pages say from
 * here what comes next. A joining HumIQ reports is a fact and is recorded as it is.
 *
 * No text names a person: the Copilot passes refusals on to the AI provider.
 */
class JoiningSteps
{
    private const string LINK_FIRST = 'Send the candidate the preboarding link first.';

    private const string ASK_FOR_ASSETS = 'Ask the asset team for the assets: nobody joins before they are ready.';

    public function __construct(
        private readonly CandidateOnboardingService $onboarding,
        private readonly JoiningVerificationService $verification,
    ) {}

    /**
     * Whether it is time to confirm the joining: not yet confirmed, and the preboarding link was sent.
     */
    public function isReadyToConfirm(CandidateJoining $joining): bool
    {
        return $joining->status === JoiningStatus::Expected && $this->isLinkSent($joining);
    }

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
     * What still has to be done before the person can be marked as joined, one line each, the next step first. Assets that
     * were asked for and are not ready yet are not named: JoiningAssetService holds the joining for those, and lets
     * somebody with the permission go ahead.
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
            ...($joining->assetRequest()->exists() ? [] : [self::ASK_FOR_ASSETS]),
            ...($missing !== [] ? $missing : $this->unverified($joining)),
        ];
    }

    /**
     * The next step of an application whose offer was accepted, or null when none is left.
     */
    public function next(CandidateApplication $application): ?JoiningStep
    {
        $joining = $application->joining()->first();

        return $joining === null ? JoiningStep::AddRecord : $this->nextFor($joining);
    }

    /**
     * The next step of a joining, or null when none is left.
     */
    public function nextFor(CandidateJoining $joining): ?JoiningStep
    {
        if ($joining->status === JoiningStatus::Joined) {
            return $this->nextOnceJoined($joining->candidateApplication, $joining);
        }

        if (! $joining->isToCome()) {
            return JoiningStep::Closed;
        }

        $assets = $joining->assetRequest()->first();

        return match (true) {
            ! $this->isLinkSent($joining) => JoiningStep::SendLink,
            $joining->status === JoiningStatus::Expected => JoiningStep::Confirm,
            $assets === null => JoiningStep::AskAssets,
            $this->missing($joining) !== [] => JoiningStep::Collect,
            $this->unverified($joining) !== [] => JoiningStep::Verify,
            $assets->holdsJoining() => JoiningStep::WaitForAssets,
            default => JoiningStep::Join,
        };
    }

    /**
     * Every step of this joining in order, for the joining's own pages: whether it is done, comes now or comes later. Steps
     * that may be done ahead of their turn (the assets, the documents) show as done as soon as they are.
     *
     * @return list<array{step: JoiningStep, state: 'done'|'now'|'later'}>
     */
    public function journey(CandidateJoining $joining): array
    {
        $hasJoined = $joining->status === JoiningStatus::Joined;
        $next = $this->nextFor($joining);
        $assets = $joining->assetRequest()->first();
        $isIn = $hasJoined || $this->missing($joining) === [];
        $reached = $hasJoined ? $joining->candidateApplication->current_stage->order() : 0;
        $handover = HumiqHandovers::forJoining($joining);
        $isHandedOver = $hasJoined && $joining->isWithHumiq();
        $handsOver = HumiqConnectionService::current() !== null && ($handover !== null || ! $hasJoined || $joining->awaitsHumiq());

        $steps = [
            [JoiningStep::SendLink, $hasJoined || $this->isLinkSent($joining)],
            [JoiningStep::Confirm, $hasJoined || $joining->status === JoiningStatus::Confirmed],
            // Somebody who joined before the assets were compulsory was never asked for any.
            ...($hasJoined && $assets === null ? [] : [[JoiningStep::AskAssets, $assets !== null]]),
            [JoiningStep::Collect, $isIn],
            [JoiningStep::Verify, $hasJoined || ($isIn && $this->unverified($joining) === [])],
            ...($hasJoined && $assets === null ? [] : [[JoiningStep::WaitForAssets, $assets !== null && ! $assets->holdsJoining()]]),
            [JoiningStep::Join, $hasJoined],
            ...($handsOver ? [[JoiningStep::HandOver, $handover !== null && ! app(HumiqCorrections::class)->needsSendingAgain($joining)]] : []),
            ...($handsOver || $isHandedOver ? [] : [
                [JoiningStep::CompleteDocuments, $reached >= CandidateStage::DocumentsCompleted->order()],
                [JoiningStep::CompleteOnboarding, $reached >= CandidateStage::OnboardingCompleted->order()],
            ]),
        ];

        return array_map(fn (array $step): array => ['step' => $step[0], 'state' => match (true) {
            $step[1] => 'done',
            $step[0] === $next => 'now',
            default => 'later',
        }], $steps);
    }

    /**
     * The next step in words, for the stage dialog and for refusals.
     */
    public function describe(CandidateApplication $application, JoiningStep $step): string
    {
        return $this->explain($application->joining()->first(), $step);
    }

    /**
     * The next step of a joining in words.
     */
    public function explain(?CandidateJoining $joining, JoiningStep $step): string
    {
        return match ($step) {
            JoiningStep::AddRecord => 'The offer is accepted, but there is no joining record yet. Add it under Joinings.',
            JoiningStep::SendLink => self::LINK_FIRST.' It asks for their details and documents.',
            JoiningStep::Confirm => 'The preboarding link was sent. Agree the joining date with the candidate, then confirm the joining.',
            JoiningStep::AskAssets => 'The joining is confirmed. Ask the asset team for the laptop, accounts and ID card now: nobody joins before the assets are ready.',
            JoiningStep::Collect => 'The details and documents are not complete yet. '.implode(' ', $this->missing($joining)),
            JoiningStep::Verify => 'Everything is in. Check it against the documents. '.implode(' ', $this->unverified($joining)),
            JoiningStep::WaitForAssets => 'The documents and details are verified. '.JoiningAssetService::holdReason($joining->assetRequest()->first()),
            JoiningStep::Join => 'The documents and details are verified and the assets are ready. On the day the candidate joins, mark them as joined with the date.',
            JoiningStep::HandOver => $joining !== null && HumiqHandovers::forJoining($joining) !== null
                ? 'HumIQ needs this hand-over once more. Correct what it asks for, then send it again.'
                : 'The candidate has joined. Hand them over to HumIQ: HR goes on from there.',
            JoiningStep::CompleteDocuments => 'The candidate has joined. Mark the documents as completed on the joining.',
            JoiningStep::CompleteOnboarding => 'The documents are completed. Mark the onboarding as completed on the joining.',
            JoiningStep::Closed => "The joining is {$joining?->status->label()}, so this application goes no further.",
        };
    }

    private function nextOnceJoined(CandidateApplication $application, CandidateJoining $joining): ?JoiningStep
    {
        return match (true) {
            $joining->isWithHumiq() => app(HumiqCorrections::class)->needsSendingAgain($joining) ? JoiningStep::HandOver : null,
            $application->current_stage->order() >= CandidateStage::OnboardingCompleted->order() => null,
            $joining->awaitsHumiq() => JoiningStep::HandOver,
            $application->current_stage === CandidateStage::DocumentsCompleted => JoiningStep::CompleteOnboarding,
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
        $candidate = $joining->candidateApplication->candidate;
        $awaited = $this->onboarding->awaitedCopies($candidate);

        return [
            ...OnboardingSections::lines($this->onboarding->missing($candidate, $this->onboarding->requiredSections())),
            ...($awaited !== [] ? [CandidateOnboardingService::awaitedLine($awaited)] : []),
        ];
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
