<?php

use App\Enums\CandidateStage;
use App\Enums\OfferRevisionStatus;
use App\Enums\OfferStatus;
use App\Enums\SalaryBasis;
use App\Filament\Resources\Offers\Pages\CreateOffer;
use App\Filament\Resources\Offers\Pages\EditOffer;
use App\Filament\Resources\Offers\RelationManagers\RevisionsRelationManager;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\Offer;
use App\Models\RecruitmentRequisition;
use App\Models\User;
use App\Services\OfferService;
use Database\Seeders\RolePermissionSeeder;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

/*
 * One meaning of an offer's pay (OfferCompensation): the CTC is for one year, the variable pay is a part of it and the
 * fixed pay is the rest, so RMS, the offer letter and HumIQ all work from the same figure.
 */
beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    $this->recruiter = Employee::factory()->create();
    $this->manager = User::factory()->create(['employee_id' => $this->recruiter->id])->assignRole('manager');
    $this->application = CandidateApplication::factory()->create([
        'recruiter_id' => $this->recruiter->id,
        'current_stage' => CandidateStage::Selected,
        'candidate_id' => Candidate::factory()->create(['expected_salary' => 45000, 'expected_salary_basis' => SalaryBasis::MonthlyCtc])->id,
        'requisition_id' => RecruitmentRequisition::factory()->create(['salary_min' => 400000, 'salary_max' => 600000])->id,
    ]);
    $this->service = app(OfferService::class);
    actingAs($this->manager);
});

function offerPayTerms(array $pay): array
{
    return ['offer_code' => 'OFR-PAY-1', 'candidate_application_id' => test()->application->id, 'offer_date' => now(), ...$pay];
}

test('the fixed pay is always the CTC less the variable pay, whatever is sent for it', function (): void {
    $offer = $this->service->create(offerPayTerms(['offered_ctc' => 600000, 'variable_salary' => 60000, 'fixed_salary' => 999]));

    expect($offer->fresh()->only(['offered_ctc', 'variable_salary', 'fixed_salary']))->toBe(['offered_ctc' => '600000.00', 'variable_salary' => '60000.00', 'fixed_salary' => '540000.00']);

    $this->service->updateTerms($offer, ['offered_ctc' => 720000]);

    expect($offer->fresh()->fixed_salary)->toBe('660000.00');
});

test('pay figures that contradict each other are refused', function (array $pay, string $message): void {
    expect(fn () => $this->service->create(offerPayTerms($pay)))->toThrow(DomainException::class, $message)
        ->and(Offer::query()->count())->toBe(0);
})->with([
    'variable above the CTC' => [['offered_ctc' => 500000, 'variable_salary' => 500001], 'cannot be more than the CTC'],
    'variable without a CTC' => [['variable_salary' => 10000], 'Enter the CTC first'],
    'zero CTC' => [['offered_ctc' => 0], 'above zero'],
    'negative variable' => [['offered_ctc' => 500000, 'variable_salary' => -1], 'cannot be negative'],
    'negative joining bonus' => [['offered_ctc' => 500000, 'joining_bonus' => -1], 'joining bonus'],
]);

test('an offer is released only with a CTC its fixed and variable pay add up to', function (array $pay, string $message): void {
    $offer = Offer::factory()->create(['candidate_application_id' => $this->application->id, 'status' => OfferStatus::Initiated, ...$pay]);

    expect(fn () => $this->service->moveTo($offer, OfferStatus::Released, $this->recruiter))->toThrow(DomainException::class, $message)
        ->and($offer->fresh()->status)->toBe(OfferStatus::Initiated);

    $this->service->updateTerms($offer, ['offered_ctc' => 600000, 'variable_salary' => 100000]);
    $this->service->moveTo($offer, OfferStatus::Released, $this->recruiter);

    expect($offer->fresh()->status)->toBe(OfferStatus::Released)->and($offer->fresh()->fixed_salary)->toBe('500000.00');
})->with([
    'no CTC' => [['offered_ctc' => null, 'fixed_salary' => null], 'has no CTC'],
    'entered before the rule existed' => [['offered_ctc' => 600000, 'variable_salary' => 100000, 'fixed_salary' => 450000], 'do not add up to its CTC'],
]);

test('a revision works out the fixed pay when it changes the pay, and leaves it alone when it does not', function (): void {
    $offer = Offer::factory()->create(['candidate_application_id' => $this->application->id, 'status' => OfferStatus::Released, 'offered_ctc' => 600000, 'variable_salary' => 100000, 'fixed_salary' => 450000]);

    $dates = $this->service->requestRevision($offer, ['offered_ctc' => '600000.00', 'variable_salary' => '100000.00', 'expected_joining_date' => now()->addMonths(2)->toDateString()], 'Later joining', $this->manager);
    expect($dates->fixed_salary)->toBe('450000.00');
    $this->service->cancelRevision($dates, $this->manager, 'Not needed');

    expect($this->service->requestRevision($offer, ['offered_ctc' => 660000], 'Counter-offer', $this->manager)->fixed_salary)->toBe('560000.00')
        ->and(fn () => $this->service->requestRevision($offer, ['variable_salary' => 700000], 'Too much', $this->manager))->toThrow(DomainException::class);
});

test('the form works out the year from the month, the month from the year, and the fixed pay', function (): void {
    Livewire::withQueryParams(['application' => $this->application->id])->test(CreateOffer::class)
        ->fillForm(['monthly_ctc' => 50000])
        ->assertSchemaStateSet(['offered_ctc' => 600000.0, 'fixed_salary' => 600000.0])
        ->fillForm(['variable_salary' => 60000])
        ->assertSchemaStateSet(['fixed_salary' => 540000.0])
        ->fillForm(['offered_ctc' => 480000])
        ->assertSchemaStateSet(['monthly_ctc' => 40000.0, 'fixed_salary' => 420000.0])
        ->fillForm(['offer_expiry' => now()->addWeek()->toDateString(), 'expected_joining_date' => now()->addMonth()->toDateString(), 'reporting_manager_id' => Employee::factory()->create()->id, 'details_checked' => true])
        ->call('create')
        ->assertHasNoFormErrors();

    $offer = Offer::query()->sole();
    expect($offer->only(['offered_ctc', 'variable_salary', 'fixed_salary']))->toBe(['offered_ctc' => '480000.00', 'variable_salary' => '60000.00', 'fixed_salary' => '420000.00']);

    Livewire::test(EditOffer::class, ['record' => $offer->getRouteKey()])
        ->assertSchemaStateSet(['monthly_ctc' => 40000.0])
        ->fillForm(['variable_salary' => 480001])
        ->call('save')
        ->assertHasFormErrors(['variable_salary' => 'lte']);
});

test('the form sets the CTC against what the candidate expects and the budget, so a monthly figure stands out', function (mixed $ctc, ?string $warning): void {
    $page = Livewire::withQueryParams(['application' => $this->application->id])->test(CreateOffer::class)
        ->fillForm(['offered_ctc' => $ctc])
        ->assertSee('Candidate expects ₹45,000.00 / month · CTC. Budget ₹4,00,000 to ₹6,00,000 a year.');

    $warning !== null ? $page->assertSee($warning) : $page->assertDontSee(['Below the budget', 'Above the budget']);
})->with([
    'nothing typed yet' => [null, null],
    'a monthly figure' => [45000, 'Below the budget. Is this the yearly figure?'],
    'within the budget' => [540000, null],
    'above the budget' => [700000, 'Above the budget'],
]);

test('a revision requested from the offer page uses the same pay fields, and its pay needs compensation.view', function (): void {
    $offer = Offer::factory()->create(['candidate_application_id' => $this->application->id, 'status' => OfferStatus::Released, 'offered_ctc' => 600000]);

    Livewire::test(EditOffer::class, ['record' => $offer->getRouteKey()])
        ->mountAction('requestRevision')
        ->assertSchemaStateSet(['monthly_ctc' => 50000.0])
        ->fillForm(['monthly_ctc' => 55000, 'reason' => 'Counter-offer'])
        ->callMountedAction()
        ->assertHasNoErrors();

    expect($offer->revisions()->where('status', OfferRevisionStatus::Pending)->sole()->only(['offered_ctc', 'fixed_salary']))->toBe(['offered_ctc' => '660000.00', 'fixed_salary' => '660000.00']);

    $revisions = fn () => Livewire::test(RevisionsRelationManager::class, ['ownerRecord' => $offer, 'pageClass' => EditOffer::class]);
    $revisions()->assertTableColumnVisible('offered_ctc')->assertTableColumnVisible('fixed_salary');

    $this->manager->roles->each(fn ($role) => $role->revokePermissionTo('compensation.view'));
    actingAs($this->manager->fresh());
    $revisions()->assertTableColumnHidden('offered_ctc')->assertTableColumnHidden('fixed_salary')->assertTableColumnHidden('variable_salary');
});
