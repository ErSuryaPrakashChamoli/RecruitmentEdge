<?php

use App\Enums\CandidateStage;
use App\Enums\OfferStatus;
use App\Filament\Resources\Offers\Pages\CreateOffer;
use App\Filament\Resources\Offers\Pages\EditOffer;
use App\Filament\Resources\Offers\Pages\ListOffers;
use App\Filament\Resources\Offers\RelationManagers\RevisionsRelationManager;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\Location;
use App\Models\Offer;
use App\Models\OfferLetterTemplate;
use App\Models\SalaryStructure;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function (): void {
    Storage::fake('local');
    $this->seed(RolePermissionSeeder::class);

    $this->recruiter = Employee::factory()->create();
    $this->actingAs(User::factory()->create(['employee_id' => $this->recruiter->id])->assignRole('manager'));

    $this->structure = SalaryStructure::factory()->default()->create(['name' => 'Standard']);
    $this->application = CandidateApplication::factory()->create(['recruiter_id' => $this->recruiter->id, 'current_stage' => CandidateStage::Selected]);
    $this->bengaluru = Location::factory()->create(['state' => 'Karnataka', 'country' => 'India']);
});

/**
 * @return array<string, mixed>
 */
function offerFormWith(int $applicationId, int $locationId): array
{
    return [
        'candidate_application_id' => $applicationId,
        'location_id' => $locationId,
        'offer_date' => now()->toDateString(),
        'offer_expiry' => now()->addDays(7)->toDateString(),
        'expected_joining_date' => '2027-02-01',
        'offered_ctc' => 600000,
        'reporting_manager_id' => Employee::factory()->create()->id,
        'details_checked' => true,
    ];
}

test('typing the CTC shows the breakup, and what is left out for one person is saved with the offer', function (): void {
    Livewire::test(CreateOffer::class)
        ->fillForm(offerFormWith($this->application->id, $this->bengaluru->id))
        ->assertSee('House rent allowance')
        ->assertSee('Take-home')
        ->assertFormFieldVisible('salary_options.given.pf')
        ->assertFormFieldHidden('salary_options.given.esi')
        ->set('data.salary_options.given.pf', false)
        ->assertSee('PF is left out. By law')
        ->assertDontSee('PF, own share')
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Offer::query()->sole()->breakup()->leftOut)->toBe(['pf']);
});

test('a saved offer opens with what was left out still left out', function (): void {
    $offer = Offer::factory()->create(['candidate_application_id' => $this->application->id, 'designation_id' => $this->application->requisition->designation_id, 'location_id' => $this->bengaluru->id, 'status' => OfferStatus::Draft, 'offered_ctc' => 600000, 'salary_options' => ['given' => ['pf' => false], 'amounts' => ['conveyance_allowance' => 2000.0]], 'reporting_manager_id' => Employee::factory()->create()->id]);

    Livewire::test(EditOffer::class, ['record' => $offer->getRouteKey()])
        ->assertFormSet(['salary_options.given.pf' => false, 'salary_options.given.gratuity' => true, 'salary_options.amounts.conveyance_allowance' => 2000])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($offer->refresh()->salary_options)->toEqual(['amounts' => ['conveyance_allowance' => 2000], 'given' => ['pf' => false]]);
});

test('variable pay set by the structure is shown on the offer and not asked for', function (): void {
    $this->structure->update(['components' => [...$this->structure->components, ['name' => 'Sales incentive', 'type' => 'variable', 'calculation' => 'percent_of_ctc', 'value' => 10, 'editable' => true]]]);

    Livewire::test(CreateOffer::class)
        ->fillForm(offerFormWith($this->application->id, $this->bengaluru->id))
        ->assertFormFieldHidden('variable_salary')
        ->assertSee(['Set by the salary structure.', '₹60,000', 'The whole CTC: the variable pay is outside it.', 'Sales incentive, a year'])
        ->set('data.salary_options.amounts.sales_incentive', '1,00,000')
        ->assertSee(['₹1,00,000', 'Outside the CTC'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Offer::query()->sole())
        ->variable_salary->toEqual('100000.00')
        ->fixed_salary->toEqual('600000.00');
});

test('an item the administrator did not make optional has no switch on the offer', function (): void {
    $this->structure->update(['statutory' => array_replace_recursive($this->structure->statutory, ['pf' => ['optional' => false]])]);

    Livewire::test(CreateOffer::class)
        ->fillForm(offerFormWith($this->application->id, $this->bengaluru->id))
        ->assertFormFieldHidden('salary_options.given.pf')
        ->assertFormFieldVisible('salary_options.given.gratuity');
});

test('whoever makes the offer is told who does not owe the welfare fund of the state', function (): void {
    $mumbai = Location::factory()->create(['state' => 'Maharashtra', 'country' => 'India']);

    Livewire::test(CreateOffer::class)
        ->fillForm(offerFormWith($this->application->id, $mumbai->id))
        ->assertSee('Not due from managers, nor from supervisors paid more than');
});

test('a job in Noida gets the statutory items of Uttar Pradesh, all given until somebody leaves one out', function (): void {
    $noida = Location::factory()->create(['name' => 'Noida', 'city' => 'Noida', 'state' => 'Uttar Pradesh', 'country' => 'India']);
    $this->application->requisition->update(['location_id' => $noida->id]);

    Livewire::withQueryParams(['application' => $this->application->id])
        ->test(CreateOffer::class)
        ->fillForm(['offered_ctc' => 250000])
        ->assertSee('Standard · Noida, Uttar Pradesh')
        ->assertDontSee(['Karnataka', 'is left out', 'Professional tax', 'Labour welfare fund'])
        ->assertSee(['PF, own share', 'ESI, own share'])
        ->assertFormSet(['salary_options.given.pf' => true, 'salary_options.given.esi' => true, 'salary_options.given.gratuity' => true])
        ->fillForm(['location_id' => $this->bengaluru->id])
        ->assertSee(['Karnataka', 'Labour welfare fund']);
});

test('without a salary structure only an administrator is pointed to setting one up', function (): void {
    $this->structure->update(['is_default' => false, 'is_active' => false]);

    Livewire::test(CreateOffer::class)->assertDontSee('No salary structure is set up yet');

    $this->actingAs(User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('chro'));
    Livewire::test(CreateOffer::class)->assertSee('No salary structure is set up yet');
});

test('the release window shows the letter and the salary the candidate is about to get', function (): void {
    OfferLetterTemplate::factory()->create(['name' => 'Letter for Bengaluru', 'applies_to' => ['location_ids' => [$this->bengaluru->id]]]);
    $offer = Offer::factory()->create(['candidate_application_id' => $this->application->id, 'location_id' => $this->bengaluru->id, 'status' => OfferStatus::Initiated, 'offered_ctc' => 600000]);

    Livewire::test(ListOffers::class)
        ->mountAction(TestAction::make('releaseOffer')->table($offer))
        ->assertMountedActionModalSee(['Letter for Bengaluru', 'House rent allowance', 'Take-home'])
        ->fillForm(['details_checked' => true])
        ->callMountedAction()
        ->assertNotified('Offer released');

    expect($offer->refresh()->breakup())->not->toBeNull();
});

test('a revision starts from the terms in force and carries its own breakup', function (): void {
    $offer = Offer::factory()->create(['candidate_application_id' => $this->application->id, 'location_id' => $this->bengaluru->id, 'status' => OfferStatus::Initiated, 'offered_ctc' => 600000, 'salary_options' => ['given' => ['gratuity' => false]]]);
    Livewire::test(ListOffers::class)->callAction(TestAction::make('releaseOffer')->table($offer), data: ['details_checked' => true]);

    Livewire::test(ListOffers::class)
        ->callAction(TestAction::make('requestRevision')->table($offer->refresh()), data: ['offered_ctc' => 900000, 'reason' => 'Counter offer'])
        ->assertNotified('Revision requested');

    $revision = $offer->revisions()->where('revision', 2)->sole();

    expect($revision->breakup()->ctc)->toEqual(900000)
        ->and($revision->breakup()->leftOut)->toBe(['gratuity']);

    Livewire::test(RevisionsRelationManager::class, ['ownerRecord' => $offer, 'pageClass' => EditOffer::class])
        ->mountAction(TestAction::make('salaryBreakup')->table($revision))
        ->assertMountedActionModalSee('House rent allowance');
});

test('the letter for this person can be chosen on the offer', function (): void {
    $letter = OfferLetterTemplate::factory()->create(['name' => 'Internship letter']);

    Livewire::test(CreateOffer::class)
        ->fillForm([...offerFormWith($this->application->id, $this->bengaluru->id), 'offer_letter_template_id' => $letter->id])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Offer::query()->sole()->offer_letter_template_id)->toBe($letter->id);
});

test('a figure for the formulas is asked for on the offer, without a rupee sign', function (): void {
    $this->structure->update(['components' => [
        ['name' => 'Basic', 'type' => 'earning', 'category' => 'basic', 'calculation' => 'percent_of_ctc', 'value' => 50],
        ['name' => 'Km a month', 'type' => 'input'],
        ['name' => 'Travel', 'type' => 'reimbursement', 'calculation' => 'formula', 'formula' => 'km_a_month * 8.5'],
        ['name' => 'Special allowance', 'type' => 'earning', 'calculation' => 'balance'],
    ]]);

    Livewire::test(CreateOffer::class)
        ->fillForm(offerFormWith($this->application->id, $this->bengaluru->id))
        ->assertSee('Km a month, for the formulas')
        ->assertFormFieldExists('salary_options.amounts.km_a_month', fn ($field): bool => $field->getPrefixLabel() === null)
        ->assertSee('Km a month is typed on each offer and is not yet')
        ->set('data.salary_options.amounts.km_a_month', '400')
        ->assertDontSee('Km a month is typed on each offer and is not yet')
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Offer::query()->sole()->breakup()->row('travel')['monthly'])->toEqual(3400);
});

test('only where a state lets older people off is their age asked for', function (string $state, int $ctc, bool $isAsked): void {
    $place = Location::factory()->create(['city' => 'Somewhere', 'state' => $state, 'country' => 'India']);
    $page = Livewire::test(CreateOffer::class)->fillForm([...offerFormWith($this->application->id, $place->id), 'offered_ctc' => $ctc]);

    $isAsked ? $page->assertFormFieldVisible('salary_options.above_exempt_age')->assertSee('Older than 60: no professional tax on this pay') : $page->assertFormFieldHidden('salary_options.above_exempt_age');
})->with(['Assam, a small income' => ['Assam', 420000, true], 'Assam, a larger one' => ['Assam', 900000, false], 'Karnataka' => ['Karnataka', 420000, false]]);
