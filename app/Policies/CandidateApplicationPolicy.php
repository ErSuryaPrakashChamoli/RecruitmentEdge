<?php

namespace App\Policies;

use App\Models\CandidateApplication;
use App\Models\User;
use App\Policies\Concerns\ForbidsDeletion;
use App\Services\HierarchyService;

/**
 * Seeing and moving an application is for whoever reaches it (CandidateApplication::isVisibleTo(): the recruiter's
 * reporting line, and since 2026-12-22 the line of the requisition's hiring manager). Editing it, moving it to another
 * requisition and giving it to another recruiter stay with the recruiter's line, so that a hiring manager never takes
 * candidates away from the team that recruits them.
 */
class CandidateApplicationPolicy
{
    use ForbidsDeletion;

    public function __construct(private readonly HierarchyService $hierarchy) {}

    public function viewAny(User $user): bool
    {
        return $user->can('candidates.viewAny');
    }

    public function view(User $user, CandidateApplication $candidateApplication): bool
    {
        return $user->can('candidates.viewAny') && $candidateApplication->isVisibleTo($user);
    }

    public function create(User $user): bool
    {
        return $user->can('candidates.create');
    }

    public function update(User $user, CandidateApplication $candidateApplication): bool
    {
        return $user->can('candidates.update') && $this->hierarchy->canView($user, $candidateApplication->recruiter);
    }

    public function transitionStage(User $user, CandidateApplication $candidateApplication): bool
    {
        return $user->can('pipeline.transition') && $candidateApplication->isVisibleTo($user);
    }

    /**
     * Phase 8.3: moving an application to another requisition is an explicit, audited operation
     * (ApplicationAssignmentService::moveToRequisition) — never an ordinary edit.
     */
    public function move(User $user, CandidateApplication $candidateApplication): bool
    {
        return $this->update($user, $candidateApplication) && $this->transitionStage($user, $candidateApplication);
    }

    public function reassign(User $user, CandidateApplication $candidateApplication): bool
    {
        return $user->can('candidates.reassign') && $this->hierarchy->canView($user, $candidateApplication->recruiter);
    }
}
