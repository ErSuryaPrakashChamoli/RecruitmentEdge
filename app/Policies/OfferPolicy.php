<?php

namespace App\Policies;

use App\Models\Offer;
use App\Models\User;
use App\Policies\Concerns\ForbidsDeletion;
use App\Services\HierarchyService;

class OfferPolicy
{
    use ForbidsDeletion;

    public function __construct(private readonly HierarchyService $hierarchy) {}

    public function viewAny(User $user): bool
    {
        return $user->can('offers.manage');
    }

    public function view(User $user, Offer $offer): bool
    {
        return $user->can('offers.manage') && $this->isInScope($user, $offer);
    }

    public function create(User $user): bool
    {
        return $user->can('offers.manage');
    }

    public function update(User $user, Offer $offer): bool
    {
        return $user->can('offers.manage') && $this->isInScope($user, $offer);
    }

    /**
     * Once the approvers have agreed to its salary, whoever manages the offer sends it out themselves (owner, 2026-12-21).
     */
    public function release(User $user, Offer $offer): bool
    {
        return ($user->can('offers.release') || ($user->can('offers.manage') && $offer->hasApprovedSalary()))
            && $this->isInScope($user, $offer);
    }

    /**
     * Sending its salary for approval, or taking it back from there.
     */
    public function sendForApproval(User $user, Offer $offer): bool
    {
        return $this->update($user, $offer);
    }

    /**
     * Writing own wording for one offer's letter (2026-12-20, owner's decision): only for who manages the offer letter
     * templates too. Everyone else who manages offers chooses one of those letters.
     */
    public function customizeLetter(User $user, Offer $offer): bool
    {
        return $user->can('offer-letters.manage') && $this->update($user, $offer);
    }

    private function isInScope(User $user, Offer $offer): bool
    {
        return $this->hierarchy->canView($user, $offer->candidateApplication->recruiter);
    }
}
