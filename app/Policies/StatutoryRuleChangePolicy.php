<?php

namespace App\Policies;

use App\Models\StatutoryRuleChange;
use App\Models\User;

/**
 * What an administrator (`settings.manage`) recorded about a law. A recorded change is never edited: a wrong one is removed
 * and recorded again, so the trail shows both.
 */
class StatutoryRuleChangePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('settings.manage');
    }

    public function view(User $user, StatutoryRuleChange $statutoryRuleChange): bool
    {
        return $user->can('settings.manage');
    }

    public function create(User $user): bool
    {
        return $user->can('settings.manage');
    }

    public function update(User $user, StatutoryRuleChange $statutoryRuleChange): bool
    {
        return false;
    }

    public function delete(User $user, StatutoryRuleChange $statutoryRuleChange): bool
    {
        return $user->can('settings.manage');
    }

    /**
     * No bulk delete: each one needs its own check.
     */
    public function deleteAny(User $user): bool
    {
        return false;
    }
}
