<?php

namespace App\Services\Identity;

use App\Enums\AccessState;
use App\Events\UserRoleChanged;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\TenantInvitation;
use App\Models\TenantMembership;
use App\Models\User;
use App\Services\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

/**
 * Phase 8.4: the only path for granting or removing roles and for changing what a role grants.
 * Every rule against delegated-administration escalation lives here (with AuthorityGuard):
 *
 * - Nobody changes their own roles, and nobody edits a role they hold.
 * - You can only grant a role, or give a role permissions, that you hold yourself.
 * - A protected role (CHRO, identified by its immutable key) is granted or removed only by a holder
 *   of it; its permission set cannot be edited here; it cannot be deleted.
 * - Removing CHRO never leaves the organisation without an effective CHRO.
 *
 * Every change is audited with the old and new role / permission names and announced after commit.
 */
class RoleAssignmentService
{
    public function __construct(private readonly AuthorityGuard $authority) {}

    /**
     * Replaces $target's roles with $roleIds.
     *
     * @param  array<int, int|string>  $roleIds
     */
    public function syncUserRoles(User $target, array $roleIds, User $actor, bool $newUser = false): User
    {
        if (! $actor->can('users.manage')) {
            throw new DomainException('Assigning roles needs the users.manage permission.');
        }

        $this->authority->assertNotSelf($actor, $target, 'You cannot change your own roles.');

        if (! $newUser) {
            $this->authority->assertInScope($actor, $target);
        }

        if (($target->access_status ?? AccessState::Active) === AccessState::Revoked) {
            throw new DomainException('This login is revoked. Restore access first; it then starts with the base role.');
        }

        // SaaS-1: only this tenant's roles can be assigned; another tenant's role id is ignored.
        $wanted = Role::query()->forCurrentTenant()->whereKey(array_map('intval', $roleIds))->get();
        $current = $target->roles()->get();
        $added = $wanted->diff($current);
        $removed = $current->diff($wanted);

        if ($added->isEmpty() && $removed->isEmpty()) {
            return $target;
        }

        foreach ($added as $role) {
            $this->assertCanGrant($actor, $role);
        }

        foreach ($removed as $role) {
            if ($role->is_protected && ! $actor->hasRole($role)) {
                $this->refuseProtected($role, $actor, 'remove');
            }
        }

        return $this->authority->protecting('role_removed', $actor, fn (): User => DB::transaction(function () use ($target, $wanted, $current, $removed, $actor): User {
            // SaaS-2: decided on the membership as committed — a revocation that won the race (it
            // locks the same row) is never followed by roles on a revoked membership.
            $membership = TenantMembership::query()->where('tenant_id', TenantContext::current()->requireId())->where('user_id', $target->getKey())->lockForUpdate()->first();

            if ($membership === null || $membership->status === AccessState::Revoked) {
                throw new DomainException('This login is revoked. Restore access first; it then starts with the base role.');
            }

            if ($removed->contains(fn (Role $role) => $role->key === config('identity.chro_role'))) {
                $this->authority->assertEffectiveChroRemainsWithout($target);
            }

            $target->syncRoles($wanted);

            AuditLog::record($target, 'roles_changed', ['roles' => $current->pluck('name')->sort()->values()->all()], ['roles' => $wanted->pluck('name')->sort()->values()->all(), 'by_user_id' => $actor->id]);
            Log::info('identity.roles_changed', ['user_id' => $target->id, 'actor_id' => $actor->id, 'added' => $wanted->diff($current)->pluck('key')->all(), 'removed' => $removed->pluck('key')->all()]);

            StaffAccessService::invalidateDecisions();
            UserRoleChanged::dispatch($target->id, $actor->id);

            return $target;
        }));
    }

    /**
     * Gives a newly provisioned login the base role (identity.base_role) and nothing else — the
     * provisioning path of candidate conversion and rehire, which needs employees.convert, never
     * users.manage. Privileged roles are only ever granted through syncUserRoles().
     */
    public function grantBaseRole(User $user, string $source, ?User $actor): void
    {
        $base = Role::byKeyOrFail((string) config('identity.base_role'));

        if ($user->roles()->whereKey($base->getKey())->exists() && $user->roles()->count() === 1) {
            return;
        }

        $before = $user->roles()->pluck('name')->sort()->values()->all();
        $user->syncRoles([$base]);

        AuditLog::record($user, 'roles_changed', ['roles' => $before], ['roles' => [$base->name], 'source' => $source, 'by_user_id' => $actor?->id]);
        StaffAccessService::invalidateDecisions();
        UserRoleChanged::dispatch($user->id, $actor?->id);
    }

    /**
     * SaaS-2: the roles an accepted invitation starts the membership with — chosen by an inviter who
     * could grant them (checked again by TenantInvitationService at acceptance), in the
     * invitation's tenant only (spatie teams).
     *
     * @param  Collection<int, Role>  $roles
     */
    public function grantInvitedRoles(User $user, Collection $roles, TenantInvitation $invitation): void
    {
        $before = $user->roles()->pluck('name')->sort()->values()->all();
        $user->syncRoles($roles);

        AuditLog::record($user, 'roles_changed', ['roles' => $before], ['roles' => $roles->pluck('name')->sort()->values()->all(), 'source' => 'invitation', 'invitation_id' => $invitation->getKey(), 'by_user_id' => $invitation->invited_by]);
        StaffAccessService::invalidateDecisions();
        UserRoleChanged::dispatch($user->id, $invitation->invited_by);
    }

    /**
     * A role made here gets its key at once (customRoleKey()), so it can be chosen wherever roles are picked by key,
     * such as a salary approval level.
     *
     * @param  array<int, int|string>  $permissionIds
     */
    public function createRole(string $name, array $permissionIds, User $actor): Role
    {
        $this->assertCanManageRoles($actor);
        $permissions = $this->permissions($permissionIds);
        $this->assertHoldsPermissions($actor, $permissions, 'grant a role');

        return DB::transaction(function () use ($name, $permissions, $actor): Role {
            $role = Role::query()->create(['name' => trim($name), 'key' => $this->customRoleKey($name), 'guard_name' => 'web']);
            $role->syncPermissions($permissions);

            AuditLog::record($role, 'created', null, ['name' => $role->name, 'key' => $role->key, 'permissions' => $permissions->pluck('name')->sort()->values()->all()]);
            Log::info('identity.role_created', ['role_id' => $role->id, 'key' => $role->key, 'actor_id' => $actor->id]);

            return $role->refresh();
        });
    }

    /**
     * Renames a role and/or replaces its permission set. A protected role may be renamed (it stays
     * protected — protection follows the key) but its permissions cannot be edited.
     *
     * @param  array<int, int|string>  $permissionIds
     */
    public function updateRole(Role $role, string $name, array $permissionIds, User $actor): Role
    {
        $this->assertCanManageRoles($actor);

        if ($actor->hasRole($role)) {
            if ($role->is_protected) {
                $this->refuseProtected($role, $actor, 'edit_own', 'You cannot edit a role you hold.');
            }

            throw new DomainException('You cannot edit a role you hold.');
        }

        $oldName = $role->name;
        $oldPermissions = $role->permissions()->get();
        $permissions = $this->permissions($permissionIds);
        $permissionsChanged = $permissions->pluck('id')->sort()->values()->all() !== $oldPermissions->pluck('id')->sort()->values()->all();

        if ($role->is_protected && $permissionsChanged) {
            $this->refuseProtected($role, $actor, 'edit_permissions', "The {$role->name} role is protected; its permissions cannot be changed here.");
        }

        $this->assertHoldsPermissions($actor, $permissions->diff($oldPermissions), 'give a role');

        return DB::transaction(function () use ($role, $name, $permissions, $oldName, $oldPermissions, $permissionsChanged, $actor): Role {
            $role->forceFill(['name' => trim($name)])->save();

            if ($permissionsChanged) {
                $role->syncPermissions($permissions);
            }

            $old = [];
            $new = [];

            if ($oldName !== $role->name) {
                [$old['name'], $new['name']] = [$oldName, $role->name];
            }

            if ($permissionsChanged) {
                [$old['permissions'], $new['permissions']] = [$oldPermissions->pluck('name')->sort()->values()->all(), $permissions->pluck('name')->sort()->values()->all()];
            }

            if ($new !== []) {
                AuditLog::record($role, 'permissions_updated', $old, $new);
                Log::info('identity.role_updated', ['role_id' => $role->id, 'actor_id' => $actor->id]);
                StaffAccessService::invalidateDecisions();
            }

            return $role;
        });
    }

    public function deleteRole(Role $role, User $actor): void
    {
        $this->assertCanManageRoles($actor);

        if ($role->is_protected) {
            $this->refuseProtected($role, $actor, 'delete', "The {$role->name} role is protected and cannot be deleted.");
        }

        if ($actor->hasRole($role)) {
            throw new DomainException('You cannot delete a role you hold.');
        }

        DB::transaction(function () use ($role, $actor): void {
            AuditLog::record($role, 'deleted', [
                'name' => $role->name,
                'key' => $role->key,
                'permissions' => $role->permissions()->pluck('name')->sort()->values()->all(),
                'holders' => $role->users()->count(),
            ], null);

            $role->delete();
            Log::info('identity.role_deleted', ['role_id' => $role->id, 'actor_id' => $actor->id]);
            StaffAccessService::invalidateDecisions();
        });
    }

    /**
     * Gives a built-in role back the immutable key it never received because an administrator renamed
     * it before role keys existed (Client #1 decision D3; migration 2026_09_26_204338 keys roles by
     * their seeded name). Platform console only — never offered in the panel: the chro key carries
     * every permission. The caller authorises the platform operator.
     *
     * Additive only. The role keeps its name and everything it holds, and receives what it would
     * have received under its key: CHRO every permission (CHRO holds them all); another built-in key
     * the Phase 4–8.5 grants, which the migrations made by role name. A permission an administrator
     * removed before those phases stays removed.
     *
     * @return list<string> the permissions added
     */
    public function restoreBuiltInRoleKey(Role $role, string $key, string $reason): array
    {
        $builtIn = RolePermissionSeeder::defaultRolePermissions();

        if (trim($reason) === '') {
            throw new DomainException('A reason is required to restore a role key.');
        }

        if (! array_key_exists($key, $builtIn)) {
            throw new DomainException("{$key} is not a built-in role key (".implode(', ', array_keys($builtIn)).').');
        }

        return DB::transaction(function () use ($role, $key, $builtIn, $reason): array {
            /** @var Role $locked */
            $locked = Role::query()->forCurrentTenant()->whereKey($role->id)->lockForUpdate()->firstOrFail();

            if ($locked->key !== null) {
                throw new DomainException("This role already has the key {$locked->key}; a role key never changes.");
            }

            if (Role::query()->forCurrentTenant()->where('key', $key)->lockForUpdate()->exists()) {
                throw new DomainException("Another role already holds the key {$key}.");
            }

            $wanted = $key === config('identity.chro_role', 'chro')
                ? $builtIn[$key]
                : collect(self::PHASE_GRANTS)->flatMap(fn (array $grants): array => $grants[$key] ?? [])->unique()->values()->all();
            $missing = Permission::query()->where('guard_name', 'web')->whereIn('name', $wanted)
                ->whereNotIn('id', $locked->permissions()->pluck('id'))->orderBy('name')->get();
            $protected = in_array($key, config('identity.protected_roles', []), true);

            $locked->forceFill(['key' => $key, 'is_protected' => $protected])->save();

            if ($missing->isNotEmpty()) {
                $locked->givePermissionTo($missing);
            }

            $added = $missing->pluck('name')->values()->all();
            AuditLog::record($locked, 'role_key_restored', ['key' => null, 'is_protected' => false], ['key' => $key, 'is_protected' => $protected, 'permissions_added' => $added], $reason);
            Log::warning('identity.role_key_restored', ['role_id' => $locked->id, 'key' => $key, 'permissions_added' => count($added)]);
            StaffAccessService::invalidateDecisions();

            return $added;
        });
    }

    private const string CUSTOM_KEY_PREFIX = 'custom_';

    /**
     * The grants the Phase 4–8.5 permission migrations made to built-in roles by name.
     */
    private const array PHASE_GRANTS = [
        RolePermissionSeeder::PHASE_4_ROLE_PERMISSIONS, RolePermissionSeeder::PHASE_5_ROLE_PERMISSIONS, RolePermissionSeeder::PHASE_6_ROLE_PERMISSIONS,
        RolePermissionSeeder::PHASE_7_ROLE_PERMISSIONS, RolePermissionSeeder::PHASE_8_1_ROLE_PERMISSIONS, RolePermissionSeeder::PHASE_8_2_ROLE_PERMISSIONS,
        RolePermissionSeeder::PHASE_8_3_ROLE_PERMISSIONS, RolePermissionSeeder::PHASE_8_4_ROLE_PERMISSIONS, RolePermissionSeeder::PHASE_8_5_ROLE_PERMISSIONS,
        RolePermissionSeeder::OFFER_LETTER_ROLE_PERMISSIONS, RolePermissionSeeder::JOINER_ASSET_ROLE_PERMISSIONS,
    ];

    /**
     * The roles $actor may grant: every permission of the role held by $actor, and protected
     * roles only by their holders.
     *
     * @return Collection<int, Role>
     */
    public function grantableRoles(User $actor): Collection
    {
        return Role::query()->forCurrentTenant()->with('permissions')->orderBy('name')->get()->filter(fn (Role $role) => $this->canGrant($actor, $role))->values();
    }

    public function canGrant(User $actor, Role $role): bool
    {
        if ($role->is_protected && ! $actor->hasRole($role)) {
            return false;
        }

        $held = $actor->getAllPermissions()->pluck('name');

        return $role->permissions->pluck('name')->diff($held)->isEmpty();
    }

    public function assertCanGrant(User $actor, Role $role): void
    {
        if ($role->is_protected && ! $actor->hasRole($role)) {
            $this->refuseProtected($role, $actor, 'grant');
        }

        if (! $this->canGrant($actor, $role->loadMissing('permissions'))) {
            throw new DomainException("You cannot grant the {$role->name} role: it carries permissions you do not hold.");
        }
    }

    /**
     * The key of a role made on the Roles page: custom_ and its name in small letters joined by underscores (Hiring
     * Manager → custom_hiring_manager), with _2, _3 … when this client already has that key. The prefix keeps a custom
     * role off every built-in key (chro, manager …), today's and later ones, so naming a role "CHRO" never gives it what
     * that key means. Migration 2026_12_23_100000 gives older roles their key the same way.
     */
    private function customRoleKey(string $name): string
    {
        $base = self::CUSTOM_KEY_PREFIX.(rtrim(substr(Str::slug($name, '_'), 0, 40), '_') ?: 'role');
        $key = $base;

        for ($suffix = 2; Role::query()->forCurrentTenant()->where('key', $key)->exists(); $suffix++) {
            $key = "{$base}_{$suffix}";
        }

        return $key;
    }

    private function assertCanManageRoles(User $actor): void
    {
        if (! $actor->can('roles.manage')) {
            throw new DomainException('Managing roles needs the roles.manage permission.');
        }
    }

    /**
     * @param  Collection<int, Permission>  $permissions
     */
    private function assertHoldsPermissions(User $actor, Collection $permissions, string $what): void
    {
        $missing = $permissions->pluck('name')->diff($actor->getAllPermissions()->pluck('name'));

        if ($missing->isNotEmpty()) {
            throw new DomainException("You cannot {$what} permissions you do not hold yourself ({$missing->sort()->implode(', ')}).");
        }
    }

    /**
     * @param  array<int, int|string>  $ids
     * @return Collection<int, Permission>
     */
    private function permissions(array $ids): Collection
    {
        /** @var class-string<Permission> $model */
        $model = config('permission.models.permission');

        return $model::query()->whereKey(array_map('intval', $ids))->get();
    }

    private function refuseProtected(Role $role, User $actor, string $attempt, ?string $message = null): never
    {
        AuditLog::record($role, 'protected_role_refused', null, ['attempt' => $attempt, 'role_key' => $role->key, 'by_user_id' => $actor->id]);
        Log::warning('identity.protected_role_refused', ['role_id' => $role->id, 'attempt' => $attempt, 'actor_id' => $actor->id]);

        throw new DomainException($message ?? "Only a holder of the {$role->name} role can {$attempt} it.");
    }
}
