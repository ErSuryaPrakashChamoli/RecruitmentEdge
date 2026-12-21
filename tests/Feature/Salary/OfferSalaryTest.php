<?php

use App\Enums\CandidateStage;
use App\Enums\OfferStatus;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\HumiqCatalogue;
use App\Models\Location;
use App\Models\Offer;
use App\Models\OfferLetterTemplate;
use App\Models\SalaryStructure;
use App\Models\User;
use App\Services\Integrations\Humiq\HumiqCatalogues;
use App\Services\OfferService;
use App\Services\Salary\OfferSalary;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('local');
    $this->seed(RolePermissionSeeder::class);

    $this->structure = SalaryStructure::factory()->default()->create(['name' => 'Standard']);
    $this->application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::Selected]);
    $this->mumbai = Location::factory()->create(['state' => 'Maharashtra', 'country' => 'India']);
    $this->releaser = User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('chro');
    $this->offers = app(OfferService::class);
});

/**
 * @param  array<string, mixed>  $with
 */
function offerWithSalary(array $with = []): Offer
{
    return test()->offers->create([
        'offer_code' => fake()->unique()->bothify('OFR-####'),
        'candidate_application_id' => test()->application->id,
        'designation_id' => test()->application->requisition->designation_id,
        'location_id' => test()->mumbai->id,
        'offer_date' => '2027-01-01',
        'offer_expiry' => now()->addMonth()->toDateString(),
        'expected_joining_date' => '2027-02-01',
        'offered_ctc' => 600000,
        ...$with,
    ]);
}

function released(Offer $offer): Offer
{
    test()->offers->moveTo($offer, OfferStatus::Initiated, test()->releaser->employee);
    test()->offers->moveTo($offer->refresh(), OfferStatus::Released, test()->releaser->employee);

    return $offer->refresh();
}

test('an offer gets its breakup from the CTC alone', function (): void {
    $breakup = offerWithSalary(['variable_salary' => 60000])->refresh()->breakup();

    expect($breakup->structure)->toBe('Standard')
        ->and($breakup->state)->toBe('MH')
        // Twelve months, 13 of each set aside for what the company pays into the welfare fund.
        ->and($breakup->fixed()['yearly'])->toEqual(600000)
        ->and($breakup->row('variable')['yearly'])->toEqual(60000)
        // 12% of half of the 46,937 a month: by law at least half of the pay counts as wages, and Basic is less than that.
        ->and($breakup->row('pf_employee')['monthly'])->toEqual(2816)
        ->and($breakup->row('pt'))->not->toBeNull();
});

/**
 * @param  array<string, mixed>  $incentive
 */
function structureWithVariablePay(array $incentive = []): SalaryStructure
{
    $structure = SalaryStructure::factory()->create(['name' => 'Sales']);
    $structure->update(['components' => [...$structure->components, ['name' => 'Sales incentive', 'type' => 'variable', 'calculation' => 'percent_of_ctc', 'value' => 20, ...$incentive]]]);

    return $structure;
}

test('two people with the same CTC can be offered different structures', function (): void {
    $sales = structureWithVariablePay();

    expect(offerWithSalary()->breakup())->structure->toBe('Standard')->variable->toEqual(0)
        ->and(offerWithSalary(['candidate_application_id' => CandidateApplication::factory()->create(['current_stage' => CandidateStage::Selected])->id, 'salary_structure_id' => $sales->id])->breakup())->structure->toBe('Sales')->variable->toEqual(120000);
});

test('variable pay in the structure is the variable pay of the offer, whatever was typed', function (): void {
    $offer = offerWithSalary(['salary_structure_id' => structureWithVariablePay()->id, 'variable_salary' => 5])->refresh();

    expect((float) $offer->variable_salary)->toEqual(120000)
        ->and((float) $offer->fixed_salary)->toEqual(600000)
        ->and($offer->breakup()->row('sales_incentive'))->toMatchArray(['group' => 'variable', 'monthly' => null, 'yearly' => 120000.0, 'note' => '20% of CTC, yearly target, paid on performance']);

    $this->offers->updateTerms($offer, ['offered_ctc' => 1000000]);

    expect((float) $offer->refresh()->variable_salary)->toEqual(200000);
});

test('the fixed pay is less than the CTC only where the structure has the variable pay in it', function (): void {
    $this->structure->update(['statutory' => array_replace_recursive($this->structure->statutory, ['variable' => ['in_ctc' => true]])]);

    expect(offerWithSalary(['variable_salary' => 60000])->refresh())
        ->variable_salary->toEqual('60000.00')
        ->fixed_salary->toEqual('540000.00')
        ->and(fn () => offerWithSalary(['variable_salary' => 600000]))->toThrow(DomainException::class);
});

test('variable pay can be typed for one person only where the administrator allows it', function (bool $editable, float $expected): void {
    $offer = offerWithSalary(['salary_structure_id' => structureWithVariablePay(['editable' => $editable])->id, 'salary_options' => ['amounts' => ['sales_incentive' => 90000]]]);

    expect((float) $offer->refresh()->variable_salary)->toEqual($expected)
        ->and($offer->breakup()->variable)->toEqual($expected);
})->with(['allowed' => [true, 90000], 'not allowed' => [false, 120000]]);

test('the release takes the variable pay of the structure as it is then, and it stays', function (): void {
    $structure = structureWithVariablePay();
    $offer = offerWithSalary(['salary_structure_id' => $structure->id]);
    $change = fn (int $percent) => $structure->update(['components' => array_map(fn (array $component): array => $component['key'] === 'sales_incentive' ? [...$component, 'value' => $percent] : $component, $structure->components)]);

    $change(10);
    $offer = released($offer);
    $change(30);
    $this->offers->updateTerms($offer, ['remarks' => 'Called the candidate']);

    expect($offer->refresh())
        ->variable_salary->toEqual('60000.00')
        ->fixed_salary->toEqual('600000.00')
        ->and($offer->breakup()->variable)->toEqual(60000);
});

test('an offer without a salary structure has no breakup', function (): void {
    $this->structure->update(['is_default' => false]);

    expect(offerWithSalary()->salary_breakup)->toBeNull();
});

test('the structure made for the position comes before the default one', function (): void {
    $forMumbai = SalaryStructure::factory()->create(['applies_to' => ['location_ids' => [$this->mumbai->id]]]);

    expect(offerWithSalary()->breakup()->structureId)->toBe($forMumbai->id);
});

test('a structure chosen for the offer comes before the one for its position', function (): void {
    SalaryStructure::factory()->create(['applies_to' => ['location_ids' => [$this->mumbai->id]]]);

    expect(offerWithSalary(['salary_structure_id' => $this->structure->id])->breakup()->structureId)->toBe($this->structure->id);
});

test('a statutory item the administrator made optional can be left out of one offer', function (): void {
    $breakup = offerWithSalary(['salary_options' => ['given' => ['pf' => false, 'gratuity' => true]]])->breakup();

    expect($breakup->row('pf_employee'))->toBeNull()
        ->and($breakup->row('pf_employer'))->toBeNull()
        ->and($breakup->row('gratuity'))->not->toBeNull()
        ->and($breakup->leftOut)->toBe(['pf']);
});

test('a statutory item that is not optional stays, whatever a browser sends', function (): void {
    $this->structure->update(['statutory' => array_replace_recursive($this->structure->statutory, ['pf' => ['optional' => false]])]);
    $offer = offerWithSalary(['salary_options' => ['given' => ['pf' => false]]]);

    expect($offer->breakup()->row('pf_employee')['monthly'])->toEqual(2816)
        ->and($offer->salary_options)->toBeNull();
});

test('only an amount the administrator left open can be typed for one person', function (): void {
    $breakup = offerWithSalary(['salary_options' => ['amounts' => ['conveyance_allowance' => 3000, 'basic' => 1]]])->breakup();

    expect($breakup->row('conveyance_allowance')['monthly'])->toEqual(3000)
        ->and($breakup->row('basic')['monthly'])->toEqual(20000);
});

test('a breakup sent by a browser is never taken over', function (): void {
    expect(offerWithSalary(['salary_breakup' => ['rows' => []]])->breakup()->ctc)->toEqual(600000);
});

test('changing the CTC of a draft works the breakup out again', function (): void {
    $offer = offerWithSalary();
    $this->offers->updateTerms($offer, ['offered_ctc' => 1200000]);

    expect($offer->refresh()->breakup()->ctc)->toEqual(1200000);
});

test('a released offer keeps its breakup when the structure changes later', function (): void {
    $offer = released(offerWithSalary());
    $before = $offer->salary_breakup;

    $this->structure->update(['statutory' => array_replace_recursive($this->structure->statutory, ['pf' => ['on' => false]])]);
    $this->offers->updateTerms($offer, ['remarks' => 'Called the candidate']);

    expect($offer->refresh()->salary_breakup)->toEqual($before);
});

test('the release works with the structure as it is then', function (): void {
    $offer = offerWithSalary();
    $this->structure->update(['statutory' => array_replace_recursive($this->structure->statutory, ['pf' => ['on' => false]])]);

    expect(released($offer)->breakup()->row('pf_employee'))->toBeNull();
});

test('a revision of the CTC brings a new breakup, and the released one stays until it is released', function (): void {
    $offer = released(offerWithSalary());
    $revision = $this->offers->requestRevision($offer, ['offered_ctc' => 900000], 'Counter offer', $this->releaser);

    expect($revision->breakup()->ctc)->toEqual(900000)
        ->and($offer->refresh()->breakup()->ctc)->toEqual(600000);

    $this->offers->releaseRevision($revision, $this->releaser);

    expect($offer->refresh()->breakup()->ctc)->toEqual(900000);
});

test('a revision that leaves the pay alone leaves the breakup alone', function (): void {
    $offer = released(offerWithSalary());
    $this->structure->update(['statutory' => array_replace_recursive($this->structure->statutory, ['pf' => ['on' => false]])]);

    $revision = $this->offers->requestRevision($offer, ['offered_ctc' => '600000', 'expected_joining_date' => '2027-02-01', 'offer_expiry' => now()->addMonths(2)->toDateString()], 'More time to decide', $this->releaser);

    expect($revision->salary_breakup)->toEqual($offer->salary_breakup);
});

test('a structure or letter that is switched off cannot be chosen any more', function (string $column, Closure $switchedOff, string $message): void {
    expect(fn () => offerWithSalary([$column => $switchedOff()->id]))->toThrow(DomainException::class, $message);
})->with([
    'salary structure' => ['salary_structure_id', fn () => SalaryStructure::factory()->create(['is_active' => false]), 'This salary structure is not in use any more'],
    'offer letter' => ['offer_letter_template_id', fn () => OfferLetterTemplate::factory()->create(['is_active' => false]), 'This offer letter is not in use any more'],
]);

test('a CTC the structure cannot split is refused in plain words', function (): void {
    expect(fn () => offerWithSalary(['offered_ctc' => 5]))->toThrow(DomainException::class, 'too low for the structure');
});

test('professional tax and the welfare fund are those of the state the job is in', function (array $address, string $state, ?string $doubt): void {
    $location = Location::factory()->create(['country' => 'India', ...$address]);

    $breakup = offerWithSalary(['location_id' => $location->id])->refresh()->breakup();
    $said = implode(' ', $breakup->warnings);

    expect($breakup->location)->toBe($location->name)
        ->and($breakup->state)->toBe($state)
        // Karnataka asks for both at this pay, Uttar Pradesh for neither.
        ->and($breakup->row('pt') !== null)->toBe($state === 'KA')
        ->and($breakup->row('lwf_employer') !== null)->toBe($state === 'KA')
        ->and($doubt === null ? $said === '' : str_contains($said, $doubt))->toBeTrue($said);
})->with([
    'city and state agree' => [['name' => 'Noida', 'city' => 'Noida', 'state' => 'Uttar Pradesh'], 'UP', null],
    'a state left from another address' => [['name' => 'Noida', 'city' => 'Noida', 'state' => 'Karnataka'], 'UP', 'saved with the city Noida but the state Karnataka. Uttar Pradesh is used.'],
    'a city written another way' => [['name' => 'Tower B', 'city' => 'NOIDA Sector 62', 'state' => null], 'UP', null],
    'an address left under a new name' => [['name' => 'Noida', 'city' => 'Bengaluru', 'state' => 'Karnataka'], 'KA', 'If the job is in Noida, Uttar Pradesh, correct the address'],
    'a city that is not listed' => [['name' => 'Plant 2', 'city' => 'Dadri', 'state' => 'Uttar Pradesh'], 'UP', null],
]);

/**
 * HumIQ's grades and levels as RMS holds them, and a structure whose allowance goes by the grade.
 */
function structureByGrade(): SalaryStructure
{
    HumiqCatalogue::factory()->create();
    app(HumiqCatalogues::class)->forget();

    return tap(test()->structure)->update(['components' => [
        ['name' => 'Basic', 'type' => 'earning', 'category' => 'basic', 'calculation' => 'percent_of_ctc', 'value' => 50],
        ['name' => 'Grade allowance', 'type' => 'earning', 'calculation' => 'formula', 'formula' => 'lookup(grade, "G1", 1600, "G2", 2400, 0)'],
        ['name' => 'Special allowance', 'type' => 'earning', 'calculation' => 'balance'],
    ]]);
}

test('a formula goes by the HumIQ grade chosen on the offer, and says when none is', function (): void {
    structureByGrade();
    $offer = offerWithSalary(['humiq_grade_code' => 'G2'])->refresh();
    $missing = 'This salary structure goes by the grade in HumIQ, and none is chosen on the offer. Choose it, or the payroll can come to another salary.';

    expect($offer->breakup()->row('grade_allowance')['monthly'])->toEqual(2400)
        ->and($offer->breakup()->warnings)->not->toContain($missing);

    $this->offers->updateTerms($offer, ['humiq_grade_code' => 'G1']);
    expect($offer->refresh()->breakup()->row('grade_allowance')['monthly'])->toEqual(1600);

    $this->offers->updateTerms($offer, ['humiq_grade_code' => null]);
    expect($offer->refresh()->breakup())->row('grade_allowance')->toBeNull()->warnings->toContain($missing);
});

test('only another choice the structure goes by works the salary out again', function (): void {
    $structure = structureByGrade();
    $offer = offerWithSalary(['humiq_grade_code' => 'G2'])->refresh();
    $structure->update(['components' => array_replace_recursive($structure->components, [0 => ['value' => 40]])]);
    $pay = fn (array $chosen): array => array_column($this->offers->updateTerms($offer, $chosen)->refresh()->breakup()->rows, 'monthly', 'key');

    // The form sends these with every save.
    expect($pay(['humiq_grade_code' => 'G2', 'humiq_level_code' => 'L1']))->toMatchArray(['basic' => 25000.0, 'grade_allowance' => 2400.0])
        ->and($pay(['humiq_grade_code' => 'G1', 'humiq_level_code' => 'L1']))->toMatchArray(['basic' => 20000.0, 'grade_allowance' => 1600.0]);
});

test('another grade after the release changes nothing in the salary that was offered', function (): void {
    structureByGrade();
    $offer = released(offerWithSalary(['humiq_grade_code' => 'G2']));

    $this->offers->updateTerms($offer, ['humiq_grade_code' => 'G1']);

    expect($offer->refresh())->humiq_grade_code->toBe('G1')
        ->breakup()->row('grade_allowance')->monthly->toEqual(2400);
});

test('who is older than the age Assam names pays no professional tax on a small income', function (): void {
    $guwahati = Location::factory()->create(['city' => 'Guwahati', 'state' => 'Assam', 'country' => 'India']);
    $tax = fn (int $ctc, array $options): ?float => app(OfferSalary::class)->withStructure($this->structure, $ctc, 0, $options, $guwahati, '2027-02-01')->row('pt')['yearly'] ?? null;

    expect($tax(420000, []))->toEqual(2496)
        ->and($tax(420000, ['above_exempt_age' => true]))->toBeNull()
        ->and($tax(900000, ['above_exempt_age' => true]))->toEqual(2496);
});
