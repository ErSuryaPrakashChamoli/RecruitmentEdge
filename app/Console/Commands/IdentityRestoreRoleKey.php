<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Models\User;
use App\Services\Platform\TenantRoleKeyService;
use DomainException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Client #1 decision D3 (b): gives a built-in role that was renamed before role keys existed its
 * immutable key back (chro, vp_hr, …), as a named platform administrator, with the role's current
 * name typed to confirm. Additive and audited (TenantRoleKeyService → RoleAssignmentService).
 * Run only on an owner's recorded decision; identity:audit shows which keys are missing.
 */
#[Signature('identity:restore-role-key
    {tenant : The tenant slug}
    {role : The role id}
    {key : The built-in key: chro, vp_hr, manager, assistant_manager, recruiter or employee}
    {--confirm= : The role\'s current name, typed to confirm}
    {--operator= : The platform administrator\'s email}
    {--reason= : Why (the owner\'s decision)}')]
#[Description('Give a renamed built-in role its key back (platform; Client #1 decision D3)')]
class IdentityRestoreRoleKey extends Command
{
    public function handle(TenantRoleKeyService $roleKeys): int
    {
        $tenant = Tenant::query()->where('slug', (string) $this->argument('tenant'))->first();

        if ($tenant === null) {
            $this->error('No such tenant.');

            return self::FAILURE;
        }

        $operator = User::query()->where('email', strtolower(trim((string) $this->option('operator'))))->first();

        try {
            $added = $roleKeys->restore($tenant, (int) $this->argument('role'), (string) $this->argument('key'), (string) $this->option('confirm'), (string) $this->option('reason'), $operator);
        } catch (DomainException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Key '.$this->argument('key').' restored; '.count($added).' permission(s) added.');

        return self::SUCCESS;
    }
}
