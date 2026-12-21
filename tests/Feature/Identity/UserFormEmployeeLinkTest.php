<?php

use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    $this->chroEmployee = Employee::factory()->create();
    $this->chro = User::factory()->create(['employee_id' => $this->chroEmployee->id])->assignRole('chro');
    $this->employee = Employee::factory()->reportingTo($this->chroEmployee)->create();
    $this->member = User::factory()->create(['employee_id' => $this->employee->id])->assignRole('recruiter');
    actingAs($this->chro);
});

test('a saved employee link is shown when the login is opened again', function (string $page): void {
    Livewire::test($page, ['record' => $this->member->getRouteKey()])
        ->assertSchemaStateSet([
            'employee_id' => $this->employee->id,
            'roles' => [(string) $this->member->roles()->sole()->id],
        ]);
})->with(['edit' => EditUser::class, 'view' => ViewUser::class]);

test('saving another change keeps the employee link', function (): void {
    Livewire::test(EditUser::class, ['record' => $this->member->getRouteKey()])
        ->fillForm(['name' => 'Huda Ansari'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->member->fresh()->name)->toBe('Huda Ansari')
        ->and($this->member->fresh()->employee_id)->toBe($this->employee->id)
        ->and(AuditLog::query()->where('action', 'employee_linked')->exists())->toBeFalse();
});

test('an employee chosen for a login without one is still there on the next edit', function (): void {
    $unlinked = User::factory()->create()->assignRole('recruiter');
    $employee = Employee::factory()->reportingTo($this->chroEmployee)->create();

    Livewire::test(EditUser::class, ['record' => $unlinked->getRouteKey()])
        ->assertSchemaStateSet(['employee_id' => null])
        ->fillForm(['employee_id' => $employee->id])
        ->call('save')
        ->assertHasNoFormErrors();

    Livewire::test(EditUser::class, ['record' => $unlinked->getRouteKey()])
        ->assertSchemaStateSet(['employee_id' => $employee->id]);
});

test('the employee link changes when another employee is chosen, or is cleared, on purpose', function (): void {
    $other = Employee::factory()->reportingTo($this->chroEmployee)->create();

    Livewire::test(EditUser::class, ['record' => $this->member->getRouteKey()])
        ->fillForm(['employee_id' => $other->id])
        ->call('save')
        ->assertHasNoFormErrors();
    expect($this->member->fresh()->employee_id)->toBe($other->id);

    Livewire::test(EditUser::class, ['record' => $this->member->getRouteKey()])
        ->fillForm(['employee_id' => null])
        ->call('save')
        ->assertHasNoFormErrors();
    expect($this->member->fresh()->employee_id)->toBeNull();
});

test('a login linked to an employee record deleted since can still be edited, and keeps the link', function (): void {
    Employee::withoutEvents(fn () => $this->employee->delete());

    Livewire::test(EditUser::class, ['record' => $this->member->getRouteKey()])
        ->fillForm(['name' => 'Huda Ansari'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->member->fresh()->name)->toBe('Huda Ansari')
        ->and($this->member->fresh()->employee_id)->toBe($this->employee->id);
});
