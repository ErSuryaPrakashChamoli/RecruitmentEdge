<?php

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Platform\PlatformWorld;

/*
 * Client #1 decision D3 (b): a built-in role an administrator renamed before role keys existed comes
 * through the upgrade without its key — for CHRO also without protection and most permissions (Stage A
 * R4). A platform administrator gives it its key back from the console, on the owner's decision:
 * audited, additive only, and only for a role without a key whose key no other role holds.
 */
beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    $this->platform = PlatformWorld::build($this->tenant);
    $this->chro = User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('chro');
});

/**
 * The state Stage A R4 ends in: the built-in role renamed, without its key or protection.
 */
function restoreRoleKeyRenamed(int $tenantId, string $key, string $name): Role
{
    $role = Role::byKey($key);
    DB::table('roles')->where('tenant_id', $tenantId)->where('id', $role->id)->update(['name' => $name, 'key' => null, 'is_protected' => false]);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    return Role::query()->findOrFail($role->id);
}

function restoreRoleKeyCommand(object $test, int $roleId, string $key, string $confirm, string $reason = 'Owner decision D3', ?string $operator = null): mixed
{
    return $test->artisan('identity:restore-role-key', [
        'tenant' => 'acme', 'role' => $roleId, 'key' => $key,
        '--confirm' => $confirm, '--reason' => $reason, '--operator' => $operator ?? $test->platform->administrator->email,
    ]);
}

test('a platform administrator gives a renamed CHRO role its key back: protected, every permission, audited, and identity:audit is clean again', function (): void {
    $role = restoreRoleKeyRenamed($this->tenant->id, 'chro', 'Chief HR Officer');
    $kept = Permission::query()->where('guard_name', 'web')->orderBy('id')->limit(34)->pluck('id');
    DB::table('role_has_permissions')->where('role_id', $role->id)->whereNotIn('permission_id', $kept)->delete();
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->artisan('identity:audit')->expectsOutputToContain('protected_role_missing')->expectsOutputToContain('no_effective_chro')->assertFailed();

    restoreRoleKeyCommand($this, $role->id, 'chro', 'Chief HR Officer')->assertSuccessful();

    $role = Role::query()->findOrFail($role->id);
    $audit = AuditLog::query()->where('action', 'role_key_restored')->sole();

    expect($role->key)->toBe('chro')
        ->and($role->is_protected)->toBeTrue()
        ->and($role->name)->toBe('Chief HR Officer')
        ->and($role->permissions()->pluck('name')->sort()->values()->all())->toBe(collect(RolePermissionSeeder::PERMISSIONS)->sort()->values()->all())
        ->and($audit->reason)->toBe('Owner decision D3')
        ->and($audit->actor_kind)->toBe('platform')
        ->and($audit->user_id)->toBe($this->platform->administrator->id)
        ->and($audit->changes['key'])->toBe('chro')
        ->and(count($audit->changes['permissions_added']))->toBe(count(RolePermissionSeeder::PERMISSIONS) - 34);

    $this->artisan('identity:audit')->doesntExpectOutputToContain('protected_role_missing')->doesntExpectOutputToContain('no_effective_chro');
});

test('a renamed built-in role gets back what the migrations would have given it under its key, and an administrator\'s earlier revocation stays revoked', function (): void {
    $phaseGrants = collect([
        RolePermissionSeeder::PHASE_4_ROLE_PERMISSIONS, RolePermissionSeeder::PHASE_5_ROLE_PERMISSIONS, RolePermissionSeeder::PHASE_6_ROLE_PERMISSIONS,
        RolePermissionSeeder::PHASE_7_ROLE_PERMISSIONS, RolePermissionSeeder::PHASE_8_1_ROLE_PERMISSIONS, RolePermissionSeeder::PHASE_8_2_ROLE_PERMISSIONS,
        RolePermissionSeeder::PHASE_8_3_ROLE_PERMISSIONS, RolePermissionSeeder::PHASE_8_4_ROLE_PERMISSIONS, RolePermissionSeeder::PHASE_8_5_ROLE_PERMISSIONS,
    ])->flatMap(fn (array $map): array => $map['vp_hr'] ?? [])->unique();
    $revokedByAdmin = collect(RolePermissionSeeder::defaultRolePermissions()['vp_hr'])->diff($phaseGrants)->first();
    $missedPhaseGrant = RolePermissionSeeder::PHASE_5_ROLE_PERMISSIONS['vp_hr'][0];

    $role = restoreRoleKeyRenamed($this->tenant->id, 'vp_hr', 'HR Director');
    DB::table('role_has_permissions')->where('role_id', $role->id)->whereIn('permission_id', Permission::query()->whereIn('name', [$revokedByAdmin, $missedPhaseGrant])->pluck('id'))->delete();
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    restoreRoleKeyCommand($this, $role->id, 'vp_hr', 'HR Director')->assertSuccessful();

    $permissions = Role::query()->findOrFail($role->id)->permissions()->pluck('name');

    expect(Role::query()->findOrFail($role->id))->key->toBe('vp_hr')->is_protected->toBeFalse()
        ->and($permissions->contains($missedPhaseGrant))->toBeTrue()
        ->and($permissions->contains($revokedByAdmin))->toBeFalse();
});

test('refused, and nothing changes: not a built-in key, a key another role holds, a role that already has a key, a wrong confirmation, no reason, not a platform administrator, an unknown role', function (): void {
    $custom = Role::query()->create(['name' => 'Sourcer', 'guard_name' => 'web']);
    $vpHr = Role::byKey('vp_hr');

    restoreRoleKeyCommand($this, $custom->id, 'superuser', 'Sourcer')->expectsOutputToContain('not a built-in role key')->assertFailed();
    restoreRoleKeyCommand($this, $custom->id, 'vp_hr', 'Sourcer')->expectsOutputToContain('already holds the key')->assertFailed();
    restoreRoleKeyCommand($this, $vpHr->id, 'manager', $vpHr->name)->expectsOutputToContain('already has the key')->assertFailed();
    restoreRoleKeyCommand($this, $custom->id, 'chro', 'Recruiter')->expectsOutputToContain('confirm')->assertFailed();
    restoreRoleKeyCommand($this, $custom->id, 'chro', 'Sourcer', reason: ' ')->expectsOutputToContain('reason')->assertFailed();
    restoreRoleKeyCommand($this, $custom->id, 'chro', 'Sourcer', operator: $this->chro->email)->expectsOutputToContain('platform capability')->assertFailed();
    restoreRoleKeyCommand($this, 999999, 'chro', 'Sourcer')->expectsOutputToContain('No such role')->assertFailed();

    expect($custom->fresh()->key)->toBeNull()
        ->and($custom->fresh()->is_protected)->toBeFalse()
        ->and(AuditLog::query()->where('action', 'role_key_restored')->exists())->toBeFalse();
});
