<?php

namespace App\Policies;

use App\Enums\JoiningStatus;
use App\Models\CandidateInformationSheet;
use App\Models\CandidateJoining;
use App\Models\Interview;
use App\Models\User;
use App\Policies\Concerns\ForbidsDeletion;
use App\Services\HierarchyService;
use App\Services\JoiningAssetService;
use App\Services\SalaryApprovals\SalaryApprovals;
use Illuminate\Database\Eloquent\Builder;

/**
 * An information sheet belongs to the recruiter whose link it came through: they and their managers see it
 * (CandidateInformationSheet::visibleTo is the matching list query). Once it is a candidate's, whoever may open that
 * candidate may read it too, on the candidate's page. The candidate it only matched opens it to nobody. The candidate's
 * interviewer reads it on the interview's page, masked (InterviewerBriefing), and opens its files: openFiles(), never view().
 * The asset team sees the photo of a person joining or joined, on its own lists: openPhoto(), never the other files.
 * The approvers of the candidate's salary read it on the request the same way, masked unless they may view() it, and open
 * its files (owner, 2026-12-25).
 */
class CandidateInformationSheetPolicy
{
    use ForbidsDeletion;

    public function __construct(
        private readonly HierarchyService $hierarchy,
        private readonly SalaryApprovals $salaryApprovals,
    ) {}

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
     * (owner, 2026-12-22), and for whoever may read a request to approve the candidate's salary, where the form is shown
     * too (owner, 2026-12-25). Not the resume: they read a copy with its phone numbers and email blacked out
     * (InterviewResumeController), and the original only opens for whoever may read the form or view the candidate.
     */
    public function openFiles(User $user, CandidateInformationSheet $sheet): bool
    {
        if ($this->view($user, $sheet)) {
            return true;
        }

        if ($sheet->candidate_id !== null && $this->salaryApprovals->readsSalaryOfCandidate($user, (int) $sheet->candidate_id)) {
            return true;
        }

        return $sheet->candidate_id !== null && Interview::query()
            ->whereHas('candidateApplication', fn (Builder $query): Builder => $query->where('candidate_id', $sheet->candidate_id))
            ->get()
            ->contains(fn (Interview $interview): bool => $user->can('view', $interview));
    }

    /**
     * The photo: for whoever may open the sheet's files, and for the asset team once the person has accepted an offer
     * and is joining or has joined (owner, 2026-12-23), whom it shows on Upcoming Joiners and Employee Assets.
     */
    public function openPhoto(User $user, CandidateInformationSheet $sheet): bool
    {
        $joiningOrJoined = $user->can(JoiningAssetService::PERMISSION) && $sheet->candidate_id !== null && CandidateJoining::query()
            ->whereIn('status', [JoiningStatus::Expected, JoiningStatus::Confirmed, JoiningStatus::Joined])
            ->whereHas('candidateApplication', fn (Builder $query): Builder => $query->where('candidate_id', $sheet->candidate_id))
            ->exists();

        return $joiningOrJoined || $this->openFiles($user, $sheet);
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
