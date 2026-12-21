<?php

use App\Enums\OfferStatus;
use App\Filament\Exports\OfferExporter;
use App\Filament\Resources\Offers\Pages\ListOffers;
use App\Filament\Resources\Offers\RelationManagers\RevisionsRelationManager;
use App\Logging\SensitiveDataRedactor;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\Location;
use App\Models\Offer;
use App\Models\OfferRevision;
use App\Models\Role;
use App\Models\SalaryStructure;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AI\Privacy\AiFieldPolicy;
use App\Services\OfferService;
use App\Services\Salary\OfferSalary;
use App\Services\Salary\SalaryStructureDefinition;
use App\Services\Tenancy\TenantContext;
use Database\Seeders\RecruitmentReferenceDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Exports\Models\Export;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function (): void {
    Storage::fake('local');
    $this->seed(RolePermissionSeeder::class);
});

/**
 * Somebody who prepares offers but may not see pay elsewhere.
 */
function payBlindUser(): User
{
    Role::findOrCreate('offers-no-pay')->syncPermissions(['offers.manage', 'offers.release', 'candidates.viewAny', 'hierarchy.view-all']);

    return User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('offers-no-pay');
}

test('a new client in India starts with a default salary structure, created once', function (): void {
    $this->seed(RecruitmentReferenceDataSeeder::class);
    $this->seed(RecruitmentReferenceDataSeeder::class);

    expect(SalaryStructure::query()->sole())->name->toBe('Standard')->is_default->toBeTrue();
});

test('a client that already makes offers, or is in another country, is not given a structure', function (Closure $client): void {
    $client->call($this);
    $this->seed(RecruitmentReferenceDataSeeder::class);

    expect(SalaryStructure::query()->exists())->toBeFalse();
})->with([
    'has offers' => [fn () => Offer::factory()->create()],
    'in the Emirates' => [fn () => $this->tenant->update(['country' => 'AE', 'currency' => 'AED'])],
]);

/**
 * The clients of a database that is upgraded: the migration runs again with them in it.
 */
test('an upgrade gives every client in India without a structure the one a new client starts with', function (): void {
    $withOne = Tenant::factory()->create();
    $abroad = Tenant::factory()->create(['country' => 'AE', 'currency' => 'AED']);
    TenantContext::current()->run($withOne, fn () => SalaryStructure::factory()->create(['name' => 'Own']));
    $draft = Offer::factory()->create(['offered_ctc' => 600000]);

    (require database_path('migrations/2026_12_19_160000_give_clients_in_india_a_first_salary_structure.php'))->up();

    $given = SalaryStructure::query()->sole();
    $standard = SalaryStructureDefinition::presets()['standard'];
    app(OfferService::class)->updateTerms($draft, ['offered_ctc' => 1200000]);

    expect($given)->name->toBe('Standard')->is_default->toBeTrue()->is_active->toBeTrue()
        ->and(SalaryStructureDefinition::components($given->components))->toEqual(SalaryStructureDefinition::components($standard['components']))
        ->and(SalaryStructureDefinition::statutory($given->statutory))->toEqual(SalaryStructureDefinition::statutory($standard['statutory']))
        ->and($draft->refresh()->breakup()->ctc)->toEqual(1200000)
        ->and(TenantContext::current()->run($withOne, fn () => SalaryStructure::query()->pluck('name')->all()))->toBe(['Own'])
        ->and(TenantContext::current()->run($abroad, fn () => SalaryStructure::query()->exists()))->toBeFalse();
});

test('a breakup is shown outside the offer form only to people who may see pay', function (): void {
    SalaryStructure::factory()->default()->create();
    $offer = Offer::factory()->create(['status' => OfferStatus::Initiated, 'offered_ctc' => 600000]);
    $breakup = app(OfferSalary::class)->workOut($offer->only(OfferSalary::DEPENDS_ON), $offer->candidateApplication)->toArray();
    $revision = OfferRevision::factory()->create(['offer_id' => $offer->id, 'salary_breakup' => $breakup]);

    $this->actingAs(payBlindUser());

    Livewire::test(ListOffers::class)
        ->mountAction(TestAction::make('releaseOffer')->table($offer))
        ->assertMountedActionModalDontSee('Take-home');
    Livewire::test(RevisionsRelationManager::class, ['ownerRecord' => $offer, 'pageClass' => ListOffers::class])
        ->assertActionHidden(TestAction::make('salaryBreakup')->table($revision));
});

test('the export gives the monthly pay only to people who may see pay', function (): void {
    SalaryStructure::factory()->default()->create();
    $offer = Offer::factory()->create(['offered_ctc' => 1800000, 'location_id' => Location::factory()->create(['state' => 'Maharashtra', 'country' => 'India'])->id]);
    app(OfferService::class)->updateTerms($offer, ['offered_ctc' => 2400000, 'variable_salary' => 0]);
    $breakup = $offer->refresh()->breakup();
    $export = new Export;
    $columns = ['gross_per_month' => 'Gross', 'take_home_per_month' => 'Take-home', 'income_tax_per_month' => 'Income tax'];

    expect((new OfferExporter($export->setRelation('user', payBlindUser()), $columns, []))($offer))->toBe(['Restricted', 'Restricted', 'Restricted'])
        ->and((new OfferExporter($export->setRelation('user', User::factory()->create()->givePermissionTo('compensation.view')), $columns, []))($offer))
        ->toEqual([$breakup->gross()['monthly'], $breakup->takeHome()['monthly'], $breakup->incomeTax()['monthly']]);
});

test('the salary never reaches a log, an AI provider or the audit trail', function (): void {
    SalaryStructure::factory()->default()->create();
    $offer = Offer::factory()->create(['offered_ctc' => 600000]);
    app(OfferService::class)->updateTerms($offer, ['offered_ctc' => 987600]);

    expect(json_encode(SensitiveDataRedactor::context(['salary_breakup' => ['ctc' => 987600], 'salary_options' => ['amounts' => ['basic' => 41150]]])))->not->toContain('987600', '41150')
        ->and(AiFieldPolicy::PROHIBITED_KEYS)->toContain('salary_breakup', 'salary_options')
        ->and(AuditLog::query()->get()->toJson())->not->toContain('987600');
});
