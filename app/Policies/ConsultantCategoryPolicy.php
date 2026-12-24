<?php

namespace App\Policies;

use App\Models\ConsultantCategory;
use App\Models\User;
use App\Policies\Concerns\ForbidsDeletion;

/**
 * The categories, with their targets, are part of the letters, so they are kept by whoever manages the offer letters
 * (`offer-letters.manage`). Everyone else only chooses one for an offer.
 */
class ConsultantCategoryPolicy
{
    use ForbidsDeletion;

    public function viewAny(User $user): bool
    {
        return $user->can('offer-letters.manage');
    }

    public function view(User $user, ConsultantCategory $consultantCategory): bool
    {
        return $user->can('offer-letters.manage');
    }

    public function create(User $user): bool
    {
        return $user->can('offer-letters.manage');
    }

    public function update(User $user, ConsultantCategory $consultantCategory): bool
    {
        return $user->can('offer-letters.manage');
    }
}
