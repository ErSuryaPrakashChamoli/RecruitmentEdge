<?php

namespace App\Services\Platform;

use App\Enums\PlatformCapability;
use App\Enums\PlatformEventSeverity;
use App\Enums\PlatformRole;
use App\Models\AuditLog;
use App\Models\PlatformOperator;
use App\Models\User;
use App\Services\Tenancy\TenantContext;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Programme Phase 2 (PB-005): the platform team, managed by an owner (platform.team.manage) in the
 * panel instead of on the command line — the same PlatformAccess grant and revoke, now attributed
 * to the owner who decided (actor kind platform) and announced in the platform event feed.
 *
 * Rules: nobody changes their own platform roles; the last owner is never removed (owners are
 * locked and re-checked in one transaction, so two owners removing each other leave one). A new
 * member's identity has no usable password: they choose one with "Forgot password" on the platform
 * sign-in, then enrol MFA, which the platform panel requires. A platform role never grants anything
 * inside a tenant.
 */
class PlatformTeamService
{
    public function __construct(
        private readonly PlatformAuthorization $authorization,
        private readonly PlatformAccess $access,
        private readonly PlatformEvents $events,
    ) {}

    /**
     * Grants $role to the identity with $email, creating that identity when there is none.
     */
    public function add(string $email, string $name, PlatformRole $role, string $reason, User $operator): PlatformOperator
    {
        $this->authorization->authorize($operator, PlatformCapability::TeamManage);
        $email = User::normaliseEmail($email);

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new DomainException('A valid email address is required.');
        }

        $member = TenantContext::current()->runWithoutTenant(fn (): User => DB::transaction(function () use ($email, $name, $operator): User {
            $existing = User::query()->whereEmailIs($email)->lockForUpdate()->first();

            if ($existing !== null) {
                return $existing;
            }

            $user = User::query()->forceCreate([
                'name' => mb_substr(trim($name) ?: Str::before($email, '@'), 0, 255),
                'email' => $email,
                // Unusable until they set their own through "Forgot password" — nobody else ever knows it.
                'password' => Str::password(64),
            ]);

            AuditLog::asPlatformOperator($operator, fn () => AuditLog::record($user, 'identity_created', null, ['source' => 'platform_team']));

            return $user;
        }));

        return $this->grant($member, $role, $reason, $operator);
    }

    public function grant(User $member, PlatformRole $role, string $reason, User $operator): PlatformOperator
    {
        $this->authorization->authorize($operator, PlatformCapability::TeamManage);
        $this->assertNotSelf($member, $operator);

        if ($member->disabled_at !== null) {
            throw new DomainException('This identity is disabled: enable it before granting a platform role.');
        }

        $operatorRecord = AuditLog::asPlatformOperator($operator, fn (): PlatformOperator => $this->access->grant($member, $role, $reason));
        $this->events->record('team.role_granted', $role->isPrivileged() ? PlatformEventSeverity::Warning : PlatformEventSeverity::Info, "{$role->label()} granted to {$member->email}", null, ['user_id' => $member->getKey(), 'role' => $role->value, 'operator_user_id' => $operator->getKey()]);

        return $operatorRecord;
    }

    public function revoke(User $member, PlatformRole $role, string $reason, User $operator): void
    {
        $this->authorization->authorize($operator, PlatformCapability::TeamManage);
        $this->assertNotSelf($member, $operator);

        AuditLog::asPlatformOperator($operator, fn () => TenantContext::current()->runWithoutTenant(fn () => DB::transaction(function () use ($member, $role, $reason, $operator): void {
            if ($role === PlatformRole::Owner) {
                $owners = PlatformOperator::query()->where('role', PlatformRole::Owner->value)->whereNull('revoked_at')->orderBy('id')->lockForUpdate()->pluck('user_id');

                // Re-checked under the lock: an owner removed a moment ago can no longer remove anyone.
                if (! $owners->contains($operator->getKey())) {
                    throw new DomainException('Only a platform owner can remove an owner.');
                }

                if ($owners->reject(fn (int $userId): bool => $userId === (int) $member->getKey())->isEmpty()) {
                    throw new DomainException('The last platform owner cannot be removed.');
                }
            }

            $this->access->revoke($member, $role, $reason);
        })));

        $this->events->record('team.role_revoked', $role->isPrivileged() ? PlatformEventSeverity::Warning : PlatformEventSeverity::Info, "{$role->label()} revoked from {$member->email}", null, ['user_id' => $member->getKey(), 'role' => $role->value, 'operator_user_id' => $operator->getKey()]);
    }

    private function assertNotSelf(User $member, User $operator): void
    {
        if ((int) $member->getKey() === (int) $operator->getKey()) {
            throw new DomainException('Nobody changes their own platform roles: ask another owner.');
        }
    }
}
