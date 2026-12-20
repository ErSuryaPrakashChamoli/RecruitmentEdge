<?php

use App\Enums\EmploymentType;
use App\Filament\Resources\Offers\Pages\EditOffer;
use App\Filament\Resources\Offers\Pages\ListOffers;
use App\Filament\Resources\RecruitmentRequisitions\Pages\CreateRecruitmentRequisition;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\Location;
use App\Models\Offer;
use App\Models\RecruitmentRequisition;
use App\Models\Shift;
use App\Models\User;
use App\Services\Billing\Money;
use App\Services\ClientCurrency;
use Database\Seeders\RolePermissionSeeder;
use Filament\Forms\Components\TextInput;
use Filament\Support\RawJs;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    actingAs(User::factory()->create()->assignRole('chro'));
});

/**
 * @return array<string, mixed>
 */
function rupeeRequisitionForm(string $from, string $upTo): array
{
    return [
        'department_id' => Department::factory()->create()->id,
        'designation_id' => Designation::factory()->create()->id,
        'location_id' => Location::factory()->create()->id,
        'shift_id' => Shift::factory()->create()->id,
        'openings' => 1,
        'employment_type' => EmploymentType::cases()[0]->value,
        'qualification' => 'Any Graduate',
        'experience_min' => 1,
        'experience_max' => 3,
        'salary_min' => $from,
        'salary_max' => $upTo,
        'skills' => ['Sales'],
        'hiring_manager_id' => Employee::factory()->create()->id,
        'target_joining_date' => now()->addMonth()->toDateString(),
    ];
}

test('amounts are written with Indian comma places', function (float $amount, int $decimals, string $written): void {
    expect(ClientCurrency::format($amount, $decimals))->toBe($written);
})->with([
    [999, 0, '₹999'],
    [200000, 0, '₹2,00,000'],
    [12345678.5, 2, '₹1,23,45,678.50'],
    [-150000, 2, '-₹1,50,000.00'],
]);

test('a billing amount in rupees is grouped the Indian way, another currency in thousands', function (): void {
    expect(Money::of(123456750, 'INR')->format())->toBe('INR 12,34,567.50')
        ->and(Money::of(99900, 'INR')->format())->toBe('INR 999.00')
        ->and(Money::of(123456750, 'USD')->format())->toBe('USD 1,234,567.50');
});

test('a budget typed with commas is checked and saved as a number', function (): void {
    Livewire::test(CreateRecruitmentRequisition::class)
        ->assertFormFieldExists('salary_min', fn (TextInput $field): bool => $field->getMask() instanceof RawJs)
        ->fillForm(rupeeRequisitionForm('2,00,000', '12,50,000'))
        ->call('create')
        ->assertHasNoFormErrors();

    expect(RecruitmentRequisition::query()->sole()->only(['salary_min', 'salary_max']))->toBe(['salary_min' => '200000.00', 'salary_max' => '1250000.00']);
});

test('a budget that ends below its start is refused, commas or not', function (): void {
    Livewire::test(CreateRecruitmentRequisition::class)
        ->fillForm(rupeeRequisitionForm('10,00,000', '9,00,000'))
        ->call('create')
        ->assertHasFormErrors(['salary_max' => 'gte']);
});

test('an amount reaches the page with its commas, so only the field that was typed in counts as changed', function (): void {
    $offer = Offer::factory()->create(['offered_ctc' => 1234567, 'variable_salary' => 100000]);

    Livewire::test(EditOffer::class, ['record' => $offer->getRouteKey()])
        ->assertSet('data.offered_ctc', '12,34,567')
        ->assertSet('data.monthly_ctc', '1,02,880.58')
        ->set('data.monthly_ctc', '2,50,000')
        ->assertSet('data.offered_ctc', '30,00,000')
        ->assertSet('data.fixed_salary', '29,00,000')
        ->assertSet('data.monthly_ctc', '2,50,000');
});

test('a list shows amounts with Indian comma places', function (): void {
    Offer::factory()->create(['offered_ctc' => 1234567]);

    Livewire::test(ListOffers::class)->assertSee('₹12,34,567.00');
});
