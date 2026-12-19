<?php

namespace App\Policies;

use App\Models\CandidateInformationSheet;
use App\Models\User;
use App\Policies\Concerns\ForbidsDeletion;
use App\Services\HierarchyService;

/**
 * An information sheet belongs to the recruiter whose link it came through: they and their managers see it
 * (CandidateInformationSheet::visibleTo is the matching list query). Once it is a candidate's, whoever may open that
 * candidate may read it too, on the candidate's page. The candidate it only matched opens it to nobody.
 */
class CandidateInformationSheetPolicy
{
    use ForbidsDeletion;

    public function __construct(private readonly HierarchyService $hierarchy) {}

    public function viewAny(User $user): bool
    {
        return $user->can('candidates.viewAny');
    }

    public function view(User $user, CandidateInformationSheet $sheet): bool
    {
        if (! $this->viewAny($user)) {
            return false;
        }

        $visibleIds = $this->hierarchy->visibleEmployeeIdsFor($user);

        return $visibleIds === null
            || $visibleIds->contains($sheet->recruiter_id)
            || ($sheet->candidate !== null && $user->can('view', $sheet->candidate));
    }

    /**
     * Sending the form: the answer comes back to the sender, so they must be an employee.
     */
    public function create(User $user): bool
    {
        return $user->can('candidates.create') && $user->employee_id !== null;
    }

    /**
     * Sending it again, and saying whose a held sheet is.
     */
    public function update(User $user, CandidateInformationSheet $sheet): bool
    {
        return $user->can('candidates.update') && $this->view($user, $sheet);
    }
}
