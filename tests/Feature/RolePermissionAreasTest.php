<?php

use App\Filament\Resources\Roles\Pages\CreateRole;
use App\Filament\Resources\Roles\Pages\EditRole;
use App\Filament\Resources\Roles\Pages\ViewRole;
use App\Filament\Support\PermissionGuide;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    actingAs(User::factory()->create()->assignRole('chro'));
});

function rolePermissionAreasId(string $name): string
{
    return (string) Permission::findByName($name, 'web')->id;
}

test('every permission the application creates is described in exactly one area', function (): void {
    $described = array_merge(...array_values(array_map(fn (array $area): array => array_keys($area['permissions']), PermissionGuide::AREAS)));

    expect(Permission::query()->pluck('name')->filter(fn (string $name): bool => PermissionGuide::areaOf($name) === PermissionGuide::OTHER)->all())->toBe([])
        ->and($described)->toHaveCount(count(array_unique($described)));
});

test('the edit page ticks the role\'s permissions in their areas and counts them per area', function (): void {
    $role = Role::create(['name' => 'Auditor'])->givePermissionTo(['audit.view', 'reports.export']);

    Livewire::test(EditRole::class, ['record' => $role->getRouteKey()])
        ->assertSchemaStateSet([
            'permission_groups.access' => [rolePermissionAreasId('audit.view')],
            'permission_groups.performance' => [rolePermissionAreasId('reports.export')],
            'permission_groups.offers' => [],
        ])
        ->assertSee('Read the record of who changed what, and when.')
        ->assertSee('1 of 5 given')
        ->assertSee('1 of 4 given')
        ->assertSee('2 of '.count(RolePermissionSeeder::PERMISSIONS).' given')
        ->assertSee('None given')
        ->set('data.permission_groups.access', [rolePermissionAreasId('audit.view'), rolePermissionAreasId('access.review')])
        ->assertSee('2 of 5 given')
        ->assertSee('3 of '.count(RolePermissionSeeder::PERMISSIONS).' given');
});

test('saving the role gives it exactly the permissions ticked across all areas', function (): void {
    $role = Role::create(['name' => 'Coordinator'])->givePermissionTo(['audit.view', 'reports.export']);

    Livewire::test(EditRole::class, ['record' => $role->getRouteKey()])
        ->set('data.permission_groups.access', [])
        ->set('data.permission_groups.interviews', [rolePermissionAreasId('interviews.manage')])
        ->set('data.permission_groups.offers', [rolePermissionAreasId('offers.manage'), rolePermissionAreasId('compensation.view')])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($role->fresh()->permissions->pluck('name')->sort()->values()->all())
        ->toBe(['compensation.view', 'interviews.manage', 'offers.manage', 'reports.export']);
});

test('a new role gets the permissions ticked in several areas', function (): void {
    Livewire::test(CreateRole::class)
        ->fillForm([
            'name' => 'Interview Coordinator',
            'permission_groups' => [
                'interviews' => [rolePermissionAreasId('interviews.manage')],
                'candidates' => [rolePermissionAreasId('candidates.viewAny')],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Role::query()->where('name', 'Interview Coordinator')->sole()->permissions->pluck('name')->sort()->values()->all())
        ->toBe(['candidates.viewAny', 'interviews.manage']);
});

test('the view page shows the role\'s permissions ticked', function (): void {
    $role = Role::create(['name' => 'Payroll Viewer'])->givePermissionTo(['compensation.view']);

    Livewire::test(ViewRole::class, ['record' => $role->getRouteKey()])
        ->assertSchemaStateSet(['permission_groups.offers' => [rolePermissionAreasId('compensation.view')]])
        ->assertSee('1 of 4 given');
});

test('a permission the guide does not describe still shows under Other and can be given', function (): void {
    $undescribed = Permission::create(['name' => 'reports.schedule', 'guard_name' => 'web']);
    Role::byKeyOrFail('chro')->givePermissionTo($undescribed);
    $role = Role::create(['name' => 'Scheduler']);

    Livewire::test(EditRole::class, ['record' => $role->getRouteKey()])
        ->assertSee('Other')
        ->assertSee('reports.schedule')
        ->set('data.permission_groups.other', [(string) $undescribed->id])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($role->fresh()->hasPermissionTo('reports.schedule'))->toBeTrue();
});

test('the protected role\'s permission areas cannot be changed', function (): void {
    actingAs(User::factory()->create()->assignRole(Role::create(['name' => 'Role Admin'])->givePermissionTo('roles.manage')));

    Livewire::test(EditRole::class, ['record' => Role::byKeyOrFail('chro')->getRouteKey()])
        ->assertFormFieldIsDisabled('permission_groups.access')
        ->assertSee('This role is protected: its permissions cannot be changed here.');
});
