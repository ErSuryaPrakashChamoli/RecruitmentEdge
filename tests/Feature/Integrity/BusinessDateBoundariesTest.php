<?php

use App\Enums\JoiningStatus;
use App\Enums\OfferStatus;
use App\Enums\RequisitionStatus;
use App\Filament\Pages\OutcomeDashboard;
use App\Filament\Resources\CandidateJoinings\Pages\ListCandidateJoinings;
use App\Filament\Resources\Offers\Pages\CreateOffer;
use App\Filament\Resources\RecruitmentRequisitions\Pages\CreateRecruitmentRequisition;
use App\Models\CandidateJoining;
use App\Models\CandidateSource;
use App\Models\Employee;
use App\Models\Offer;
use App\Models\RecruitmentRequisition;
use App\Models\User;
use App\Services\OfferService;
use App\Services\RecruitmentActionCenterService;
use App\Services\ReferralService;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

/*
 * "Today" is the business date (metrics.business_timezone) wherever a calendar date is produced or
 * compared — never the UTC date. Every test runs at 20:00 UTC on 7 December, which is 01:30 IST on
 * 8 December: the UTC date is a day behind the business date, so code that uses the UTC date fails
 * here at any time of day the suite runs.
 */
beforeEach(function (): void {
    config(['metrics.business_timezone' => 'Asia/Kolkata']);
    $this->travelTo(CarbonImmutable::parse('2026-12-07 20:00:00', 'UTC'));
    $this->seed(RolePermissionSeeder::class);
});

function businessDateChro(): User
{
    $user = User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('chro');
    actingAs($user);

    return $user;
}

test('a joining expected yesterday in the business calendar is overdue, not approaching', function (): void {
    $joining = CandidateJoining::factory()->create(['status' => JoiningStatus::Expected, 'expected_doj' => '2026-12-07']);

    expect($joining->riskLevel())->toBe('red');
});

test('the joining list\'s "today" filter shows the business day\'s joinings', function (): void {
    businessDateChro();
    $today = CandidateJoining::factory()->create(['status' => JoiningStatus::Expected, 'expected_doj' => '2026-12-08']);
    $yesterday = CandidateJoining::factory()->create(['status' => JoiningStatus::Expected, 'expected_doj' => '2026-12-07']);

    Livewire::test(ListCandidateJoinings::class)
        ->filterTable('expected_doj', ['range' => 'today'])
        ->assertCanSeeTableRecords([$today])
        ->assertCanNotSeeTableRecords([$yesterday]);
});

test('the action centre counts a joining date that passed yesterday in the business calendar', function (): void {
    CandidateJoining::factory()->create(['status' => JoiningStatus::Expected, 'expected_doj' => '2026-12-07']);

    $item = app(RecruitmentActionCenterService::class)->pendingWork()->firstWhere('key', 'joining_date_passed');

    expect($item['count'] ?? 0)->toBe(1);
});

test('an offer valid until yesterday in the business calendar lapses now', function (): void {
    $lapsed = Offer::factory()->create(['status' => OfferStatus::Released, 'offer_expiry' => '2026-12-07']);
    $validToday = Offer::factory()->create(['status' => OfferStatus::Released, 'offer_expiry' => '2026-12-08']);

    app(OfferService::class)->expireLapsedOffers();

    expect($lapsed->fresh()->status)->toBe(OfferStatus::Expired)
        ->and($validToday->fresh()->status)->toBe(OfferStatus::Released);
});

test('the Outcome dashboard opens on the year ending today in the business calendar', function (): void {
    businessDateChro();

    Livewire::test(OutcomeDashboard::class)
        ->assertSet('data.to', '2026-12-08')
        ->assertSet('data.from', '2025-12-09');
});

test('a new offer is dated today in the business calendar', function (): void {
    businessDateChro();

    Livewire::test(CreateOffer::class)->assertSchemaStateSet(['offer_date' => '2026-12-08']);
});

test('a new requisition opens today in the business calendar', function (): void {
    businessDateChro();

    Livewire::test(CreateRecruitmentRequisition::class)->assertSchemaStateSet(['opening_date' => '2026-12-08']);
});

test('an accepted referral\'s application is dated today in the business calendar', function (): void {
    CandidateSource::factory()->create(['name' => 'Employee Referral', 'code' => CandidateSource::CODE_EMPLOYEE_REFERRAL]);
    $referrals = app(ReferralService::class);
    $requisition = RecruitmentRequisition::factory()->create(['status' => RequisitionStatus::Open]);
    $referral = $referrals->submit(Employee::factory()->create(), ['full_name' => 'Anita Rao', 'mobile' => '9811122233', 'email' => 'anita@example.com'], ['relationship' => 'friend'], $requisition);

    $referral = $referrals->accept($referral, Employee::factory()->create());

    expect($referral->candidateApplication->application_date->toDateString())->toBe('2026-12-08');
});
