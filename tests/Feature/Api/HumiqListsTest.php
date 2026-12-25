<?php

use App\Enums\EmploymentType;
use App\Enums\OfferStatus;
use App\Filament\Pages\HumiqIntegration;
use App\Filament\Resources\CandidateJoinings\Pages\ViewCandidateJoining;
use App\Filament\Resources\Offers\Pages\EditOffer;
use App\Livewire\ApplicationWorkspace;
use App\Models\AuditLog;
use App\Models\CandidateJoining;
use App\Models\HumiqCatalogue;
use App\Models\HumiqHandover;
use App\Models\IntegrationOutboxEvent;
use App\Models\Location;
use App\Models\Offer;
use App\Models\SalaryStructure;
use App\Models\Tenant;
use App\Services\Integrations\Humiq\HumiqCatalogues;
use App\Services\Integrations\Humiq\HumiqConnectionService;
use App\Services\Integrations\Humiq\HumiqHandovers;
use App\Services\Integrations\Humiq\HumiqLists;
use App\Services\Integrations\Humiq\HumiqPlacement;
use App\Services\OfferService;
use App\Services\Salary\OfferSalary;
use App\Services\Tenancy\TenantContext;
use Database\Factories\HumiqCatalogueFactory;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Feature\Api\HumiqWorld;

/*
 * HumIQ hand-over contract 1.2 (and the lists 1.3 adds), RMS side: RMS reads the companies, grades, salary structures and other records HumIQ
 * lets it choose from, matches its own values to them, and hands a hire over only with HumIQ's own codes and a salary
 * structure that applies — so HumIQ works the salary out from exactly what RMS approved. Without the lists (an older
 * HumIQ) everything works as before.
 */
const HUMIQ_MASTERS_URL = 'https://humiq.example.com/api/v1/integrations/rms/masters';

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-12-14T09:00:00Z'));
    $this->humiq = HumiqWorld::build($this->tenant);
    HumiqWorld::fakeHumiq(HumiqWorld::accepted());
});

/**
 * HumIQ's lists as RMS holds them: the factory's, with $change replacing whole lists.
 *
 * @param  array<string, list<array<string, mixed>>>  $change
 * @param  array<string, array<string, string>>  $links
 */
function humiqListsStored(array $change = [], array $links = []): HumiqCatalogue
{
    $catalogue = HumiqCatalogue::factory()->create([
        'integration_connection_id' => HumiqConnectionService::current()->id,
        'lists' => [...HumiqCatalogueFactory::lists(), ...$change],
        'links' => $links,
    ]);
    app(HumiqCatalogues::class)->forget();

    return $catalogue;
}

/**
 * A structure for grade G1, one for grade G2 and one for everybody.
 *
 * @return array<string, list<array<string, mixed>>>
 */
function humiqListsStructuresByGrade(): array
{
    return ['salary_structure' => [
        HumiqCatalogueFactory::structure('JUNIOR', 'Junior staff', ['applies_to' => ['grade' => ['G1']]]),
        HumiqCatalogueFactory::structure('SENIOR', 'Senior staff', ['applies_to' => ['grade' => ['G2']], 'other_conditions' => ['Business unit']]),
        HumiqCatalogueFactory::structure('STANDARD', 'Standard'),
    ]];
}

test('RMS reads HumIQ\'s lists with the connection\'s API key and keeps what the contract defines', function (): void {
    $lists = HumiqCatalogueFactory::lists();
    $lists['grade'][] = ['name' => 'A record without a code'];
    $lists['grade'][0]['salary'] = 'not part of the contract';
    Http::fake([HUMIQ_MASTERS_URL => Http::response(['data' => ['generated_at' => now()->toIso8601String(), ...$lists]])]);

    app(HumiqConnectionService::class)->refreshLists($this->humiq->admin);

    $catalogue = HumiqCatalogue::query()->sole();

    Http::assertSent(fn (Request $request): bool => $request->url() === HUMIQ_MASTERS_URL && $request->method() === 'GET' && $request->hasHeader('X-Api-Key'));
    expect($catalogue)->last_error->toBeNull()->fetched_at->not->toBeNull()
        ->and(array_keys($catalogue->lists))->toEqualCanonicalizing(array_keys(HumiqLists::LABELS))
        ->and(array_column($catalogue->lists['grade'], 'code'))->toBe(['G1', 'G2'])
        ->and($catalogue->lists['grade'][0])->not->toHaveKey('salary')
        ->and(app(HumiqCatalogues::class)->lists()->options('salary_structure'))->toBe(['STANDARD' => 'Standard (STANDARD)']);
});

test('a failed read keeps the lists RMS has and says why', function (Closure $answer, string $error): void {
    humiqListsStored();
    Http::fake([HUMIQ_MASTERS_URL => $answer]);

    expect(fn () => app(HumiqConnectionService::class)->refreshLists($this->humiq->admin))->toThrow(DomainException::class, $error)
        ->and(HumiqCatalogue::query()->sole()->last_error)->toContain($error)
        ->and(app(HumiqCatalogues::class)->lists()->options('level'))->toBe(['L1' => 'Level 1 (L1)']);
})->with([
    'HumIQ is older than contract 1.2' => [fn (): mixed => Http::response(['message' => 'Not found.'], 404), 'needs an update'],
    'the key may not read them' => [fn (): mixed => Http::response(['message' => 'Forbidden.', 'code' => 'forbidden'], 403), 'HumIQ answered 403'],
    'unreachable' => [Factory::failedConnection(), 'Could not reach HumIQ'],
    'not the contract\'s answer' => [fn (): mixed => Http::response(['data' => ['company' => []]]), 'could not be read'],
]);

test('the sweep reads the lists every six hours, and an hour after a failed read', function (): void {
    $reads = 0;
    Http::fake([HUMIQ_MASTERS_URL => function () use (&$reads): mixed {
        $reads++;

        return $reads === 2 ? Http::response([], 503) : Http::response(['data' => HumiqCatalogueFactory::lists()]);
    }]);
    $readsAfter = function (int $minutes) use (&$reads): int {
        $this->travel($minutes)->minutes();
        $this->artisan('integrations:sweep')->assertSuccessful();

        return $reads;
    };

    expect($readsAfter(0))->toBe(1)
        ->and($readsAfter(300))->toBe(1)
        ->and($readsAfter(61))->toBe(2)
        ->and($readsAfter(30))->toBe(2)
        ->and($readsAfter(31))->toBe(3);
});

test('pointing the connection at another HumIQ drops the old one\'s lists and reads the new ones', function (): void {
    humiqListsStored(links: ['location' => ['7' => 'BLR']]);
    Http::fake(['https://humiq.example.com/api/v1/integrations/rms-new/masters' => Http::response(['data' => [...HumiqCatalogueFactory::lists(), 'grade' => [HumiqCatalogueFactory::entry('M1', 'Manager 1')]]])]);

    app(HumiqConnectionService::class)->configure($this->humiq->admin, ['base_url' => 'https://humiq.example.com', 'system_code' => 'rms-new']);

    expect(app(HumiqCatalogues::class)->lists()->options('grade'))->toBe(['M1' => 'Manager 1 (M1)'])
        ->and(HumiqCatalogue::query()->sole()->links)->toBe(['location' => [7 => 'BLR']]);
});

test('an RMS value finds its HumIQ record by the saved match, then HumIQ\'s own mapping, then the same name', function (array $locations, array $links, ?string $company, ?string $expected): void {
    $lists = new HumiqLists([...HumiqCatalogueFactory::lists(), 'location' => $locations], ['location' => $links]);

    expect($lists->match('location', '7', 'Bengaluru ', $company))->toBe($expected);
})->with([
    'same name, spacing and case apart' => [fn (): array => [HumiqCatalogueFactory::entry('BLR', 'BENGALURU')], [], null, 'BLR'],
    'mapped in HumIQ before the name' => [fn (): array => [HumiqCatalogueFactory::entry('BLR', 'Bengaluru'), HumiqCatalogueFactory::entry('BLR2', 'Whitefield', aliases: ['Bengaluru'])], [], null, 'BLR2'],
    'matched in RMS before both' => [fn (): array => [HumiqCatalogueFactory::entry('BLR', 'Bengaluru'), HumiqCatalogueFactory::entry('HO', 'Head office')], ['7' => 'HO'], null, 'HO'],
    'a match HumIQ no longer has' => [fn (): array => [HumiqCatalogueFactory::entry('BLR', 'Bengaluru')], ['7' => 'GONE'], null, 'BLR'],
    'two records of that name' => [fn (): array => [HumiqCatalogueFactory::entry('BLR', 'Bengaluru'), HumiqCatalogueFactory::entry('BLR2', 'Bengaluru')], [], null, null],
    'two, one of them in the hire\'s company' => [fn (): array => [HumiqCatalogueFactory::entry('BLR', 'Bengaluru', ['ACMEH']), HumiqCatalogueFactory::entry('BLR2', 'Bengaluru', ['OTHER'])], [], 'ACMEH', 'BLR'],
    'no such name' => [fn (): array => [HumiqCatalogueFactory::entry('PUN', 'Pune')], [], null, null],
]);

test('a salary structure applies only as HumIQ would apply it on the joining date', function (array $version, array $codes, ?string $problem): void {
    $lists = new HumiqLists([...HumiqCatalogueFactory::lists(), 'salary_structure' => [HumiqCatalogueFactory::structure('REG', 'Regular', $version)]]);

    expect($lists->structureProblem('REG', ['company' => 'ACMEH', ...$codes], 'INR', '2027-01-04'))->toBe($problem);
})->with([
    'in force, for everybody' => [[], [], null],
    'starts later' => [['effective_from' => '2027-04-01'], [], 'Regular is not in force on 4 Jan 2027.'],
    'ended before' => [['effective_to' => '2027-01-03'], [], 'Regular is not in force on 4 Jan 2027.'],
    'last day' => [['effective_to' => '2027-01-04'], [], null],
    'another currency' => [['currency' => 'USD'], [], 'Regular is in USD, this offer is in INR.'],
    'another company' => [['company' => 'OTHER'], [], 'Regular is only for company OTHER.'],
    'the hire\'s grade' => [['applies_to' => ['grade' => ['G1', 'G2']]], ['grade' => 'G2'], null],
    'another grade' => [['applies_to' => ['grade' => ['G1']]], ['grade' => 'G2'], 'Regular is only for grade Grade 1.'],
    'grade not chosen' => [['applies_to' => ['grade' => ['G1', 'G2']]], [], 'Regular is only for grade Grade 1 or Grade 2. Choose the grade.'],
]);

test('a hand-over carries HumIQ\'s codes, the only salary structure that applies and the whole pay', function (): void {
    humiqListsStored();
    $joining = HumiqWorld::readyForHandover();
    lifecycleFixture(fn () => $joining->offer->forceFill(['variable_salary' => 200000, 'fixed_salary' => 1000000, 'joining_bonus' => 50000])->save());

    app(HumiqHandovers::class)->handOver($joining, $this->humiq->admin, ['humiq_grade_code' => 'G1']);

    $data = HumiqWorld::sentEvents()[0]['data'];

    expect($data['offer'])->toMatchArray(['ctc' => '1200000.00', 'variable_pay' => '200000.00', 'joining_bonus' => '50000.00', 'currency' => 'INR', 'salary_template' => 'STANDARD'])
        ->and($data['position'])->toEqual([
            'company' => 'Acme Hiring', 'location' => 'Bengaluru', 'department' => 'Engineering', 'designation' => 'Software Engineer', 'grade' => 'Grade 1', 'level' => null, 'employment_type' => 'Permanent',
            'shift' => 'General', 'employee_category' => 'Staff', 'business_unit' => null, 'division' => null, 'team' => null, 'work_mode' => null, 'cost_centre' => null,
            'codes' => ['company' => 'ACMEH', 'location' => 'BLR', 'department' => 'ENG', 'designation' => 'SWE', 'grade' => 'G1', 'level' => null, 'employment_type' => 'PERM',
                'shift' => 'GEN', 'employee_category' => 'STAFF', 'business_unit' => null, 'division' => null, 'team' => null, 'work_mode' => null, 'cost_centre' => null],
        ])
        ->and($joining->offer->fresh())->humiq_company_code->toBe('ACMEH')->humiq_structure_code->toBe('STANDARD')
        ->and(AuditLog::query()->where('action', 'humiq_handover_approved')->sole()->changes['humiq_codes'])->toMatchArray(['location' => 'BLR', 'salary_structure' => 'STANDARD']);
});

test('without HumIQ\'s lists a hand-over goes as before: names, no codes, and no bonus said to be none', function (): void {
    app(HumiqHandovers::class)->handOver(HumiqWorld::readyForHandover(), $this->humiq->admin);

    $data = HumiqWorld::sentEvents()[0]['data'];

    expect($data['offer'])->toMatchArray(['ctc' => '1200000.00', 'joining_bonus' => '0.00', 'salary_template' => null])
        ->and($data['position'])->toMatchArray(['location' => 'Bengaluru', 'grade' => null, 'codes' => null]);
});

test('nothing is sent while HumIQ would have to guess', function (Closure $lists, string $problem): void {
    humiqListsStored($lists());
    $joining = HumiqWorld::readyForHandover();

    expect(fn () => app(HumiqHandovers::class)->handOver($joining, $this->humiq->admin))->toThrow(DomainException::class, $problem)
        ->and(HumiqHandover::query()->exists())->toBeFalse()
        ->and(IntegrationOutboxEvent::query()->exists())->toBeFalse();
})->with([
    'a location HumIQ does not know' => [fn (): array => ['location' => [HumiqCatalogueFactory::entry('PUN', 'Pune')]], 'HumIQ does not know the location "Bengaluru"'],
    'several companies, none named like the organisation' => [fn (): array => ['company' => [['code' => 'A', 'name' => 'A Ltd', 'aliases' => []], ['code' => 'B', 'name' => 'B Ltd', 'aliases' => []]]], 'Choose the company'],
    'several salary structures apply' => [fn (): array => ['salary_structure' => [HumiqCatalogueFactory::structure('ONE', 'One'), HumiqCatalogueFactory::structure('TWO', 'Two')]], 'Choose the salary structure'],
    'the only one needs a grade' => [fn (): array => ['salary_structure' => [HumiqCatalogueFactory::structure('ONE', 'One', ['applies_to' => ['grade' => ['G1']]])]], 'One is only for grade Grade 1. Choose the grade.'],
    'none is in force on the joining date' => [fn (): array => ['salary_structure' => [HumiqCatalogueFactory::structure('ONE', 'One', ['effective_from' => '2027-04-01'])]], 'One is not in force on 4 Jan 2027.'],
]);

test('the approver settles what is open in the hand-over window; matches are remembered for the next hire', function (): void {
    humiqListsStored(['location' => [HumiqCatalogueFactory::entry('PUN', 'Pune'), HumiqCatalogueFactory::entry('BLR-HO', 'Head office')], ...humiqListsStructuresByGrade()]);
    $joining = HumiqWorld::readyForHandover();
    $location = Location::query()->where('name', 'Bengaluru')->sole();
    $this->actingAs($this->humiq->admin);

    Livewire::test(ViewCandidateJoining::class, ['record' => $joining->getRouteKey()])
        ->mountAction('handOverToHumiq')
        ->assertMountedActionModalSee(['Location "Bengaluru" in HumIQ', 'Location: Bengaluru is not matched to a HumIQ record yet', 'Choose the salary structure', 'Company: Acme Hiring (ACMEH)'])
        ->fillForm(['matches' => ['location' => 'BLR-HO'], 'humiq_grade_code' => 'G2', 'humiq_structure_code' => 'SENIOR'])
        ->assertMountedActionModalSee(['Location: Head office (BLR-HO)', 'also limited by business unit'])
        ->callMountedAction()
        ->assertHasNoErrors()
        ->assertNotified('Hand-over HO-2026-000001 sent to HumIQ');

    $sent = HumiqWorld::sentEvents();

    expect(array_column($sent, 'event_type'))->toBe(['candidate.handed_over'])
        ->and($sent[0]['data']['offer']['salary_template'])->toBe('SENIOR')
        ->and($sent[0]['data']['position'])->toMatchArray(['location' => 'Bengaluru', 'grade' => 'Grade 2'])
        ->and($sent[0]['data']['position']['codes'])->toMatchArray(['location' => 'BLR-HO', 'grade' => 'G2'])
        ->and($joining->offer->fresh())->humiq_grade_code->toBe('G2')->humiq_structure_code->toBe('SENIOR')
        ->and(app(HumiqCatalogues::class)->lists()->match('location', (string) $location->id, 'Bengaluru'))->toBe('BLR-HO')
        ->and(AuditLog::query()->where('action', 'humiq_value_matched')->sole()->changes)->toMatchArray(['list' => 'location', 'value' => 'Bengaluru', 'humiq_code' => 'BLR-HO']);
});

test('the same choices are asked when handing over from the candidate page', function (): void {
    humiqListsStored(humiqListsStructuresByGrade());
    $joining = HumiqWorld::readyForHandover();
    $this->actingAs($this->humiq->admin);

    Livewire::test(ApplicationWorkspace::class, ['applicationId' => $joining->candidate_application_id])
        ->callAction(TestAction::make('joiningHandOverToHumiq')->arguments(['record' => $joining->id]), ['humiq_grade_code' => 'G2', 'humiq_structure_code' => 'SENIOR'])
        ->assertHasNoErrors()
        ->assertNotified('Hand-over HO-2026-000001 sent to HumIQ');

    expect(HumiqWorld::sentEvents()[0]['data']['offer']['salary_template'])->toBe('SENIOR');
});

test('the HumIQ structure linked to the offer\'s own salary structure is taken by itself, and the approver is told what to set there for this person', function (): void {
    humiqListsStored(['salary_structure' => [HumiqCatalogueFactory::structure('ONE', 'One'), HumiqCatalogueFactory::structure('TWO', 'Two')]]);
    $joining = HumiqWorld::readyForHandover();
    $structure = SalaryStructure::factory()->create(['humiq_structure_code' => 'TWO']);
    $structure->update(['statutory' => array_replace_recursive($structure->statutory, ['gratuity' => ['in_ctc' => true], 'variable' => ['in_ctc' => true]])]);
    $options = ['given' => ['pf' => false], 'amounts' => ['conveyance_allowance' => 1600]];
    $breakup = app(OfferSalary::class)->withStructure($structure, 600000, 60000, $options, null, '2027-01-04')->toArray();
    lifecycleFixture(fn () => $joining->offer->forceFill(['salary_breakup' => $breakup, 'salary_options' => $options])->save());
    $this->actingAs($this->humiq->admin);

    Livewire::test(ViewCandidateJoining::class, ['record' => $joining->getRouteKey()])
        ->mountAction('handOverToHumiq')
        ->assertMountedActionModalSee([
            'Salary structure: Two (TWO)',
            'Part of the CTC on this offer, so it has to be in HumIQ too: gratuity (the company\'s setting) and variable pay (the salary structure).',
            'Enter in HumIQ for this person too: Conveyance allowance ₹1,600 a month.',
            'Not given on this offer: PF. Switch it off for this person in HumIQ too.',
        ])
        ->fillForm(['humiq_grade_code' => 'G1'])
        ->callMountedAction()
        ->assertHasNoErrors();

    // HumIQ works the salary out itself: it gets the CTC and the structure, never our breakup.
    expect(HumiqWorld::sentEvents()[0]['data']['offer'])
        ->salary_template->toBe('TWO')
        ->not->toHaveKeys(['statutory', 'salary_breakup']);
});

test('the approver is told the figures the formulas read for this person', function (): void {
    humiqListsStored(['salary_structure' => [HumiqCatalogueFactory::structure('ONE', 'One')]]);
    $joining = HumiqWorld::readyForHandover();
    $structure = SalaryStructure::factory()->create(['humiq_structure_code' => 'ONE', 'components' => [
        ['name' => 'Basic', 'type' => 'earning', 'category' => 'basic', 'calculation' => 'percent_of_ctc', 'value' => 50],
        ['name' => 'Km a month', 'type' => 'input'],
        ['name' => 'Travel', 'type' => 'reimbursement', 'calculation' => 'formula', 'formula' => 'km_a_month * 8.5'],
        ['name' => 'Special allowance', 'type' => 'earning', 'calculation' => 'balance'],
    ]]);
    $options = ['amounts' => ['km_a_month' => 412.5]];
    $breakup = app(OfferSalary::class)->withStructure($structure, 600000, 0, $options, null, '2027-01-04')->toArray();
    lifecycleFixture(fn () => $joining->offer->forceFill(['salary_breakup' => $breakup, 'salary_options' => $options])->save());
    $this->actingAs($this->humiq->admin);

    Livewire::test(ViewCandidateJoining::class, ['record' => $joining->getRouteKey()])
        ->mountAction('handOverToHumiq')
        ->assertMountedActionModalSee('Enter in HumIQ for this person too: Km a month 412.5 (for the formulas).');
});

test('the approver is told to have the company\'s PF over the CTC and the statutory bonus in it in HumIQ too', function (): void {
    humiqListsStored(['salary_structure' => [HumiqCatalogueFactory::structure('ONE', 'One')]]);
    $joining = HumiqWorld::readyForHandover();
    $structure = SalaryStructure::factory()->create(['humiq_structure_code' => 'ONE']);
    $structure->update(['statutory' => array_replace_recursive($structure->statutory, ['pf' => ['in_ctc' => false], 'bonus' => ['on' => true, 'in_ctc' => true]])]);
    $breakup = app(OfferSalary::class)->withStructure($structure, 360000, 0, null, null, '2027-01-04');
    lifecycleFixture(fn () => $joining->offer->forceFill(['salary_breakup' => $breakup->toArray()])->save());
    $this->actingAs($this->humiq->admin);

    Livewire::test(ViewCandidateJoining::class, ['record' => $joining->getRouteKey()])
        ->mountAction('handOverToHumiq')
        ->assertMountedActionModalSee([
            'Part of the CTC on this offer, so it has to be in HumIQ too: the statutory bonus (the salary structure).',
            'Over the CTC on this offer, so it has to be in HumIQ too: the company\'s PF (the salary structure).',
        ]);
});

test('the approver is told what of the company\'s PF is over the CTC, its charges alone or all of it', function (array $pf, string $over): void {
    humiqListsStored(['salary_structure' => [HumiqCatalogueFactory::structure('ONE', 'One')]]);
    $joining = HumiqWorld::readyForHandover();
    $structure = SalaryStructure::factory()->create(['humiq_structure_code' => 'ONE']);
    $structure->update(['statutory' => array_replace_recursive($structure->statutory, ['pf' => $pf])]);
    $breakup = app(OfferSalary::class)->withStructure($structure, 360000, 0, null, null, '2027-01-04');
    lifecycleFixture(fn () => $joining->offer->forceFill(['salary_breakup' => $breakup->toArray()])->save());
    $this->actingAs($this->humiq->admin);

    Livewire::test(ViewCandidateJoining::class, ['record' => $joining->getRouteKey()])
        ->mountAction('handOverToHumiq')
        ->assertMountedActionModalSee("Over the CTC on this offer, so it has to be in HumIQ too: {$over}.");
})->with([
    'the charges alone' => [['charges_in_ctc' => false], 'the PF administration and insurance charges (the salary structure: PF admin & EDLI charges)'],
    'the PF with them' => [['in_ctc' => false, 'charges_in_ctc' => false], 'the company\'s PF (the salary structure)'],
]);

test('a salary structure the chosen grade rules out is taken back before it can be sent', function (): void {
    humiqListsStored(humiqListsStructuresByGrade());
    $joining = HumiqWorld::readyForHandover();
    $this->actingAs($this->humiq->admin);

    Livewire::test(ViewCandidateJoining::class, ['record' => $joining->getRouteKey()])
        ->mountAction('handOverToHumiq')
        ->fillForm(['humiq_grade_code' => 'G1', 'humiq_structure_code' => 'JUNIOR'])
        ->fillForm(['humiq_grade_code' => 'G2'])
        ->assertSchemaStateSet(['humiq_structure_code' => null])
        ->callMountedAction()
        ->assertHasFormErrors(['humiq_structure_code' => 'required']);

    expect(HumiqHandover::query()->exists())->toBeFalse();
});

test('a match made for one company is taken back when another company is chosen', function (): void {
    humiqListsStored([
        'company' => [['code' => 'A', 'name' => 'A Ltd', 'aliases' => []], ['code' => 'B', 'name' => 'B Ltd', 'aliases' => []]],
        'location' => [HumiqCatalogueFactory::entry('PUN', 'Pune', ['A'])],
    ]);
    $joining = HumiqWorld::readyForHandover();
    $this->actingAs($this->humiq->admin);

    Livewire::test(ViewCandidateJoining::class, ['record' => $joining->getRouteKey()])
        ->mountAction('handOverToHumiq')
        ->fillForm(['humiq_company_code' => 'A', 'matches' => ['location' => 'PUN']])
        ->assertSchemaStateSet(['matches.location' => 'PUN'])
        ->fillForm(['humiq_company_code' => 'B'])
        ->assertSchemaStateSet(['matches.location' => null]);
});

test('matches are settled for the company chosen with them, not the one the offer had', function (): void {
    humiqListsStored([
        'company' => [['code' => 'A', 'name' => 'A Ltd', 'aliases' => []], ['code' => 'B', 'name' => 'B Ltd', 'aliases' => []]],
        'location' => [HumiqCatalogueFactory::entry('BLR', 'Bengaluru', ['A']), HumiqCatalogueFactory::entry('HO-B', 'Head office', ['B'])],
    ]);
    $joining = HumiqWorld::readyForHandover();
    app(OfferService::class)->updateTerms($joining->offer, ['humiq_company_code' => 'A']);

    app(HumiqHandovers::class)->handOver($joining, $this->humiq->admin, ['humiq_company_code' => 'B', 'humiq_grade_code' => 'G1', 'matches' => ['location' => 'HO-B']]);

    expect(collect(HumiqWorld::sentEvents())->last()['data']['position']['codes'])->toMatchArray(['company' => 'B', 'location' => 'HO-B']);
});

test('a match made in a hand-over that fails is not kept', function (): void {
    humiqListsStored(['location' => [HumiqCatalogueFactory::entry('PUN', 'Pune')], 'salary_structure' => [HumiqCatalogueFactory::structure('ONE', 'One'), HumiqCatalogueFactory::structure('TWO', 'Two')]]);
    $joining = HumiqWorld::readyForHandover();

    expect(fn () => app(HumiqHandovers::class)->handOver($joining, $this->humiq->admin, ['matches' => ['location' => 'PUN']]))->toThrow(DomainException::class, 'Choose the salary structure')
        ->and(app(HumiqCatalogues::class)->unmatched())->toHaveKey('location')
        ->and(AuditLog::query()->where('action', 'humiq_value_matched')->exists())->toBeFalse();
});

test('the hand-over window reads the lists again first when they are old', function (): void {
    humiqListsStored();
    $this->travel(11)->minutes();
    Http::fake([HUMIQ_MASTERS_URL => Http::response(['data' => [...HumiqCatalogueFactory::lists(), 'salary_structure' => [HumiqCatalogueFactory::structure('NEW', 'New this week')]]])]);
    $joining = HumiqWorld::readyForHandover();
    $this->actingAs($this->humiq->admin);

    Livewire::test(ViewCandidateJoining::class, ['record' => $joining->getRouteKey()])
        ->mountAction('handOverToHumiq')
        ->assertMountedActionModalSee('New this week (NEW)');
});

test('the offer form chooses the salary structure in one place, and HumIQ gets the one linked to it', function (): void {
    humiqListsStored([...humiqListsStructuresByGrade()]);
    $offer = HumiqWorld::readyForHandover()->offer;
    $requisition = $offer->candidateApplication->requisition;
    lifecycleFixture(fn () => $offer->forceFill(['status' => OfferStatus::Draft, 'accepted_at' => null, 'location_id' => $requisition->location_id, 'designation_id' => $requisition->designation_id])->save());
    $junior = SalaryStructure::factory()->create(['name' => 'Junior', 'humiq_structure_code' => 'JUNIOR']);
    SalaryStructure::factory()->default()->create(['name' => 'Everybody', 'humiq_structure_code' => 'STANDARD']);
    $this->actingAs($this->humiq->admin);

    // Owner, 2026-12-25: there were two places to choose a structure; HumIQ's now follows the one chosen for RMS.
    Livewire::test(EditOffer::class, ['record' => $offer->getRouteKey()])
        ->assertSee('Salary in HumIQ')
        ->assertFormFieldDoesNotExist('humiq_structure_code')
        ->fillForm(['humiq_grade_code' => 'G1', 'salary_structure_id' => $junior->id])
        ->assertSee('Salary structure: Junior staff')
        ->call('save')
        ->assertHasNoErrors();

    $offer->refresh();

    expect($offer)->humiq_grade_code->toBe('G1')->humiq_structure_code->toBeNull()->salary_structure_id->toBe($junior->id)
        ->and(HumiqPlacement::of($offer, app(HumiqCatalogues::class)->lists())->structure)->toBe('JUNIOR')
        ->and(IntegrationOutboxEvent::query()->exists())->toBeFalse();
});

test('the offer form says nothing of HumIQ until HumIQ has given its lists', function (): void {
    $offer = HumiqWorld::offer();
    $this->actingAs($this->humiq->admin);

    Livewire::test(EditOffer::class, ['record' => $offer->getRouteKey()])->assertDontSee('Salary in HumIQ');
});

test('a structure changed after release reaches HumIQ as a revision of the offer, with the same terms', function (): void {
    humiqListsStored(humiqListsStructuresByGrade());
    $offer = $this->humiq->release(HumiqWorld::offer());

    app(OfferService::class)->updateTerms($offer->fresh(), ['humiq_grade_code' => 'G2', 'humiq_structure_code' => 'SENIOR']);

    $sent = HumiqWorld::sentEvents();

    expect(array_column($sent, 'event_type'))->toBe(['offer.released', 'offer.revised'])
        ->and($sent[1]['data']['offer'])->toMatchArray(['salary_template' => 'SENIOR', 'ctc' => $sent[0]['data']['offer']['ctc']])
        ->and($sent[1]['data']['position']['codes']['grade'])->toBe('G2');
});

test('an offer takes only what HumIQ offers', function (): void {
    humiqListsStored();

    expect(fn () => app(OfferService::class)->updateTerms(HumiqWorld::offer(), ['humiq_structure_code' => 'INVENTED']))
        ->toThrow(DomainException::class, 'HumIQ does not offer the salary structure INVENTED');
});

test('an administrator reads the lists and matches a value on the HumIQ page', function (): void {
    Http::fake([HUMIQ_MASTERS_URL => Http::response(['data' => HumiqCatalogueFactory::lists()])]);
    $location = Location::factory()->create(['name' => 'Bangalore Office']);
    $this->actingAs($this->humiq->admin);

    Livewire::test(HumiqIntegration::class)
        ->assertActionHidden('matchValue')
        ->callAction('refreshLists')
        ->assertNotified('HumIQ\'s lists are up to date')
        ->assertSee('Bangalore Office')
        ->callAction('matchValue', ['list' => 'location', 'value' => (string) $location->id, 'code' => 'BLR'])
        ->assertNotified('Matched')
        ->assertDontSee('Bangalore Office');

    expect(app(HumiqCatalogues::class)->lists()->match('location', (string) $location->id, 'Bangalore Office'))->toBe('BLR');
});

test('matching and refreshing need integrations.manage', function (): void {
    humiqListsStored();
    $manager = $this->humiq->releaser->user;

    expect(fn () => app(HumiqConnectionService::class)->matchValue($manager, 'employment_type', EmploymentType::Contract->value, 'PERM'))->toThrow(DomainException::class, 'integrations.manage')
        ->and(fn () => app(HumiqConnectionService::class)->refreshLists($manager))->toThrow(DomainException::class, 'integrations.manage')
        ->and(HumiqCatalogue::query()->sole()->links)->toBe([]);
});

test('each tenant sees only its own HumIQ\'s lists and matches', function (): void {
    humiqListsStored(['grade' => [HumiqCatalogueFactory::entry('ACME1', 'Acme 1')]]);
    $beta = Tenant::factory()->create(['slug' => 'beta']);

    $betaGrades = TenantContext::current()->run($beta, function () use ($beta): array {
        $before = app(HumiqCatalogues::class)->lists();
        HumiqWorld::build($beta);
        humiqListsStored(['grade' => [HumiqCatalogueFactory::entry('BETA1', 'Beta 1')]]);

        return [$before, app(HumiqCatalogues::class)->lists()->options('grade')];
    });

    expect($betaGrades)->toBe([null, ['BETA1' => 'Beta 1 (BETA1)']])
        ->and(app(HumiqCatalogues::class)->lists()->options('grade'))->toBe(['ACME1' => 'Acme 1 (ACME1)'])
        ->and(CandidateJoining::query()->exists())->toBeFalse()
        ->and(Offer::query()->exists())->toBeFalse();
});
