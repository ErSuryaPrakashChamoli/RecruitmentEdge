<?php

namespace App\Policies;

use App\Models\JoiningAssetRequest;
use App\Models\User;
use App\Policies\Concerns\ForbidsDeletion;
use App\Services\HierarchyService;
use App\Services\JoiningAssetService;

/**
 * The asset team (assets.prepare) sees every new joiner's asset request of the organisation and answers it; the people
 * who follow joinings (joining.confirm) see those of the joinings in their team. Requests are raised and changed from
 * the joining (JoiningAssetService), never created, edited or deleted here.
 */
class JoiningAssetRequestPolicy
{
    use ForbidsDeletion;

    public function __construct(private readonly HierarchyService $hierarchy) {}

    public function viewAny(User $user): bool
    {
        return $user->canAny([JoiningAssetService::PERMISSION, 'joining.confirm']);
    }

    public function view(User $user, JoiningAssetRequest $request): bool
    {
        if ($user->can(JoiningAssetService::PERMISSION)) {
            return true;
        }

        $recruiter = $request->joining?->candidateApplication?->recruiter;

        return $user->can('joining.confirm') && $recruiter !== null && $this->hierarchy->canView($user, $recruiter);
    }

    /**
     * Says whether the assets are ready.
     */
    public function prepare(User $user, JoiningAssetRequest $request): bool
    {
        return $user->can(JoiningAssetService::PERMISSION);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, JoiningAssetRequest $request): bool
    {
        return false;
    }
}
