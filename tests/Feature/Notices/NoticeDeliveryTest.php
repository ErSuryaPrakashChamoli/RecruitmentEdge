<?php

use App\Enums\CandidateStage;
use App\Enums\InterviewStatus;
use App\Filament\Pages\Dashboard;
use App\Models\CandidateApplication;
use App\Models\DatabaseNotification;
use App\Models\Interview;
use App\Models\Interviewer;
use App\Services\InterviewService;
use App\Services\Notices\LateReminders;
use App\Services\Notices\StaffNotices;
use App\Services\NotificationDispatchService;
use App\Services\SchedulerHeartbeat;
use App\Services\StageTransitionService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;

use function Pest\Laravel\actingAs;

/**
 * A notice is in the bell at once, with or without a queue worker, and reminders go out without the scheduler too: before,
 * where neither was running, not one notice had ever arrived (owner, 2026-12-21).
 */
beforeEach(function (): void {
    informationFormsReceived();
    $this->seed(RolePermissionSeeder::class);
    $this->recruiter = staffMember('recruiter', staffMember('manager'));
    $this->interviewer = staffMember('employee');
    Interviewer::factory()->create(['employee_id' => $this->interviewer->employee_id]);
    $this->application = CandidateApplication::factory()->create(['recruiter_id' => $this->recruiter->employee_id, 'current_stage' => CandidateStage::Screened]);
});

function unansweredInterview(): Interview
{
    return Interview::factory()->create([
        'candidate_application_id' => test()->application->id,
        'interviewer_id' => test()->interviewer->employee_id,
        'status' => InterviewStatus::Confirmed,
        'scheduled_at' => now()->subHours(30),
    ]);
}

test('notices reach the bell although no queue worker is running', function (): void {
    config(['queue.default' => 'database']);

    app(InterviewService::class)->schedule($this->application, ['interviewer_id' => $this->interviewer->employee_id, 'scheduled_at' => now()->addDays(3), 'mode' => 'video_call'], $this->recruiter->employee);
    // Told by a listener, not by the service itself.
    app(StageTransitionService::class)->transitionTo(CandidateApplication::factory()->create(['recruiter_id' => $this->recruiter->employee_id, 'current_stage' => CandidateStage::FinalInterview]), CandidateStage::Selected, staffMember('chro')->employee);

    expect(bellOf($this->interviewer))->toHaveKey('Interview scheduled')
        ->and(bellOf($this->recruiter))->not->toBeEmpty()
        ->and(DB::table('jobs')->where('queue', 'notifications')->count())->toBe(0);
});

test('a notice that cannot be made is reported and does not stop the work it tells of', function (): void {
    Exceptions::fake();
    $this->mock(StaffNotices::class)->shouldReceive('tell')->andThrow(new RuntimeException('No notice today'));
    $application = CandidateApplication::factory()->create(['recruiter_id' => $this->recruiter->employee_id, 'current_stage' => CandidateStage::FinalInterview]);

    app(StageTransitionService::class)->transitionTo($application, CandidateStage::Selected, staffMember('chro')->employee);

    expect($application->fresh()->current_stage)->toBe(CandidateStage::Selected);
    Exceptions::assertReported(RuntimeException::class);
});

test('a notice that could not be written is not counted as sent, so the next run sends it', function (): void {
    Exceptions::fake();
    $send = fn () => app(NotificationDispatchService::class)->alert($this->recruiter, 'Offers', 'Offer accepted', 'The offer was accepted.', dedupeKey: 'offer-accepted-1');

    $isAway = true;
    DatabaseNotification::creating(function () use (&$isAway): void {
        throw_if($isAway, RuntimeException::class, 'The database is away');
    });
    $send();
    $isAway = false;

    expect(bellOf($this->recruiter))->toBe([]);
    Exceptions::assertReported(RuntimeException::class);

    $send();
    $send();

    expect($this->recruiter->notifications()->count())->toBe(1);
});

test('the next page anybody opens sends reminders the scheduler has not sent', function (): void {
    config(['queue.late_reminders' => true]);
    unansweredInterview();

    actingAs($this->recruiter)->get(Dashboard::getUrl())->assertOk();

    expect(bellOf($this->interviewer))->toHaveKey('Interview feedback pending');
});

test('a page sends no reminders while the scheduler does', function (): void {
    config(['queue.late_reminders' => true]);
    app(LateReminders::class)->recordRun();
    unansweredInterview();

    actingAs($this->recruiter)->get(Dashboard::getUrl())->assertOk();

    expect(bellOf($this->interviewer))->toBe([]);
});

test('whoever manages the settings is told once a day that the server stands still', function (): void {
    // Within one day of the client, whenever the test runs.
    $this->travelTo(now('Asia/Kolkata')->setTime(10, 0));
    $administrator = staffMember('chro');
    Cache::forever(SchedulerHeartbeat::LAST_TICK_KEY, now()->subHours(5)->toIso8601String());

    foreach (range(1, 3) as $hour) {
        app(LateReminders::class)->sendIfLate();
        $this->travel(2)->hours();
    }

    expect($administrator->notifications()->where('data->title', 'like', '%Background work is not running')->count())->toBe(1)
        ->and(bellOf($this->recruiter))->not->toHaveKey('Background work is not running');
});
