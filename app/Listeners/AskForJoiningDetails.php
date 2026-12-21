<?php

namespace App\Listeners;

use App\Events\OfferAccepted;
use App\Listeners\Concerns\TellsStaff;
use App\Services\CandidateOnboardingService;
use App\Services\Notices\StaffNotices;
use DomainException;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Sends the candidate the joining-details form as soon as their offer is accepted, whoever recorded it (owner,
 * 2026-12-21). The recruiter hears of it only when the candidate could not be asked. Discovered automatically.
 */
class AskForJoiningDetails implements ShouldBeEncrypted, ShouldQueue
{
    use TellsStaff;

    public function __construct(
        private readonly CandidateOnboardingService $onboarding,
        private readonly StaffNotices $notices,
    ) {}

    public function handle(OfferAccepted $event): void
    {
        $application = $event->offer->candidateApplication;
        $joining = $application?->joining;
        $candidate = $application?->candidate;

        // Asked already, by the recruiter or by an earlier run of this listener; or no longer to join.
        if ($joining === null || $candidate === null || ! $joining->isToCome() || $this->onboarding->of($candidate)->requested_at !== null) {
            return;
        }

        try {
            $this->onboarding->request($joining, null);
        } catch (DomainException $e) {
            $this->notices->tell(
                [$application->recruiter?->user],
                'Joining',
                'Joining details not asked for yet',
                "{$candidate->full_name} accepted the offer, but we could not email the form for the joining details. {$e->getMessage()} Once that is put right, press \"Send preboarding link\" on the joining.",
                'warning',
                $joining,
                "joining-details-not-asked-{$joining->id}",
            );
        }
    }
}
