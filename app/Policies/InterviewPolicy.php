<?php

namespace App\Policies;

use App\Models\Interview;
use App\Models\User;
use App\Policies\Concerns\ForbidsDeletion;
use App\Services\HierarchyService;

/**
 * Interviews are managed with interviews.manage, within the person's hierarchy. An interviewer without it sees the
 * interviews assigned to them, to give their feedback, and changes nothing else.
 */
class InterviewPolicy
{
    use ForbidsDeletion;

    public function __construct(private readonly HierarchyService $hierarchy) {}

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
     * The net pay proposed with the feedback of an interview this person may view: pay, so for whoever may see pay, and for
     * the interviewer who proposed it.
     */
    public function viewProposedPay(User $user, Interview $interview): bool
    {
        return $interview->isInterviewer($user) || $user->can('compensation.view');
    }

    private function isInScope(User $user, Interview $interview): bool
    {
        $visible = $this->hierarchy->visibleEmployeeIdsFor($user);

        if ($visible === null) {
            return true;
        }

        return $visible->contains($interview->candidateApplication?->recruiter_id)
            || $visible->contains($interview->interviewer_id);
    }
}
