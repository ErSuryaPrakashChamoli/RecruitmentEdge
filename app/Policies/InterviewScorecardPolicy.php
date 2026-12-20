<?php

namespace App\Policies;

use App\Models\InterviewScorecard;
use App\Models\User;

/**
 * Round types, their rating factors and weightage decide who may go ahead, so seeing and changing them needs
 * `settings.manage`. Interviewers meet them only as the fields of the feedback form.
 */
class InterviewScorecardPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('settings.manage');
    }

    public function view(User $user, InterviewScorecard $interviewScorecard): bool
    {
        return $user->can('settings.manage');
    }

    public function create(User $user): bool
    {
        return $user->can('settings.manage');
    }

    public function update(User $user, InterviewScorecard $interviewScorecard): bool
    {
        return $user->can('settings.manage');
    }

    public function reorder(User $user): bool
    {
        return $user->can('settings.manage');
    }

    /**
     * Archive (a soft delete), only through MasterDataLifecycleService: with a reason, and refused while an open
     * interview still uses the round type.
     */
    public function delete(User $user, InterviewScorecard $interviewScorecard): bool
    {
        return $user->can('settings.manage');
    }

    public function restore(User $user, InterviewScorecard $interviewScorecard): bool
    {
        return $user->can('settings.manage');
    }

    public function forceDelete(User $user, InterviewScorecard $interviewScorecard): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function forceDeleteAny(User $user): bool
    {
        return false;
    }

    public function restoreAny(User $user): bool
    {
        return false;
    }
}
