<?php

use App\Enums\CandidateStage;
use App\Enums\OfferStatus;
use App\Filament\Resources\Offers\Pages\CreateOffer;
use App\Filament\Resources\Offers\Pages\ListOffers;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\Location;
use App\Models\Offer;
use App\Models\OfferLetterTemplate;
use App\Models\SalaryStructure;
use App\Models\User;
use App\Services\OfferCompensation;
use App\Services\OfferService;
use App\Services\Salary\SalaryStructureDefinition;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/**
 * Structures in which the amounts are given and the CTC is added up from them.
 *
 * Basic 30,000 and special allowance 8,000 typed, HRA 40% of Basic: 50,000 a month. The company's PF is 12% of the 25,000
 * limit (3,000) and its charges twice 0.5% of it (250), so the CTC is 53,250 a month and 6,39,000 a year. Gratuity (15 days of 26 for a year of Basic: 1,442) and
 * variable pay come on top of it unless the structure has them in it.
 */
beforeEach(function (): void {
    Storage::fake('local');
    $this->seed(RolePermissionSeeder::class);

    $preset = SalaryStructureDefinition::presets()['amounts'];
    $this->structure = SalaryStructure::factory()->default()->create(['name' => 'By amounts', 'components' => $preset['components'], 'statutory' => $preset['statutory']]);
    $this->location = Location::factory()->create(['state' => null, 'country' => 'India']);
    $this->admin = User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('chro');
    $this->application = CandidateApplication::factory()->create(['recruiter_id' => $this->admin->employee_id, 'current_stage' => CandidateStage::Selected]);
    $this->offers = app(OfferService::class);
    $this->actingAs($this->admin);
});

/**
 * @param  array<string, float|int>  $amounts
 * @param  array<string, mixed>  $with
 */
function offerOfAmounts(array $amounts = ['basic' => 30000, 'special_allowance' => 8000], array $with = []): Offer
{
    return test()->offers->create([
        'offer_code' => fake()->unique()->bothify('OFR-####'),
        'candidate_application_id' => test()->application->id,
        'designation_id' => test()->application->requisition->designation_id,
        'location_id' => test()->location->id,
        'offer_date' => '2027-01-01',
        'offer_expiry' => now()->addMonth()->toDateString(),
        'expected_joining_date' => '2027-02-01',
        'salary_options' => ['amounts' => $amounts],
        ...$with,
    ])->refresh();
}

function releaseOfAmounts(Offer $offer): Offer
{
    test()->offers->moveTo($offer, OfferStatus::Initiated, test()->admin->employee);

    return test()->offers->moveTo($offer->refresh(), OfferStatus::Released, test()->admin->employee)->refresh();
}

test('the CTC of an offer is the sum of its amounts and the company\'s share', function (): void {
    $offer = offerOfAmounts();
    $breakup = $offer->breakup();

    expect($offer)
        ->offered_ctc->toEqual('639000.00')
        ->fixed_salary->toEqual('639000.00')
        ->and($breakup->ctc)->toEqual(639000)
        ->and($breakup->gross())->toEqual(['monthly' => 50000, 'yearly' => 600000])
        ->and($breakup->row('house_rent_allowance')['monthly'])->toEqual(12000)
        ->and($breakup->row('pf_employer')['monthly'])->toEqual(3000)
        ->and($breakup->row('pf_charges')['monthly'])->toEqual(250)
        ->and($breakup->row('gratuity'))->toMatchArray(['group' => 'over_ctc', 'monthly' => 1442.0])
        ->and($breakup->warnings)->not->toContain('Basic is typed on each offer and has no amount yet.');
});

test('a CTC that was typed does not count', function (): void {
    expect(offerOfAmounts(with: ['offered_ctc' => 100]))->offered_ctc->toEqual('639000.00');
});

test('gratuity and typed variable pay are added to the CTC where the structure has them in it', function (array $inside, string $ctc, string $fixed, string $gratuity): void {
    $this->structure->update(['statutory' => array_replace_recursive($this->structure->statutory, array_fill_keys($inside, ['in_ctc' => true]))]);
    $offer = offerOfAmounts(with: ['variable_salary' => 50000]);

    expect($offer)
        ->offered_ctc->toEqual($ctc)
        ->variable_salary->toEqual('50000.00')
        ->fixed_salary->toEqual($fixed)
        ->and($offer->breakup()->row('gratuity')['group'])->toBe($gratuity)
        ->and($offer->breakup()->row('special_allowance')['monthly'])->toEqual(8000);
})->with([
    'neither' => [[], '639000.00', '639000.00', 'over_ctc'],
    'gratuity' => [['gratuity'], '656304.00', '656304.00', 'company'],
    'variable pay' => [['variable'], '689000.00', '639000.00', 'over_ctc'],
    'both' => [['gratuity', 'variable'], '706304.00', '656304.00', 'company'],
]);

test('the company\'s PF, its charges and the statutory bonus are added to the CTC only where the structure has them in it', function (array $statutory, string $ctc): void {
    $this->structure->update(['statutory' => array_replace_recursive($this->structure->statutory, ['bonus' => ['on' => true]], $statutory)]);

    // 17,000 a month of pay, ESI 325 always; PF 1,200 with charges of 100 and a bonus of 583 as chosen.
    expect(offerOfAmounts(['basic' => 10000, 'special_allowance' => 3000]))
        ->offered_ctc->toEqual($ctc)
        ->breakup()->gross()->toEqual(['monthly' => 17000, 'yearly' => 204000]);
})->with([
    'PF inside, bonus over' => [[], '223500.00'],
    'both inside' => [['bonus' => ['in_ctc' => true]], '230496.00'],
    'PF over, bonus inside' => [['pf' => ['in_ctc' => false], 'bonus' => ['in_ctc' => true]], '214896.00'],
    'both over' => [['pf' => ['in_ctc' => false]], '207900.00'],
    'PF inside, its charges over' => [['pf' => ['charges_in_ctc' => false]], '222300.00'],
    'PF over, its charges chosen in' => [['pf' => ['in_ctc' => false, 'charges_in_ctc' => true]], '207900.00'],
]);

test('the company\'s PF with its charges, ESI and welfare fund are added to the CTC unless something else is chosen', function (): void {
    $this->location->update(['state' => 'Maharashtra']);

    // 10,000 + 4,000 + 3,000 a month; PF 12%, its charges twice 0.5% and ESI 3.25% of Basic, which is more than half of the pay; 13 for the fund.
    $breakup = offerOfAmounts(['basic' => 10000, 'special_allowance' => 3000])->breakup();

    expect($breakup->gross()['monthly'])->toEqual(17000)
        ->and(array_column($breakup->rowsOf('company'), 'yearly', 'key'))->toEqual(['pf_employer' => 14400, 'pf_charges' => 1200, 'esi_employer' => 3900, 'lwf_employer' => 156])
        ->and($breakup->ctc)->toEqual(223656);
});

test('an offer without amounts has no CTC yet and is not released, and one with only a CTC is refused', function (): void {
    $offer = offerOfAmounts([]);

    expect($offer)->offered_ctc->toBeNull()->salary_breakup->toBeNull()
        ->and(fn () => releaseOfAmounts($offer))->toThrow(DomainException::class, 'The offer has no CTC')
        ->and(fn () => $this->offers->updateTerms($offer->refresh(), ['offered_ctc' => 600000]))->toThrow(DomainException::class, 'The CTC is added up from them');
});

test('the release adds the CTC up once more, and then it stays', function (): void {
    $offer = offerOfAmounts();
    $hra = fn (int $percent) => $this->structure->update(['components' => array_map(fn (array $component): array => $component['key'] === 'house_rent_allowance' ? [...$component, 'value' => $percent] : $component, $this->structure->components)]);

    $hra(50);
    $offer = releaseOfAmounts($offer);
    $hra(10);
    $this->offers->updateTerms($offer, ['remarks' => 'Called the candidate']);

    // 3,000 more HRA a month.
    expect($offer->refresh())->offered_ctc->toEqual('675000.00')->fixed_salary->toEqual('675000.00')
        ->and($offer->breakup()->ctc)->toEqual(675000);
});

test('a revision with another amount has its own CTC, and one without keeps it', function (): void {
    $offer = releaseOfAmounts(offerOfAmounts());

    Livewire::test(ListOffers::class)
        ->callAction(TestAction::make('requestRevision')->table($offer), data: ['salary_options' => ['amounts' => ['basic' => 30000, 'special_allowance' => 9000]], 'reason' => 'Counter offer'])
        ->assertHasNoFormErrors()
        ->assertNotified('Revision requested');

    $revision = $offer->revisions()->where('revision', 2)->sole();

    expect($revision->offered_ctc)->toEqual('651000.00')
        ->and($revision->breakup()->ctc)->toEqual(651000)
        ->and($offer->refresh()->offered_ctc)->toEqual('639000.00');
});

test('an offer released with a typed CTC can be extended after the administrator went over to amounts', function (): void {
    $this->structure->update(['is_default' => false]);
    $typed = SalaryStructure::factory()->default()->create();
    $offer = releaseOfAmounts(offerOfAmounts([], ['offered_ctc' => 600000]));
    $this->structure->update(['is_default' => true]);
    $typed->refresh()->update(['is_active' => false]);

    Livewire::test(ListOffers::class)
        ->callAction(TestAction::make('requestRevision')->table($offer), data: ['offer_expiry' => now()->addMonths(2)->toDateString(), 'reason' => 'More time'])
        ->assertHasNoFormErrors()
        ->assertNotified('Revision requested');

    expect($offer->revisions()->where('revision', 2)->sole())
        ->offered_ctc->toEqual('600000.00')
        ->salary_breakup->toEqual($offer->salary_breakup);
});

test('the offer form asks for the amounts and shows the CTC they add up to', function (): void {
    OfferLetterTemplate::factory()->create();

    Livewire::test(CreateOffer::class)
        ->fillForm([
            'candidate_application_id' => $this->application->id,
            'location_id' => $this->location->id,
            'offer_date' => now()->toDateString(),
            'offer_expiry' => now()->addDays(7)->toDateString(),
            'expected_joining_date' => '2027-02-01',
            'reporting_manager_id' => Employee::factory()->create()->id,
            'details_checked' => true,
        ])
        ->assertFormFieldHidden('offered_ctc')
        ->assertFormFieldHidden('monthly_ctc')
        ->assertSee('Enter the amounts for this person')
        ->call('create')
        ->assertHasFormErrors(['salary_options.amounts.basic' => 'required', 'salary_options.amounts.special_allowance' => 'required'])
        ->assertHasNoFormErrors(['salary_options.amounts.house_rent_allowance'])
        // As a browser sends them.
        ->set('data.salary_options.amounts.basic', '30,000')
        ->set('data.salary_options.amounts.special_allowance', '8,000')
        ->assertDontSee('has no amount yet')
        ->assertSee(OfferCompensation::describe(639000))
        ->set('data.variable_salary', '50,000')
        ->assertSee([OfferCompensation::describe(639000), 'Outside the CTC: paid on performance, on top of it.'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Offer::query()->sole())->offered_ctc->toEqual('639000.00')->variable_salary->toEqual('50000.00');
});

test('the offer form adds the variable pay to the CTC where it is part of it', function (): void {
    $this->structure->update(['statutory' => array_replace_recursive($this->structure->statutory, ['variable' => ['in_ctc' => true]])]);

    Livewire::test(CreateOffer::class)
        ->fillForm(['candidate_application_id' => $this->application->id, 'location_id' => $this->location->id])
        ->set('data.salary_options.amounts.basic', '30,000')
        ->set('data.salary_options.amounts.special_allowance', '8,000')
        ->set('data.variable_salary', '50,000')
        ->assertSee([OfferCompensation::describe(689000), 'The part of the CTC paid on performance.', 'Worked out: the CTC less the variable pay.', OfferCompensation::money(639000)]);
});

test('nothing in such a structure can be taken from the CTC', function (array $component): void {
    $basic = ['name' => 'Basic', 'type' => 'earning', 'category' => 'basic', 'calculation' => 'per_offer'];

    expect(fn () => SalaryStructureDefinition::components([$basic, ['name' => 'Other', 'type' => 'earning', 'category' => 'other', ...$component]]))->toThrow(DomainException::class);
})->with([
    'a percentage of the CTC' => [['calculation' => 'percent_of_ctc', 'value' => 10]],
    'a percentage of the fixed CTC' => [['calculation' => 'percent_of_fixed_ctc', 'value' => 10]],
    'monthly pay from the gross pay' => [['calculation' => 'percent_of_gross', 'value' => 10]],
    'variable pay from the CTC' => [['type' => 'variable', 'calculation' => 'percent_of_ctc', 'value' => 10]],
    'a formula with the CTC' => [['calculation' => 'formula', 'formula' => 'ctc_monthly / 10']],
    'a formula for monthly pay with the gross pay' => [['calculation' => 'formula', 'formula' => 'gross_monthly / 10']],
]);

test('a benefit can be taken from the gross pay the amounts add up to', function (): void {
    $this->structure->update(['components' => [
        ...$this->structure->components,
        ['name' => 'Insurance', 'type' => 'benefit', 'calculation' => 'formula', 'formula' => 'max(gross_monthly * 2 / 100, 500)'],
    ]]);

    // 2% of 50,000.
    expect(offerOfAmounts()->offered_ctc)->toEqual('651000.00');
});
