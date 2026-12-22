<?php

use App\Enums\HireSeparationStatus;
use App\Enums\IncentiveAdjustmentType;
use App\Enums\IncentiveCalculationStatus;
use App\Enums\JoiningStatus;
use App\Enums\OfferStatus;
use App\Enums\SeparationReason;
use App\Filament\Resources\RecruiterIncentiveCalculations\Pages\ViewRecruiterIncentiveCalculation;
use App\Filament\Resources\RecruitmentIncentiveRules\Pages\CreateRecruitmentIncentiveRule;
use App\Mail\StaffNoticeMail;
use App\Models\CandidateApplication;
use App\Models\CandidateJoining;
use App\Models\Employee;
use App\Models\HireSeparation;
use App\Models\RecruiterIncentiveCalculation;
use App\Models\RecruitmentIncentiveRule;
use App\Models\RecruitmentIncentiveSlab;
use App\Models\User;
use App\Services\ClientCurrency;
use App\Services\HireSeparationService;
use App\Services\IncentiveApprovalService;
use App\Services\OfferService;
use App\Services\RecruiterIncentiveCalculator;
use Database\Seeders\RolePermissionSeeder;
use Filament\Forms\Components\Repeater;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Feature\Api\HumiqWorld;

use function Pest\Laravel\actingAs;

/*
 * Retention and attrition in incentive rules (owner, 2026-12-22): besides the number of joinings, a rule says how long
 * the hire must stay (the retention period: a hire who leaves inside it earns nothing) and what is taken back from a
 * hire who leaves later (attrition clauses), even once paid. The hire's separation applies it once it is confirmed (in
 * RMS, or by HumIQ) and gives it back when it is withdrawn or turned down.
 */
beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-12-14T09:00:00Z'));
    $this->seed(RolePermissionSeeder::class);
});

/**
 * A rule paying a fixed amount per joining, with a retention period and attrition clauses.
 *
 * @param  list<array{days: int, percent: float|int}>  $clauses
 */
function attritionRule(float $amount, ?int $retentionDays, array $clauses = []): RecruitmentIncentiveRule
{
    return RecruitmentIncentiveRule::factory()->fixed($amount)->create([
        'retention_days' => $retentionDays,
        'attrition_clauses' => $clauses !== [] ? $clauses : null,
        'effective_from' => '2026-10-01',
    ]);
}

/**
 * A hire HumIQ has no employee for, who joined on $joinedOn, with the joining incentives priced.
 */
function attritionRmsHire(string $joinedOn, ?Employee $recruiter = null): CandidateJoining
{
    $application = CandidateApplication::factory()->create(['recruiter_id' => ($recruiter ?? Employee::factory()->create())->id]);
    $joining = CandidateJoining::factory()->withAcceptedOffer()->create(['candidate_application_id' => $application->id, 'status' => JoiningStatus::Joined, 'actual_doj' => $joinedOn]);
    app(RecruiterIncentiveCalculator::class)->calculateForJoining($joining);

    return $joining;
}

/**
 * A hire HumIQ has as employee EMP-0042, joined on $joinedOn (the joining incentives are priced when HumIQ says so).
 */
function attritionHumiqHire(HumiqWorld $world, string $joinedOn): CandidateJoining
{
    $offer = app(OfferService::class)->moveTo($world->release(HumiqWorld::offer())->fresh(), OfferStatus::Accepted, $world->releaser);

    HumiqWorld::webhook($world->connection, 'employee.created', HumiqWorld::employeeCreated($offer), 'dlv_created')->assertStatus(202);
    HumiqWorld::webhook($world->connection, 'employee.joined', ['employee_id' => 'hq_emp_42', 'employee_code' => 'EMP-0042', 'effective_date' => $joinedOn], 'dlv_joined')->assertStatus(202);

    return CandidateJoining::query()->where('offer_id', $offer->id)->sole();
}

/**
 * HumIQ's employee.separation_* webhook for EMP-0042.
 *
 * @param  array<string, mixed>  $separation
 */
function attritionWebhook(HumiqWorld $world, string $event, array $separation, string $delivery): void
{
    HumiqWorld::webhook($world->connection, $event, [
        'employee_id' => 'hq_emp_42', 'employee_code' => 'EMP-0042',
        'separation' => ['exit_number' => 'EX-2026-0007', 'type' => 'resignation', 'status' => 'notice', ...$separation],
    ], $delivery)->assertStatus(202);
}

function attritionIncentiveOf(CandidateJoining $joining): RecruiterIncentiveCalculation
{
    return RecruiterIncentiveCalculation::query()->where('candidate_application_id', $joining->candidate_application_id)->sole();
}

function attritionLeave(CandidateJoining $joining, User $by, string $lastWorkingDay): HireSeparation
{
    return app(HireSeparationService::class)->raise($joining, $by, ['last_working_day' => $lastWorkingDay, 'reason' => SeparationReason::Resignation->value]);
}

/**
 * @param  array<string, mixed>  $terms
 */
function attritionRuleForm(array $terms): array
{
    return ['name' => 'Joining bonus', 'trigger_event' => 'joining', 'payout_type' => 'fixed', 'fixed_amount' => 2000, 'effective_from' => '2026-12-01', 'is_active' => true, ...$terms];
}

test('an incentive rule takes a retention period and attrition clauses besides the joinings', function (): void {
    actingAs(staffMember('chro'));
    $undoRepeaterFake = Repeater::fake();

    Livewire::test(CreateRecruitmentIncentiveRule::class)
        ->fillForm(attritionRuleForm(['retention_days' => 90, 'attrition_clauses' => [['days' => 365, 'percent' => 25], ['days' => 180, 'percent' => 50]]]))
        ->call('create')
        ->assertHasNoFormErrors();

    $undoRepeaterFake();
    $rule = RecruitmentIncentiveRule::query()->sole();

    expect($rule->retention_days)->toBe(90)
        ->and($rule->attritionClauses())->toBe([['days' => 180, 'percent' => 50.0], ['days' => 365, 'percent' => 25.0]])
        ->and($rule->retentionSummary())->toBe('90-day retention · 50% back if the hire leaves before 180 days · 25% back if the hire leaves before 365 days');
});

test('attrition clauses that cannot work are refused, on the form and on the rule', function (array $clauses, string $message): void {
    actingAs(staffMember('chro'));
    $undoRepeaterFake = Repeater::fake();

    Livewire::test(CreateRecruitmentIncentiveRule::class)
        ->fillForm(attritionRuleForm(['retention_days' => 90, 'attrition_clauses' => $clauses]))
        ->call('create')
        ->assertHasFormErrors(['attrition_clauses']);

    $undoRepeaterFake();

    expect(RecruitmentIncentiveRule::query()->count())->toBe(0)
        ->and(fn () => attritionRule(2000, 90, $clauses))->toThrow(DomainException::class, $message);
})->with([
    'inside the retention period' => [[['days' => 90, 'percent' => 50]], 'An attrition clause must be longer than the 90-day retention period: a hire who leaves inside it already earns nothing.'],
    'the same period twice' => [[['days' => 180, 'percent' => 50], ['days' => 180, 'percent' => 25]], 'Two attrition clauses have the same period (180 days).'],
]);

test('the retention period takes all of it back, then the shortest attrition clause the hire did not complete', function (int $daysServed, ?float $percent): void {
    $rule = new RecruitmentIncentiveRule(['retention_days' => 90, 'attrition_clauses' => [['days' => 365, 'percent' => 25], ['days' => 180, 'percent' => 50]]]);

    expect($rule->recoveryFor($daysServed)['percent'] ?? null)->toBe($percent);
})->with([
    'left on the joining day' => [0, 100.0],
    'a day short of the retention period' => [89, 100.0],
    'the retention period served' => [90, 50.0],
    'a day short of 180' => [179, 50.0],
    '180 days served' => [180, 25.0],
    'a day short of a year' => [364, 25.0],
    'a year served' => [365, null],
]);

test('a used rule keeps its retention and attrition terms, and its other fields still save', function (): void {
    $rule = attritionRule(2000, 90, [['days' => 180, 'percent' => 50]]);
    attritionRmsHire('2026-12-08');
    $rule->refresh()->update(['name' => 'Joining bonus 2026']);

    expect($rule->fresh()->name)->toBe('Joining bonus 2026')
        ->and(fn () => $rule->fresh()->update(['attrition_clauses' => [['days' => 200, 'percent' => 50]]]))->toThrow(DomainException::class, 'its terms are locked');
});

test('a hire who leaves inside the retention period earns nothing, and a withdrawn separation gives it back', function (): void {
    attritionRule(2000, 90);
    $joining = attritionRmsHire('2026-12-08');
    $recruiter = HumiqWorld::recruiterOf($joining->candidateApplication);
    $name = $joining->candidateApplication->candidate->full_name;
    $incentive = attritionIncentiveOf($joining);

    $separation = attritionLeave($joining, $recruiter, '2026-12-12');

    $note = "{$name} left after 4 days, before the 90-day retention period was over ({$separation->reference}): the whole incentive is taken back.";
    $incentive->refresh();

    expect($separation->status)->toBe(HireSeparationStatus::Recorded)
        ->and($incentive->status)->toBe(IncentiveCalculationStatus::Calculated)
        ->and($incentive->effectiveAmount())->toBe(0.0)
        ->and($incentive->isForfeited())->toBeTrue()
        ->and($incentive->recovery_note)->toBe($note)
        ->and($incentive->adjustments()->sole())->adjustment_type->toBe(IncentiveAdjustmentType::Recovery)->hire_separation_id->toBe($separation->id)
        ->and(bellOf($recruiter)['Incentive taken back'] ?? null)->toBe(ClientCurrency::format(2000.0)." of your incentive for {$name} is taken back. {$note}");

    actingAs(staffMember('chro'));
    Livewire::test(ViewRecruiterIncentiveCalculation::class, ['record' => $incentive->getRouteKey()])->assertSee($note);

    $this->travelTo(Carbon::parse('2027-03-10T09:00:00Z'));
    $this->artisan('incentives:release-matured')->assertSuccessful();

    expect($incentive->fresh()->status)->toBe(IncentiveCalculationStatus::Calculated)
        ->and(fn () => app(IncentiveApprovalService::class)->submitForVerification($incentive->fresh()))->toThrow(DomainException::class, 'Nothing is left to pay on this incentive');

    app(HireSeparationService::class)->withdraw($separation, $recruiter, 'Raised for the wrong person.');
    $incentive->refresh();

    expect($incentive->effectiveAmount())->toBe(2000.0)
        ->and($incentive->recovery_percent)->toBeNull()
        ->and($incentive->adjustments()->reorder('id')->pluck('reason')->last())->toBe("Separation {$separation->reference} was withdrawn: what it took back is given back.")
        ->and(bellOf($recruiter))->toHaveKey('Incentive given back');

    $this->artisan('incentives:release-matured')->assertSuccessful();

    expect($incentive->fresh()->status)->toBe(IncentiveCalculationStatus::PendingVerification);
});

test('while HumIQ has still to approve the separation the incentive waits; once approved the attrition share is taken back, and a moved last day corrects it', function (): void {
    $world = HumiqWorld::build($this->tenant);
    HumiqWorld::fakeHumiq(HumiqWorld::accepted());
    attritionRule(3000, null, [['days' => 30, 'percent' => 50]]);
    $joining = attritionHumiqHire($world, '2026-12-01');
    $recruiter = HumiqWorld::recruiterOf($joining->candidateApplication);
    $incentive = attritionIncentiveOf($joining);
    $approvals = app(IncentiveApprovalService::class);

    $separation = attritionLeave($joining, $recruiter, '2026-12-14');

    expect($separation->status)->toBe(HireSeparationStatus::AwaitingHumiq)
        ->and($incentive->fresh()->effectiveAmount())->toBe(3000.0)
        ->and(fn () => $approvals->approve($incentive->fresh()))->toThrow(DomainException::class, "This incentive waits for HumIQ: separation {$separation->reference} says the hire left after 13 days.");

    attritionWebhook($world, 'employee.separation_started', ['rms_reference' => $separation->reference, 'last_working_day' => '2026-12-14'], 'dlv_started');
    $approvals->approve($incentive->fresh());
    $incentive->refresh();

    expect($incentive->status)->toBe(IncentiveCalculationStatus::Approved)
        ->and($incentive->effectiveAmount())->toBe(1500.0)
        ->and($incentive->recovery_note)->toEndWith("left after 13 days, before completing 30 days ({$separation->reference}): 50% of the incentive is taken back.");

    attritionWebhook($world, 'employee.separation_date_changed', ['last_working_day' => '2027-01-05', 'previous_last_working_day' => '2026-12-14'], 'dlv_moved');
    $incentive->refresh();

    expect($separation->fresh()->days_served)->toBe(35)
        ->and($incentive->effectiveAmount())->toBe(3000.0)
        ->and($incentive->recovery_percent)->toBeNull()
        ->and($incentive->status)->toBe(IncentiveCalculationStatus::Approved);
});

test('a separation HumIQ turns down takes nothing back, and the incentive is approved as usual', function (): void {
    $world = HumiqWorld::build($this->tenant);
    HumiqWorld::fakeHumiq(HumiqWorld::accepted());
    attritionRule(3000, null, [['days' => 30, 'percent' => 50]]);
    $joining = attritionHumiqHire($world, '2026-12-01');
    $separation = attritionLeave($joining, HumiqWorld::recruiterOf($joining->candidateApplication), '2026-12-14');

    attritionWebhook($world, 'employee.separation_rejected', ['exit_number' => null, 'rms_reference' => $separation->reference, 'note' => 'The person is on leave, not gone.'], 'dlv_rejected');
    $incentive = app(IncentiveApprovalService::class)->approve(attritionIncentiveOf($joining));

    expect($separation->fresh()->status)->toBe(HireSeparationStatus::Rejected)
        ->and($incentive->status)->toBe(IncentiveCalculationStatus::Approved)
        ->and($incentive->adjustments()->count())->toBe(0);
});

test('a hire who leaves after the incentive was paid gives back the attrition share, and whoever pays is told what to recover', function (): void {
    $world = HumiqWorld::build($this->tenant);
    HumiqWorld::fakeHumiq(HumiqWorld::accepted());
    attritionRule(2000, null, [['days' => 60, 'percent' => 50]]);
    $joining = attritionHumiqHire($world, '2026-11-01');
    $approvals = app(IncentiveApprovalService::class);
    $incentive = $approvals->markPayable($approvals->approve(attritionIncentiveOf($joining)));
    $approvals->pay($incentive, 2000, Carbon::parse('2026-12-10'), 'UTR-0001');
    $payer = staffMember('chro');
    Mail::fake();

    attritionWebhook($world, 'employee.separation_started', ['rms_reference' => null, 'raised_by' => 'Neha (HR)', 'last_working_day' => '2026-12-12'], 'dlv_started');
    $incentive->refresh();

    expect($incentive->status)->toBe(IncentiveCalculationStatus::Paid)
        ->and($incentive->effectiveAmount())->toBe(1000.0)
        ->and($incentive->amountToRecover())->toBe(1000.0)
        ->and(bellOf($payer)['Paid incentive to recover'] ?? null)->toContain(ClientCurrency::format(1000.0).' is to be recovered.')->toContain('left after 41 days, before completing 60 days')
        ->and(Mail::queued(StaffNoticeMail::class, fn (StaffNoticeMail $mail): bool => $mail->hasTo($payer->email)))->toHaveCount(1);
});

test('a joining whose incentive was taken back in full no longer counts toward the recruiter\'s slab', function (): void {
    $rule = RecruitmentIncentiveRule::factory()->slabByCount()->create(['retention_days' => 90, 'effective_from' => '2026-10-01']);
    RecruitmentIncentiveSlab::factory()->create(['incentive_rule_id' => $rule->id, 'achievement_min' => 0, 'achievement_max' => 1, 'amount' => 1000]);
    RecruitmentIncentiveSlab::factory()->create(['incentive_rule_id' => $rule->id, 'achievement_min' => 2, 'achievement_max' => null, 'amount' => 3000]);
    $recruiter = Employee::factory()->create();
    $first = attritionRmsHire('2026-12-02', $recruiter);
    attritionLeave($first, HumiqWorld::recruiterOf($first->candidateApplication), '2026-12-05');

    $second = attritionRmsHire('2026-12-09', $recruiter);

    expect(attritionIncentiveOf($first)->isForfeited())->toBeTrue()
        ->and(attritionIncentiveOf($second))->occurrence_count->toBe(1)->amount->toBe('1000.00');
});
