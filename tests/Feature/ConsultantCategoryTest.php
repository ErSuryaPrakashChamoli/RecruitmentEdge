<?php

use App\Filament\Resources\ConsultantCategories\ConsultantCategoryResource;
use App\Filament\Resources\ConsultantCategories\Pages\ManageConsultantCategories;
use App\Models\ConsultantCategory;
use App\Models\Employee;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

/*
 * The categories people are hired in (owner, 2026-12-23; every offer, employee or consultant, since 2026-12-24): kept by
 * whoever manages the offer letters, each with its target, chosen on the offer and listed in the letter's Annexure A. The
 * pay comes from the salary structure, so a category has no referral fee.
 */

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
});

function consultantCategoryManager(string $role = 'chro'): User
{
    return User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole($role);
}

test('whoever manages the letters adds a category with its target, and no referral fee', function (): void {
    actingAs(consultantCategoryManager());

    Livewire::test(ManageConsultantCategories::class)
        ->callAction('create', [
            'name' => 'silver partner',
            'description' => 'Individual lead partner',
            'target' => '25',
            'target_unit' => 'qualified leads',
            'target_period' => 'month',
            'qualifying_basis' => 'Leads logged in with consent',
            'sort_order' => 1,
        ])
        ->assertHasNoActionErrors();

    $category = ConsultantCategory::query()->sole();

    expect($category->name)->toBe('Silver Partner')
        ->and($category->targetInWords())->toBe('25 qualified leads per month')
        ->and($category->referral_fee)->toBeNull()
        ->and($category->is_active)->toBeTrue();
});

test('two categories of one organisation cannot have the same name', function (): void {
    actingAs(consultantCategoryManager());
    ConsultantCategory::factory()->create(['name' => 'Gold Partner']);

    Livewire::test(ManageConsultantCategories::class)
        ->callAction('create', [
            'name' => 'Gold Partner',
            'target' => '10',
            'target_unit' => 'loans',
            'target_period' => 'month',
            'qualifying_basis' => 'Disbursed loans',
            'sort_order' => 0,
        ])
        ->assertHasActionErrors(['name']);
});

test('a recruiter can neither open the categories nor add one', function (): void {
    actingAs(consultantCategoryManager('recruiter'));

    get(ConsultantCategoryResource::getUrl())->assertForbidden();
    expect(auth()->user()->can('create', ConsultantCategory::class))->toBeFalse();
});

test('a deactivated category is no longer offered, but an offer that has it keeps it', function (): void {
    actingAs(consultantCategoryManager());
    $silver = ConsultantCategory::factory()->create(['name' => 'Silver Partner']);
    $gold = ConsultantCategory::factory()->create(['name' => 'Gold Partner']);

    Livewire::test(ManageConsultantCategories::class)
        ->callAction(TestAction::make('deactivateConsultantCategory')->table($silver));

    expect($silver->fresh()->is_active)->toBeFalse()
        ->and(ConsultantCategory::options())->toBe([$gold->id => 'Gold Partner'])
        ->and(ConsultantCategory::options($silver->id))->toEqual([$gold->id => 'Gold Partner', $silver->id => 'Silver Partner']);
});

test('a category is never deleted', function (): void {
    $category = ConsultantCategory::factory()->create();

    expect(fn () => $category->delete())->toThrow(DomainException::class, 'deactivated, never deleted');
    expect($category->fresh())->not->toBeNull();
});

test('the letter lists the active categories in their place, then by name', function (): void {
    ConsultantCategory::factory()->create(['name' => 'Platinum', 'sort_order' => 3]);
    ConsultantCategory::factory()->create(['name' => 'Silver', 'sort_order' => 1]);
    ConsultantCategory::factory()->create(['name' => 'Bronze', 'sort_order' => 1]);
    ConsultantCategory::factory()->inactive()->create(['name' => 'Old', 'sort_order' => 0]);

    expect(ConsultantCategory::forLetters()->pluck('name')->all())->toBe(['Bronze', 'Silver', 'Platinum']);
});
