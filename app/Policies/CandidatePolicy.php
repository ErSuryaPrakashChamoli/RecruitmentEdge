<?php

namespace App\Policies;

use App\Models\Candidate;
use App\Models\User;
use App\Policies\Concerns\ForbidsDeletion;
use App\Services\HierarchyService;

/**
 * A candidate isn't owned by one recruiter (they can have applications to several requisitions,
 * each with its own recruiter) — so visibility is "does the viewer reach at least one of this
 * candidate's applications" (CandidateApplication::visibleTo, as Candidate::visibleTo), not a single FK
 * check. Since 2026-12-22 a requisition's hiring manager reaches its candidates to see them; editing them
 * stays with the recruiter's reporting line, as for the application (CandidateApplicationPolicy::update()).
 */
class CandidatePolicy
{
    use ForbidsDeletion;

    public function __construct(private readonly HierarchyService $hierarchy) {}

    public function viewAny(User $user): bool
    {
        return $user->can('candidates.viewAny');
    }

    public function view(User $user, Candidate $candidate): bool
    {
        return $user->can('candidates.viewAny') && $this->reaches($user, $candidate);
    }

    public function create(User $user): bool
    {
        return $user->can('candidates.create');
    }

    public function update(User $user, Candidate $candidate): bool
    {
        return $user->can('candidates.update') && $this->recruitsInLine($user, $candidate);
    }

    private function reaches(User $user, Candidate $candidate): bool
    {
        if ($this->hierarchy->visibleEmployeeIdsFor($user) === null) {
            return true;
        }

        return $candidate->applications()->visibleTo($user)->exists() || $this->createdBy($user, $candidate);
    }

    private function recruitsInLine(User $user, Candidate $candidate): bool
    {
        $visible = $this->hierarchy->visibleEmployeeIdsFor($user);

        if ($visible === null) {
            return true;
        }

        return $visible->intersect($candidate->applications()->pluck('recruiter_id'))->isNotEmpty() || $this->createdBy($user, $candidate);
    }

    private function createdBy(User $user, Candidate $candidate): bool
    {
        return $user->employee_id !== null && $candidate->created_by === $user->employee_id;
    }
}
