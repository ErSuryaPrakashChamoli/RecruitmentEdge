<?php

use App\Enums\CandidateStage;
use App\Enums\JoiningStatus;
use App\Enums\TargetMetric;
use App\Enums\TargetPeriodType;
use App\Events\CandidateJoined;
use App\Filament\Resources\CandidateJoinings\Pages\ListCandidateJoinings;
use App\Models\CandidateApplication;
use App\Models\CandidateJoining;
use App\Models\Employee;
use App\Models\RecruiterIncentiveCalculation;
use App\Models\RecruitmentDailyTarget;
use App\Models\RecruitmentIncentiveRule;
use App\Models\RecruitmentIncentiveSlab;
use App\Models\User;
use App\Services\CandidateJoiningService;
use App\Services\Lifecycle\LifecycleGuard;
use App\Services\RecruiterDailyMetricsService;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

/*
 * Mark Joined dates a join in the business calendar (metrics.business_timezone), never by the UTC
 * calendar date. actual_doj is a calendar date that the incentive month, the recruiter's targets and
 * every hire metric read as a business date, so in India a join marked between 00:00 and 05:30 IST
 * was dated the previous day: on the 1st of a month, in the previous month's incentive period and
 * target. The instants are fixed with travelTo(), so the result is the same at any time of day.
 */
beforeEach(function (): void {
    joiningStepsDone();
    config(['metrics.business_timezone' => 'Asia/Kolkata']);

    $this->recruiter = Employee::factory()->create();

    // Slab by achievement of the month's Joining target: under half pays 500, half or more 2,000.
    $rule = RecruitmentIncentiveRule::factory()->create(['effective_from' => '2026-01-01']);
    RecruitmentIncentiveSlab::factory()->create(['incentive_rule_id' => $rule->id, 'achievement_min' => 0, 'achievement_max' => 49, 'amount' => 500]);
    RecruitmentIncentiveSlab::factory()->create(['incentive_rule_id' => $rule->id, 'achievement_min' => 50, 'achievement_max' => null, 'amount' => 2000]);

    // October and November have different Joining targets, so the month a join lands in shows in its price.
    RecruitmentDailyTarget::factory()->create(['employee_id' => $this->recruiter->id, 'metric' => TargetMetric::Joining, 'period_type' => TargetPeriodType::Monthly, 'target_value' => 4, 'effective_from' => '2026-10-01', 'effective_to' => '2026-10-31']);
    RecruitmentDailyTarget::factory()->create(['employee_id' => $this->recruiter->id, 'metric' => TargetMetric::Joining, 'period_type' => TargetPeriodType::Monthly, 'target_value' => 1, 'effective_from' => '2026-11-01']);
});

function joiningBusinessDateConfirmed(Employee $recruiter): CandidateJoining
{
    $application = CandidateApplication::factory()->create(['recruiter_id' => $recruiter->id, 'current_stage' => CandidateStage::JoiningConfirmed]);

    return CandidateJoining::factory()->withAcceptedOffer()->create(['candidate_application_id' => $application->id, 'status' => JoiningStatus::Confirmed]);
}

function joiningBusinessDateStored(CandidateJoining $joining): string
{
    return substr((string) CandidateJoining::query()->whereKey($joining->id)->toBase()->value('actual_doj'), 0, 10);
}

function joiningBusinessDateJoins(Employee $recruiter, string $from, string $to): int
{
    return app(RecruiterDailyMetricsService::class)->actualFor($recruiter, TargetMetric::Joining, Carbon::parse($from), Carbon::parse($to));
}

test('Mark Joined dates the join on the business day it happens, and its incentive month and target follow that date', function (string $markedAtUtc, string $utcDate, string $joinedOn, string $periodStart, string $periodEnd, int $amount): void {
    $this->travelTo(CarbonImmutable::parse($markedAtUtc, 'UTC'));
    $joining = joiningBusinessDateConfirmed($this->recruiter);

    app(CandidateJoiningService::class)->markJoined($joining);

    $calculation = RecruiterIncentiveCalculation::query()->sole();

    expect(now()->toDateString())->toBe($utcDate)
        ->and(joiningBusinessDateStored($joining))->toBe($joinedOn)
        ->and($joining->fresh()->actual_doj->toDateString())->toBe($joinedOn)
        ->and($calculation->period_start->toDateString())->toBe($periodStart)
        ->and($calculation->period_end->toDateString())->toBe($periodEnd)
        ->and((float) $calculation->amount)->toBe((float) $amount);
})->with([
    '00:10 IST on 15 October (UTC is still the 14th)' => ['2026-10-14 18:40:00', '2026-10-14', '2026-10-15', '2026-10-01', '2026-10-31', 500],
    '23:45 IST on 31 October, just before the month ends' => ['2026-10-31 18:15:00', '2026-10-31', '2026-10-31', '2026-10-01', '2026-10-31', 500],
    '00:15 IST on 1 November, just after it begins (UTC is still 31 October)' => ['2026-10-31 18:45:00', '2026-10-31', '2026-11-01', '2026-11-01', '2026-11-30', 2000],
    'an ordinary daytime join, 11:30 IST (UTC and IST agree)' => ['2026-10-15 06:00:00', '2026-10-15', '2026-10-15', '2026-10-01', '2026-10-31', 500],
]);

test('a join on the 1st counts toward that day and month of the recruiter\'s targets, not the UTC day before', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-31 18:45:00', 'UTC'));

    app(CandidateJoiningService::class)->markJoined(joiningBusinessDateConfirmed($this->recruiter));

    expect(joiningBusinessDateJoins($this->recruiter, '2026-11-01', '2026-11-01'))->toBe(1)
        ->and(joiningBusinessDateJoins($this->recruiter, '2026-11-01', '2026-11-30'))->toBe(1)
        ->and(joiningBusinessDateJoins($this->recruiter, '2026-10-31', '2026-10-31'))->toBe(0)
        ->and(joiningBusinessDateJoins($this->recruiter, '2026-10-01', '2026-10-31'))->toBe(0);
});

test('the Mark Joined button stores the business date and announces that date to the Outcome Loop', function (): void {
    $this->seed(RolePermissionSeeder::class);
    Event::fake([CandidateJoined::class]);
    $recruiter = Employee::factory()->create(['reports_to_id' => Employee::factory()->create()->id]);
    $user = User::factory()->create(['employee_id' => $recruiter->id])->assignRole('recruiter');
    $joining = joiningBusinessDateConfirmed($recruiter);
    $this->travelTo(CarbonImmutable::parse('2026-10-31 18:45:00', 'UTC'));
    actingAs($user);

    Livewire::test(ListCandidateJoinings::class)
        ->callAction(TestAction::make('markJoined')->table($joining))
        ->assertNotified('Candidate marked as joined');

    expect(joiningBusinessDateStored($joining))->toBe('2026-11-01');
    Event::assertDispatched(CandidateJoined::class, fn (CandidateJoined $event): bool => $event->joiningId === $joining->id && $event->joinedAt === '2026-11-01');
});

test('the Mark Joined button takes the day the person really joined, which sets the incentive month', function (): void {
    $this->seed(RolePermissionSeeder::class);
    $this->travelTo(CarbonImmutable::parse('2026-11-02 06:00:00', 'UTC'));
    $recruiter = Employee::factory()->create(['reports_to_id' => Employee::factory()->create()->id]);
    $joining = joiningBusinessDateConfirmed($recruiter);
    LifecycleGuard::allow(fn () => $joining->offer->update(['offer_date' => '2026-10-20']));
    $joining->update(['expected_doj' => '2026-11-04']);
    actingAs(User::factory()->create(['employee_id' => $recruiter->id])->assignRole('recruiter'));

    Livewire::test(ListCandidateJoinings::class)
        ->callAction(TestAction::make('markJoined')->table($joining), data: ['joined_on' => '2026-10-31'])
        ->assertHasNoFormErrors()
        ->assertNotified('Candidate marked as joined');

    expect(joiningBusinessDateStored($joining))->toBe('2026-10-31')
        ->and(RecruiterIncentiveCalculation::query()->sole()->period_start->toDateString())->toBe('2026-10-01');
});

test('the Mark Joined button refuses a day still to come, one before the offer, and none', function (?string $joinedOn, string $rule): void {
    $this->seed(RolePermissionSeeder::class);
    $this->travelTo(CarbonImmutable::parse('2026-11-02 06:00:00', 'UTC'));
    $recruiter = Employee::factory()->create(['reports_to_id' => Employee::factory()->create()->id]);
    $joining = joiningBusinessDateConfirmed($recruiter);
    LifecycleGuard::allow(fn () => $joining->offer->update(['offer_date' => '2026-10-20']));
    actingAs(User::factory()->create(['employee_id' => $recruiter->id])->assignRole('recruiter'));

    Livewire::test(ListCandidateJoinings::class)
        ->callAction(TestAction::make('markJoined')->table($joining), data: ['joined_on' => $joinedOn])
        ->assertHasFormErrors(['joined_on' => $rule]);

    expect($joining->fresh()->status)->toBe(JoiningStatus::Confirmed);
})->with([
    'tomorrow' => ['2026-11-03', 'before_or_equal'],
    'the day before the offer' => ['2026-10-19', 'after_or_equal'],
    'no date' => [null, 'required'],
]);

test('a date given explicitly is stored as given, never shifted to another day', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-31 18:45:00', 'UTC'));
    $joining = joiningBusinessDateConfirmed($this->recruiter);

    app(CandidateJoiningService::class)->markJoined($joining, Carbon::parse('2026-10-20'));

    expect(joiningBusinessDateStored($joining))->toBe('2026-10-20')
        ->and(RecruiterIncentiveCalculation::query()->sole()->period_start->toDateString())->toBe('2026-10-01');
});

test('joins recorded earlier keep their stored date and still count in their own month', function (): void {
    $earlier = CandidateJoining::factory()->create([
        'candidate_application_id' => CandidateApplication::factory()->create(['recruiter_id' => $this->recruiter->id])->id,
        'status' => JoiningStatus::Joined,
        'actual_doj' => '2026-10-31',
    ]);
    $this->travelTo(CarbonImmutable::parse('2026-10-31 18:45:00', 'UTC'));

    app(CandidateJoiningService::class)->markJoined(joiningBusinessDateConfirmed($this->recruiter));

    expect(joiningBusinessDateStored($earlier))->toBe('2026-10-31')
        ->and(joiningBusinessDateJoins($this->recruiter, '2026-10-01', '2026-10-31'))->toBe(1)
        ->and(joiningBusinessDateJoins($this->recruiter, '2026-11-01', '2026-11-30'))->toBe(1);
});

test('the client\'s own timezone decides the day, across daylight-saving changes too', function (string $timezone, string $markedAtUtc, string $joinedOn): void {
    $this->tenant->update(['timezone' => $timezone]);
    $this->travelTo(CarbonImmutable::parse($markedAtUtc, 'UTC'));
    $joining = joiningBusinessDateConfirmed($this->recruiter);

    app(CandidateJoiningService::class)->markJoined($joining);

    expect(joiningBusinessDateStored($joining))->toBe($joinedOn);
})->with([
    'New York, 23:30 EDT on 31 October (UTC is already 1 November)' => ['America/New_York', '2026-11-01 03:30:00', '2026-10-31'],
    'New York, 23:30 EST on 1 November, after the clocks went back' => ['America/New_York', '2026-11-02 04:30:00', '2026-11-01'],
    'New York, 23:30 EDT on 8 March, the day the clocks went forward' => ['America/New_York', '2026-03-09 03:30:00', '2026-03-08'],
    'India keeps UTC+05:30 all year: 00:15 IST on 29 March' => ['Asia/Kolkata', '2026-03-28 18:45:00', '2026-03-29'],
]);
