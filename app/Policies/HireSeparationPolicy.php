<?php

namespace App\Policies;

use App\Enums\HireSeparationSource;
use App\Models\CandidateJoining;
use App\Models\HireSeparation;
use App\Models\User;

/**
 * Separations of hires (owner, 2026-12-22). Whoever may raise them (separations.raise) does so for a hire they can
 * see: the recruiter for their own candidates, the hiring manager named on the requisition, and the people above
 * either of them (CandidateApplication::isVisibleTo). Those who confirm joinings see them too. Nobody edits or deletes
 * one; RMS withdraws its own only while HumIQ has not acted on it.
 */
class HireSeparationPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('separations.raise') || $user->can('joining.confirm');
    }

    public function view(User $user, HireSeparation $separation): bool
    {
        return $this->viewAny($user) && $separation->candidateApplication?->isVisibleTo($user) === true;
    }

    public function create(User $user): bool
    {
        return $user->can('separations.raise');
    }

    public function raise(User $user, CandidateJoining $joining): bool
    {
        return $user->can('separations.raise') && $joining->candidateApplication?->isVisibleTo($user) === true;
    }

    public function withdraw(User $user, HireSeparation $separation): bool
    {
        return $user->can('separations.raise')
            && $separation->source === HireSeparationSource::Rms
            && $separation->status->isWithdrawable()
            && $separation->candidateApplication?->isVisibleTo($user) === true;
    }

    public function update(User $user, HireSeparation $separation): bool
    {
        return false;
    }

    public function delete(User $user, HireSeparation $separation): bool
    {
        return false;
    }
}
