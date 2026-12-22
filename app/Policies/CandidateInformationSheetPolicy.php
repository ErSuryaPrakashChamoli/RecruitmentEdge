<?php

namespace App\Policies;

use App\Models\CandidateInformationSheet;
use App\Models\Interview;
use App\Models\User;
use App\Policies\Concerns\ForbidsDeletion;
use App\Services\HierarchyService;
use Illuminate\Database\Eloquent\Builder;

/**
 * An information sheet belongs to the recruiter whose link it came through: they and their managers see it
 * (CandidateInformationSheet::visibleTo is the matching list query). Once it is a candidate's, whoever may open that
 * candidate may read it too, on the candidate's page. The candidate it only matched opens it to nobody. The candidate's
 * interviewer reads it on the interview's page, masked (InterviewerBriefing), and opens its files: openFiles(), never view().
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
     * The photo and signature that came with it: for whoever may read it, and for whoever may open one of the candidate's
     * interviews, the interviewer above all, who reads the form on the interview's page with the contact details masked
     * (owner, 2026-12-22). Not the resume: the interviewer reads a copy with its phone numbers and email blacked out
     * (InterviewResumeController), and the original only opens for whoever may read the form or view the candidate.
     */
    public function openFiles(User $user, CandidateInformationSheet $sheet): bool
    {
        if ($this->view($user, $sheet)) {
            return true;
        }

        return $sheet->candidate_id !== null && Interview::query()
            ->whereHas('candidateApplication', fn (Builder $query): Builder => $query->where('candidate_id', $sheet->candidate_id))
            ->get()
            ->contains(fn (Interview $interview): bool => $user->can('view', $interview));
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
