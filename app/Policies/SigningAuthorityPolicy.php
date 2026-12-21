<?php

namespace App\Policies;

use App\Models\SigningAuthority;
use App\Models\User;
use App\Policies\Concerns\ForbidsDeletion;

/**
 * Who signs for the company, with the picture of their signature, is kept by whoever manages the offer letters
 * (`offer-letters.manage`). Everyone else only chooses one of them for an offer, by name.
 */
class SigningAuthorityPolicy
{
    use ForbidsDeletion;

    public function viewAny(User $user): bool
    {
        return $user->can('offer-letters.manage');
    }

    public function view(User $user, SigningAuthority $signingAuthority): bool
    {
        return $user->can('offer-letters.manage');
    }

    public function create(User $user): bool
    {
        return $user->can('offer-letters.manage');
    }

    public function update(User $user, SigningAuthority $signingAuthority): bool
    {
        return $user->can('offer-letters.manage');
    }
}
