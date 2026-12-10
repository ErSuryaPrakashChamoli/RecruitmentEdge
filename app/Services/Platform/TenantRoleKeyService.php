<?php

namespace App\Services\Platform;

use App\Enums\PlatformCapability;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Identity\RoleAssignmentService;
use App\Services\Tenancy\TenantContext;
use DomainException;

/**
 * Client #1 decision D3 (b): the platform side of giving a renamed built-in role its key back —
 * authorise the platform administrator, check the typed confirmation, attribute the audit to the
 * operator, then let RoleAssignmentService (the only writer of roles) restore the key inside the
 * tenant. Thin, like TenantAdministrationService: no rule of its own beyond the confirmation.
 */
class TenantRoleKeyService
{
    public function __construct(
        private readonly PlatformAuthorization $authorization,
        private readonly RoleAssignmentService $roles,
    ) {}

    /**
     * @return list<string> the permissions added
     */
    public function restore(Tenant $tenant, int $roleId, string $key, string $confirmName, string $reason, ?User $operator): array
    {
        $operator = $this->authorization->authorize($operator, PlatformCapability::TenantsManage);

        return TenantContext::current()->run($tenant, function () use ($roleId, $key, $confirmName, $reason, $operator): array {
            $role = Role::query()->forCurrentTenant()->whereKey($roleId)->first() ?? throw new DomainException('No such role in this tenant.');

            if ($confirmName !== $role->name) {
                throw new DomainException("To confirm, type the role's current name exactly: {$role->name}");
            }

            return AuditLog::asPlatformOperator($operator, fn (): array => $this->roles->restoreBuiltInRoleKey($role, $key, $reason));
        });
    }
}
