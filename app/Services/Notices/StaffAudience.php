<?php

namespace App\Services\Notices;

use App\Enums\AccessState;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\Offer;
use App\Models\RecruitmentRequisition;
use App\Models\Role;
use App\Models\User;
use App\Services\Automation\RecipientResolver;
use App\Services\HierarchyService;
use App\Services\Identity\StaffAccessService;
use App\Services\JoiningAssetService;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Who in the organisation a notice is for: the people who decide, and the people whose own work changed. Names nobody
 * else, so that the bell stays worth reading.
 */
class StaffAudience
{
    public function __construct(
        private readonly HierarchyService $hierarchy,
        private readonly RecipientResolver $reachable,
        private readonly StaffAccessService $access,
    ) {}

    /**
     * @return Collection<int, User>
     */
    public function withPermission(string $permission): Collection
    {
        return User::query()
            ->membersOfCurrentTenant(fn (Builder $membership) => $membership->where('status', AccessState::Active->value))
            ->get()
            ->toBase()
            ->filter(fn (User $user): bool => $user->can($permission))
            ->values();
    }

    /**
     * The asset team: everybody who prepares new joiners' assets (assets.prepare), except the CHRO, who holds that
     * permission only as part of every permission and would otherwise hear of every laptop.
     *
     * @return Collection<int, User>
     */
    public function assetTeam(): Collection
    {
        $chro = Role::byKey((string) config('identity.chro_role', 'chro'));

        return $this->withPermission(JoiningAssetService::PERMISSION)
            ->filter(fn (User $user): bool => self::preparesAssets($user, $chro))
            ->values();
    }

    /**
     * Whether this person is in the asset team (see assetTeam()).
     */
    public static function preparesAssets(User $user, ?Role $chro = null): bool
    {
        $chro ??= Role::byKey((string) config('identity.chro_role', 'chro'));

        return $user->can(JoiningAssetService::PERMISSION) && ($chro === null || ! $user->hasRole($chro));
    }

    /**
     * Everybody who works here now and may sign in.
     *
     * @return Collection<int, User>
     */
    public function everyone(): Collection
    {
        return User::query()
            ->membersOfCurrentTenant(fn (Builder $membership) => $membership->where('status', AccessState::Active->value))
            ->get()
            ->toBase()
            ->filter($this->isHere(...))
            ->values();
    }

    /**
     * @return Collection<int, User>
     */
    public function approversOf(RecruitmentRequisition $requisition): Collection
    {
        return $this->withPermission('requisitions.approve')
            ->filter(fn (User $user): bool => $user->can('approve', $requisition))
            ->values();
    }

    /**
     * The nearest manager above the recruiter who may release this offer, else everybody who may.
     *
     * @return Collection<int, User>
     */
    public function releasersOf(Offer $offer): Collection
    {
        return $this->nearestWhoMay($offer->candidateApplication->recruiter_id, 'offers.release', fn (User $user): bool => $user->can('release', $offer));
    }

    /**
     * The nearest manager above the recruiter who may do it, else everybody who may.
     *
     * @param  string  $permission  one that everybody who may holds
     * @param  Closure(User): bool  $may
     * @return Collection<int, User>
     */
    public function nearestWhoMay(int|string|null $recruiterId, string $permission, Closure $may): Collection
    {
        $nearest = $recruiterId === null ? null : $this->hierarchy->managementChainOf((int) $recruiterId)
            ->first(fn (Employee $manager): bool => $this->reachable->isReachable($manager) && $may($manager->user));

        return $nearest !== null ? collect([$nearest->user]) : $this->withPermission($permission)->filter($may)->values();
    }

    /**
     * Whether this person works here now and may sign in.
     */
    public function isHere(User $user): bool
    {
        return $user->employee_id !== null ? $this->reachable->isReachable($user->employee) : $this->access->permits($user);
    }

    /**
     * The manager named on the requisition when they can see this candidate, else the recruiter's own manager.
     */
    public function managerOf(CandidateApplication $application): ?User
    {
        $named = $application->requisition?->manager?->user;

        return $named?->can('view', $application) ? $named : $application->recruiter?->reportsTo?->user;
    }

    /**
     * The logins of these employees, each once.
     *
     * @param  iterable<int|string|null>  $employeeIds
     * @return Collection<int, User>
     */
    public function employees(iterable $employeeIds): Collection
    {
        return Employee::query()
            ->whereKey(collect($employeeIds)->filter()->unique()->values()->all())
            ->with('user')
            ->get()
            ->toBase()
            ->map(fn (Employee $employee): ?User => $employee->user)
            ->filter()
            ->unique('id')
            ->values();
    }
}
