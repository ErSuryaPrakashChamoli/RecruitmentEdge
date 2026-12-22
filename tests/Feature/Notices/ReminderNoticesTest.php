<?php

use App\Enums\CandidateStage;
use App\Enums\InterviewStatus;
use App\Enums\JoiningStatus;
use App\Enums\RequisitionStatus;
use App\Filament\Resources\Interviews\InterviewResource;
use App\Models\CandidateApplication;
use App\Models\CandidateInformationSheet;
use App\Models\CandidateJoining;
use App\Models\Employee;
use App\Models\Interview;
use App\Models\InterviewFeedback;
use App\Models\RecruitmentRequisition;
use App\Models\User;
use App\Services\PerformanceEngine;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Carbon;
use Mockery\MockInterface;

/*
 * notifications:dispatch-alerts tells a lasting situation once; only what runs out within days comes back.
 */
beforeEach(function (): void {
    // Monday afternoon, after the hours of the daily summary.
    $this->travelTo(Carbon::parse('2026-12-07 15:00:00', 'Asia/Kolkata'));
    $this->seed(RolePermissionSeeder::class);
    $this->manager = staffMember('manager');
    $this->recruiter = staffMember('recruiter', $this->manager);
    $this->interviewer = staffMember('employee');
});

/**
 * Runs the reminders at this hour on each of the next days, today included.
 */
function remindFor(int $days): void
{
    foreach (range(1, $days) as $day) {
        test()->artisan('notifications:dispatch-alerts')->assertSuccessful();
        test()->travel(1)->days();
    }
}

function timesTold(User $user, string $title): int
{
    return $user->fresh()->notifications()->where('data->title', 'like', "%] {$title}")->count();
}

test('a vacancy that stays open too long is told once, not every day', function (): void {
    RecruitmentRequisition::factory()->create(['status' => RequisitionStatus::Open, 'manager_id' => $this->manager->employee_id, 'opening_date' => now()->subDays(60)]);

    remindFor(days: 4);

    expect(timesTold($this->manager, 'Vacancy ageing exceeded'))->toBe(1);
});

test('a late joining is told once, and again when a new date passes too', function (): void {
    $joining = CandidateJoining::factory()->create([
        'candidate_application_id' => CandidateApplication::factory()->create(['recruiter_id' => $this->recruiter->employee_id, 'current_stage' => CandidateStage::OfferAccepted])->id,
        'status' => JoiningStatus::Expected,
        'expected_doj' => '2026-12-06',
    ]);

    remindFor(days: 3);

    expect(timesTold($this->recruiter, 'Expected joiner did not join'))->toBe(1);

    $joining->update(['expected_doj' => '2026-12-09']);
    remindFor(days: 2);

    expect(timesTold($this->recruiter, 'Expected joiner did not join'))->toBe(2);
});

test('missing feedback reminds the interviewer for three days and then asks the recruiter once', function (): void {
    $interview = Interview::factory()->create([
        'candidate_application_id' => CandidateApplication::factory()->create(['recruiter_id' => $this->recruiter->employee_id])->id,
        'interviewer_id' => $this->interviewer->employee_id,
        'status' => InterviewStatus::Confirmed,
        'scheduled_at' => now()->subHours(30),
    ]);

    remindFor(days: 3);

    expect(timesTold($this->interviewer, 'Interview feedback pending'))->toBe(3)
        ->and(bellLinkOf($this->interviewer, 'Interview feedback pending'))->toBe(InterviewResource::getUrl('view', ['record' => $interview, 'action' => 'addFeedback']))
        ->and(timesTold($this->recruiter, 'Interview feedback pending'))->toBe(0);

    remindFor(days: 10);

    expect(timesTold($this->interviewer, 'Interview feedback pending'))->toBe(3)
        ->and(timesTold($this->recruiter, 'Interview feedback pending'))->toBe(1)
        ->and(bellOf($this->recruiter)['Interview feedback pending'])->toContain("{$this->interviewer->employee->fullName()} has not given feedback for {$interview->candidateApplication->candidate->full_name}");
});

test('the recruiter is asked at once to give the interview to somebody else when its interviewer cannot sign in', function (): void {
    $withoutLogin = Employee::factory()->create();
    Interview::factory()->create([
        'candidate_application_id' => CandidateApplication::factory()->create(['recruiter_id' => $this->recruiter->employee_id])->id,
        'interviewer_id' => $withoutLogin->id,
        'status' => InterviewStatus::Confirmed,
        'scheduled_at' => now()->subHours(30),
    ]);

    remindFor(days: 1);

    expect(bellOf($this->recruiter)['Interview feedback pending'])->toStartWith("{$withoutLogin->fullName()} cannot sign in, so nobody can give the feedback");
});

test('nobody is reminded of feedback that is in, or of an interview that did not take place', function (InterviewStatus $status, bool $hasFeedback): void {
    $interview = Interview::factory()->create([
        'candidate_application_id' => CandidateApplication::factory()->create(['recruiter_id' => $this->recruiter->employee_id])->id,
        'interviewer_id' => $this->interviewer->employee_id,
        'status' => $status,
        'scheduled_at' => now()->subHours(30),
    ]);

    if ($hasFeedback) {
        InterviewFeedback::factory()->create(['interview_id' => $interview->id, 'interviewer_id' => $interview->interviewer_id]);
    }

    remindFor(days: 1);

    expect(timesTold($this->interviewer, 'Interview feedback pending'))->toBe(0);
})->with([
    'feedback recorded' => [InterviewStatus::Confirmed, true],
    'cancelled' => [InterviewStatus::Cancelled, false],
    'no-show' => [InterviewStatus::NoShow, false],
    'on hold' => [InterviewStatus::Hold, false],
]);

test('the recruiter is told once that a candidate let the form link run out, unless a newer link was sent', function (): void {
    CandidateInformationSheet::factory()->expired()->create(['recruiter_id' => $this->recruiter->employee_id, 'full_name' => 'Asha Verma', 'mobile' => '9811122233']);
    CandidateInformationSheet::factory()->expired()->create(['recruiter_id' => $this->recruiter->employee_id, 'full_name' => 'Kabir Shah', 'mobile' => '9811122244']);
    CandidateInformationSheet::factory()->create(['recruiter_id' => $this->recruiter->employee_id, 'full_name' => 'Kabir Shah', 'mobile' => '9811122244']);

    remindFor(days: 1);
    $this->travel(-20)->hours();
    remindFor(days: 1);

    expect(timesTold($this->recruiter, 'Information form not filled in'))->toBe(1)
        ->and(bellOf($this->recruiter)['Information form not filled in'])->toBe('Asha Verma did not fill in the information form before its link ran out. Send the link again, or call them.');
});

test('a recruiter below target is told once a week', function (): void {
    CandidateApplication::factory()->create(['recruiter_id' => $this->recruiter->employee_id]);
    $this->partialMock(PerformanceEngine::class, fn (MockInterface $engine) => $engine->shouldReceive('compositeScoreFor')->andReturn(60.0));

    remindFor(days: 5);

    expect($this->recruiter->notifications()->where('data->title', 'like', '[Performance]%')->count())->toBe(1);

    $this->travelTo(Carbon::parse('2026-12-14 15:00:00', 'Asia/Kolkata'));
    remindFor(days: 1);

    expect($this->recruiter->notifications()->where('data->title', 'like', '[Performance]%')->count())->toBe(2);
});
