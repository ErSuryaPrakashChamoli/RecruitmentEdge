<?php

namespace App\Policies;

use App\Models\Interview;
use App\Models\User;
use App\Policies\Concerns\ForbidsDeletion;
use App\Services\HierarchyService;
use App\Services\SalaryApprovals\SalaryApprovals;

/**
 * Interviews are managed with interviews.manage, within the person's hierarchy: the interviewer is in it, or the person
 * reaches the candidate's application (CandidateApplication::isVisibleTo(), which takes in the requisition's hiring
 * manager since 2026-12-22). An interviewer without it sees the interviews assigned to them, to give their feedback,
 * and changes nothing else.
 */
class InterviewPolicy
{
    use ForbidsDeletion;

    public function __construct(
        private readonly HierarchyService $hierarchy,
        private readonly SalaryApprovals $salaryApprovals,
    ) {}

    public function viewAny(User $user): bool
    {
        return $user->can('interviews.manage')
            || ($user->employee_id !== null && Interview::query()->where('interviewer_id', $user->employee_id)->exists());
    }

    public function view(User $user, Interview $interview): bool
    {
        return $interview->isInterviewer($user) || $this->update($user, $interview);
    }

    public function create(User $user): bool
    {
        return $user->can('interviews.manage');
    }

    public function update(User $user, Interview $interview): bool
    {
        return $user->can('interviews.manage') && $this->isInScope($user, $interview);
    }

    /**
     * The net pay proposed with the feedback of an interview: pay, so for whoever may see pay, for the interviewer who
     * proposed it, for the interviewers of the candidate's other rounds, earlier and later, who read the feedback of
     * every round whole (owner, 2026-12-22: it is only a proposal), and for the person named Hiring Manager on the
     * candidate's requisition, in every round (owner, 2026-12-22). Only that person: the reach of the people above a
     * hiring manager (CandidateApplication::visibleTo) does not carry pay. And for whoever may read a request to approve
     * the salary of the application's offer, who reads the feedback beside it (owner, 2026-12-25).
     */
    public function viewProposedPay(User $user, Interview $interview): bool
    {
        return $interview->isInterviewer($user)
            || $user->can('compensation.view')
            || $this->interviewsAnotherRound($user, $interview)
            || $this->isHiringManagerOf($user, $interview)
            || $this->salaryApprovals->readsSalaryOfApplication($user, (int) $interview->candidate_application_id);
    }

    private function isHiringManagerOf(User $user, Interview $interview): bool
    {
        $hiringManagerId = $interview->candidateApplication?->requisition?->hiring_manager_id;

        return $user->employee_id !== null && $hiringManagerId !== null && (int) $hiringManagerId === (int) $user->employee_id;
    }

    /**
     * Whether this person is the interviewer of another interview of the same application: the interviews whose page lists
     * this one under the other rounds (InterviewerBriefing::otherRounds()).
     */
    private function interviewsAnotherRound(User $user, Interview $interview): bool
    {
        return $user->employee_id !== null && Interview::query()
            ->where('candidate_application_id', $interview->candidate_application_id)
            ->whereKeyNot($interview->getKey())
            ->where('interviewer_id', $user->employee_id)
            ->exists();
    }

    private function isInScope(User $user, Interview $interview): bool
    {
        $visible = $this->hierarchy->visibleEmployeeIdsFor($user);

        if ($visible === null) {
            return true;
        }

        return $visible->contains($interview->interviewer_id)
            || ($interview->candidateApplication?->isVisibleTo($user) ?? false);
    }
}
