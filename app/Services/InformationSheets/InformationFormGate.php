<?php

namespace App\Services\InformationSheets;

use App\Enums\CandidateStage;
use App\Enums\InformationSheetStatus;
use App\Models\CandidateApplication;
use App\Models\CandidateInformationSheet;
use App\Services\Metrics\MetricPeriod;
use DomainException;
use Illuminate\Database\Eloquent\Builder;

/**
 * No first interview before the candidate's information form (owner, 2026-12-19): until a form they filled in has been
 * received, their first interview cannot be scheduled and they cannot move on to the interview stages. It is asked for
 * once: further rounds, and candidates already being interviewed, never wait for it. The only place that decides it;
 * InterviewService, InterviewSchedulingService and StageTransitionService enforce it.
 *
 * One received form is enough for all of a candidate's applications. A form held for a check is not received yet, nor is
 * one sent back to the candidate, until the changes are in or the recruiter keeps it as it is.
 */
class InformationFormGate
{
    /**
     * The first interview is still ahead and the form is not here.
     */
    public function isMissing(CandidateApplication $application): bool
    {
        return $application->current_stage->order() <= CandidateStage::InterviewScheduled->order()
            && $application->interviews()->doesntExist()
            && $this->sheetsOf($application)->withStatus(InformationSheetStatus::Received)->doesntExist();
    }

    /**
     * What the first interview is waiting for, or null when it can go ahead. Names nobody: the Copilot passes a refusal
     * on to the AI provider.
     */
    public function blocker(CandidateApplication $application): ?string
    {
        if (! $this->isMissing($application)) {
            return null;
        }

        if ($this->awaitingCheck($application) !== null) {
            return 'The information form has come in but still needs a check, because its mobile number or email already belonged to a candidate. Say whose it is under Information Forms.';
        }

        $sent = $this->sheetsOf($application)->whereNotNull('sent_at')->latest('sent_at')->latest('id')->first();
        $sentOn = $sent?->sent_at->timezone(MetricPeriod::timezone())->format('j M Y');

        return match (true) {
            $sent === null => 'The candidate has not been sent the information form yet. Send it first: the first interview cannot be scheduled, and the candidate cannot move on, until the filled-in form comes back.',
            $sent->changes_requested_at !== null => "Changes in the information form were asked for on {$sentOn}".($sent->linkWorks() ? ' and have not come back yet' : ', and the link has expired. Send it again').': the first interview cannot be scheduled, and the candidate cannot move on, until they do. To go on without them, open the form and choose "Keep the form as it is".',
            $sent->expires_at->isPast() => "The information form sent on {$sentOn} was not filled in and its link has expired. Send it again: the first interview cannot be scheduled, and the candidate cannot move on, until the filled-in form comes back.",
            default => "The information form was sent on {$sentOn} and the candidate has not filled it in yet. The first interview cannot be scheduled, and the candidate cannot move on, until it comes back.",
        };
    }

    /**
     * @throws DomainException when the first interview still waits for the form
     */
    public function ensureNotMissing(CandidateApplication $application): void
    {
        $blocker = $this->blocker($application);

        if ($blocker !== null) {
            throw new DomainException($blocker);
        }
    }

    /**
     * A filled-in form that carries this candidate's contact details, until somebody says whose it is.
     */
    public function awaitingCheck(CandidateApplication $application): ?CandidateInformationSheet
    {
        return CandidateInformationSheet::query()
            ->where('matched_candidate_id', $application->candidate_id)
            ->whereNull('candidate_id')
            ->whereNotNull('submitted_at')
            ->latest('submitted_at')
            ->first();
    }

    /**
     * @return Builder<CandidateInformationSheet>
     */
    private function sheetsOf(CandidateApplication $application): Builder
    {
        return CandidateInformationSheet::query()->where('candidate_id', $application->candidate_id);
    }
}
