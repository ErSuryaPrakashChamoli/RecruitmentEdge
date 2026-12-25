<?php

namespace App\Services\Identity;

use App\Enums\AccessState;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Tenancy\TenantContext;
use Closure;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Phase 8.4: who must use MFA, and the audited MFA lifecycle.
 *
 * MFA (an authenticator app, with recovery codes) is required for the roles in
 * identity.mfa.required_roles (by key: CHRO, VP HR, Manager), for anyone holding a permission in
 * identity.mfa.privileged_permissions, and (SaaS-2) for every member of a tenant whose own policy
 * requires it (tenants.mfa_required) — switched on platform-wide by identity.mfa.enforce. The
 * requirement is the identity's: required in one tenant means required everywhere it signs in.
 * A person who must use MFA may turn their authenticator off only to change to a new one (password
 * and code checked, StaffAppAuthentication): they enrol again before any other page opens. An
 * administrator can also reset it (the person then enrols again at their next sign-in).
 */
class MfaService
{
    /**
     * Set while an administrator resets someone's MFA, so the model allows clearing it.
     */
    public static bool $resetting = false;

    /**
     * Set while someone turns their own authenticator off to change to a new one.
     */
    private static bool $replacing = false;

    public function __construct(
        private readonly AuthorityGuard $authority,
        private readonly SessionRevocationService $sessions,
    ) {}

    public function isEnforced(): bool
    {
        return (bool) config('identity.mfa.enforce');
    }

    /**
     * Whether $user's roles or permissions require MFA (regardless of the enforcement switch).
     */
    public function isRequiredFor(User $user): bool
    {
        return $this->requirementsOf(new Collection([$user]))[$user->getKey()];
    }

    /**
     * isRequiredFor() for everybody on a list, with the same few queries for one person as for a page of them.
     *
     * @param  Collection<int, User>  $users
     * @return array<int, bool> by user id
     */
    public function requirementsOf(Collection $users): array
    {
        // SaaS-1: MFA belongs to the identity, so it is required when any tenant the person holds
        // a role in requires it. A member of the current tenant only: that tenant's (eager-loadable)
        // roles are the whole answer.
        [$here, $elsewhere] = $users->partition(fn (User $user): bool => $user->belongsOnlyToCurrentTenant());
        $requiredElsewhere = $this->requiredInAnyTenant($elsewhere->map(fn (User $user): mixed => $user->getKey())->values()->all());

        return $here->mapWithKeys(fn (User $user): array => [$user->getKey() => $this->requiredInCurrentTenant($user)])->all()
            + $elsewhere->mapWithKeys(fn (User $user): array => [$user->getKey() => in_array($user->getKey(), $requiredElsewhere, true)])->all();
    }

    private function requiredInCurrentTenant(User $user): bool
    {
        // SaaS-2: a tenant may require MFA of every member (its policy, TenantSecurityPolicyService).
        if (TenantContext::current()->tenant()?->mfa_required) {
            return true;
        }

        $roleKeys = $user->roles->pluck('key')->filter()->all();

        if (array_intersect($roleKeys, (array) config('identity.mfa.required_roles', [])) !== []) {
            return true;
        }

        return array_intersect($user->getAllPermissions()->pluck('name')->all(), (array) config('identity.mfa.privileged_permissions', [])) !== [];
    }

    /**
     * Which of these people any of their tenants requires MFA of: by its policy for all its Active members
     * (SaaS-2), or by a role or permission they hold there. Read across tenants on purpose: the stricter
     * requirement always wins, so entering or switching to a tenant without the policy can never waive it,
     * and tenant-less pages (profile, MFA set-up) have no team scope, where a team-scoped read would waive it.
     *
     * @param  list<int>  $userIds
     * @return list<int>
     */
    private function requiredInAnyTenant(array $userIds): array
    {
        $morphClass = (new User)->getMorphClass();
        $privileged = (array) config('identity.mfa.privileged_permissions', []);

        $rules = [
            fn (array $ids) => DB::table('tenant_memberships')
                ->join('tenants', 'tenants.id', '=', 'tenant_memberships.tenant_id')
                ->whereIn('tenant_memberships.user_id', $ids)
                ->where('tenant_memberships.status', AccessState::Active->value)
                ->where('tenants.mfa_required', true)
                ->pluck('tenant_memberships.user_id'),
            fn (array $ids) => DB::table('model_has_roles')
                ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                ->where('model_has_roles.model_type', $morphClass)
                ->whereIn('model_has_roles.model_id', $ids)
                ->whereIn('roles.key', (array) config('identity.mfa.required_roles', []))
                ->pluck('model_has_roles.model_id'),
            fn (array $ids) => DB::table('model_has_roles')
                ->join('role_has_permissions', 'role_has_permissions.role_id', '=', 'model_has_roles.role_id')
                ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
                ->where('model_has_roles.model_type', $morphClass)
                ->whereIn('model_has_roles.model_id', $ids)
                ->whereIn('permissions.name', $privileged)
                ->distinct()
                ->pluck('model_has_roles.model_id'),
            fn (array $ids) => DB::table('model_has_permissions')
                ->join('permissions', 'permissions.id', '=', 'model_has_permissions.permission_id')
                ->where('model_has_permissions.model_type', $morphClass)
                ->whereIn('model_has_permissions.model_id', $ids)
                ->whereIn('permissions.name', $privileged)
                ->pluck('model_has_permissions.model_id'),
        ];

        $required = [];

        foreach ($rules as $rule) {
            $undecided = array_values(array_diff($userIds, $required));

            if ($undecided === []) {
                break;
            }

            $required = [...$required, ...$rule($undecided)->map(fn (mixed $id): int => (int) $id)->unique()->all()];
        }

        return array_values($required);
    }

    public function isEnabledFor(User $user): bool
    {
        return filled($user->getAppAuthenticationSecret());
    }

    /**
     * Called by the User model whenever its MFA secret is saved.
     */
    public function secretChanged(User $user, bool $enabled): void
    {
        if (! $enabled && ! self::$resetting && ! self::$replacing && $this->isEnforced() && $this->isRequiredFor($user)) {
            AuditLog::record($user, 'mfa_disable_refused', null, null);
            Log::warning('identity.mfa_disable_refused', ['user_id' => $user->getKey()]);

            throw new DomainException('Multi-factor authentication is required for your role and cannot be turned off.');
        }

        if (! self::$resetting) {
            AuditLog::record($user, $enabled ? 'mfa_enabled' : 'mfa_disabled', null, ['method' => 'app']);
            Log::info('identity.mfa_'.($enabled ? 'enabled' : 'disabled'), ['user_id' => $user->getKey()]);
        }
    }

    /**
     * Runs the removal of a person's own authenticator, after their password and code were checked,
     * so secretChanged() allows (and audits) it for a role that requires MFA too.
     *
     * @param  Closure(): void  $remove
     */
    public function allowingReplacement(Closure $remove): void
    {
        self::$replacing = true;

        try {
            $remove();
        } finally {
            self::$replacing = false;
        }
    }

    public function recoveryCodesRegenerated(User $user): void
    {
        AuditLog::record($user, 'mfa_recovery_codes_regenerated', null, null);
        Log::info('identity.mfa_recovery_codes_regenerated', ['user_id' => $user->getKey()]);
    }

    /**
     * An administrator clears someone's MFA (lost device). They are signed out everywhere and
     * enrol again at their next sign-in.
     */
    public function resetFor(User $target, User $actor): void
    {
        // SaaS-2: MFA protects the identity in every tenant it belongs to — only an identity that
        // belongs to this tenant alone can have it reset here.
        $this->authority->assertCanManageCredentials($actor, $target, 'users.access.manage', 'You cannot change your own access.');

        $this->clearAuthenticator($target);

        $this->sessions->revokeAll($target, reason: 'mfa_reset');
        AuditLog::record($target, 'mfa_reset_by_admin', null, ['by_user_id' => $actor->id]);
        Log::info('identity.mfa_reset_by_admin', ['user_id' => $target->id, 'actor_id' => $actor->id]);
    }

    /**
     * Whoever runs the server clears someone's MFA (identity:reset-mfa), for when nobody who
     * could use resetFor() can sign in, such as the only CHRO having lost the phone. MFA belongs
     * to the identity, so this acts for every tenant at once, outside any tenant, and is audited
     * in each tenant the person is an active member of, with the reason. Returns false, changing
     * nothing, when the person has no authenticator to clear.
     */
    public function resetFromServer(User $target, string $reason): bool
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new DomainException('A reason is required.');
        }

        if (! $this->isEnabledFor($target)) {
            return false;
        }

        TenantContext::current()->runWithoutTenant(function () use ($target, $reason): void {
            $this->clearAuthenticator($target);

            $this->sessions->revokeAll($target, reason: 'mfa_reset');
            AuditLog::record($target, 'mfa_reset_from_server', null, null, mb_substr($reason, 0, 255));
            Log::notice('identity.mfa_reset_from_server', ['user_id' => $target->id]);
        });

        return true;
    }

    /**
     * Removes the secret and the recovery codes by a plain save, not saveAppAuthenticationSecret(),
     * so secretChanged() neither refuses it for a role that requires MFA nor audits it as the
     * person's own choice. $resetting stays set meanwhile, as resetFor() has always done.
     */
    private function clearAuthenticator(User $target): void
    {
        self::$resetting = true;

        try {
            $target->forceFill(['app_authentication_secret' => null, 'app_authentication_recovery_codes' => null, 'mfa_enabled_at' => null])->save();
        } finally {
            self::$resetting = false;
        }
    }
}
