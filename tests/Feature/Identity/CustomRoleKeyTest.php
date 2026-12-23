<?php

use App\Filament\Pages\SalaryApprovalLevelsPage;
use App\Filament\Resources\Roles\Pages\CreateRole;
use App\Models\Role;
use App\Models\SalaryApprovalLevel;
use App\Models\Tenant;
use App\Services\Identity\RoleAssignmentService;
use Database\Seeders\RolePermissionSeeder;
use Filament\Forms\Components\Repeater;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * A role made on the Roles page gets its key at once (custom_ and its name), so it can be chosen wherever roles are
 * picked by key, such as a salary approval level. Older roles get theirs from migration 2026_12_23_100000, except in a
 * client missing a built-in key, where one of them may be that built-in role renamed before keys existed.
 */
beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    $this->chro = staffMember('chro');
    $this->actingAs($this->chro);
    $this->roles = app(RoleAssignmentService::class);
});

/**
 * A role of another client, written straight to the table.
 */
function customRoleKeyInsert(Tenant $tenant, string $name, ?string $key): void
{
    DB::table('roles')->insert(['tenant_id' => $tenant->id, 'name' => $name, 'key' => $key, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
}

test('a role made on the Roles page gets a key and can be chosen at a salary approval level', function (): void {
    $undo = Repeater::fake();

    Livewire::test(CreateRole::class)
        ->fillForm(['name' => 'Hiring Manager'])
        ->call('create')
        ->assertHasNoFormErrors();

    Livewire::test(SalaryApprovalLevelsPage::class)
        ->fillForm(['levels' => [['name' => 'Hiring managers', 'approver' => 'role', 'role_key' => 'custom_hiring_manager']]])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified('Levels saved');

    expect(Role::query()->forCurrentTenant()->where('name', 'Hiring Manager')->sole()->key)->toBe('custom_hiring_manager')
        ->and(SalaryApprovalLevel::query()->sole()->role_key)->toBe('custom_hiring_manager');

    $undo();
});

test('a new role never takes a built-in key or one its client already has, and fits the key column', function (): void {
    customRoleKeyInsert(Tenant::factory()->create(), 'Hiring Manager', 'custom_hiring_manager');

    $keys = collect(['Assistant Manager', 'Hiring Manager', 'Hiring-Manager', '!!!', 'Regional Talent Acquisition Partner, Goa West'])
        ->map(fn (string $name): ?string => $this->roles->createRole($name, [], $this->chro)->key)
        ->all();

    expect($keys)->toBe(['custom_assistant_manager', 'custom_hiring_manager', 'custom_hiring_manager_2', 'custom_role', 'custom_regional_talent_acquisition_partner_goa'])
        ->and(Role::byKeyOrFail('assistant_manager')->name)->toBe('assistant_manager');
});

test('the upgrade gives older roles a key the same way, but not in a client missing a built-in key', function (): void {
    $this->roles->createRole('Hiring Manager', [], $this->chro);
    $older = Role::create(['name' => 'Hiring-Manager']);
    $beta = Tenant::factory()->create();

    foreach (['vp_hr', 'manager', 'assistant_manager', 'recruiter', 'employee'] as $key) {
        customRoleKeyInsert($beta, $key, $key);
    }

    // Beta's CHRO was renamed before keys existed: only identity:restore-role-key may key it.
    customRoleKeyInsert($beta, 'Chief People Officer', null);
    customRoleKeyInsert($beta, 'Sourcer', null);

    (require database_path('migrations/2026_12_23_100000_give_custom_roles_a_key.php'))->up();

    expect($older->fresh()->key)->toBe('custom_hiring_manager_2')
        ->and(DB::table('roles')->where('tenant_id', $beta->id)->whereNull('key')->orderBy('name')->pluck('name')->all())->toBe(['Chief People Officer', 'Sourcer']);
});
