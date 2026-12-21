<?php

use App\Enums\CandidateStage;
use App\Enums\FollowupStatus;
use App\Enums\InterviewStatus;
use App\Enums\JoiningStatus;
use App\Enums\OfferStatus;
use App\Enums\RequisitionStatus;
use App\Filament\Pages\Dashboard;
use App\Filament\Resources\Interviews\InterviewResource;
use App\Models\CandidateApplication;
use App\Models\CandidateJoining;
use App\Models\Interview;
use App\Models\Offer;
use App\Models\RecruitmentFollowup;
use App\Models\RecruitmentRequisition;
use App\Services\Notices\DailySummary;
use App\Services\OfferService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Carbon;

beforeEach(function (): void {
    // A Tuesday, in the client's time zone.
    $this->travelTo(Carbon::parse('2026-12-08 09:10:00', 'Asia/Kolkata'));
    $this->seed(RolePermissionSeeder::class);
    $this->summary = app(DailySummary::class);
    $this->chro = staffMember('chro');
    $this->manager = staffMember('manager', $this->chro);
    $this->recruiter = staffMember('recruiter', $this->manager);
    $this->application = CandidateApplication::factory()->create(['recruiter_id' => $this->recruiter->employee_id, 'current_stage' => CandidateStage::InterviewScheduled]);
});

function followUpToday(): RecruitmentFollowup
{
    return RecruitmentFollowup::factory()->create([
        'recruiter_id' => test()->recruiter->employee_id, 'candidate_application_id' => test()->application->id, 'status' => FollowupStatus::Pending, 'followup_date' => now()->addHours(3),
    ]);
}

test('each person reads in the morning of their own decisions, day and team', function (): void {
    followUpToday();
    $interviewer = staffMember('employee');
    Interview::factory()->create(['candidate_application_id' => $this->application->id, 'interviewer_id' => $interviewer->employee_id, 'status' => InterviewStatus::Confirmed, 'scheduled_at' => '2026-12-08 15:00:00']);
    Interview::factory()->create(['candidate_application_id' => CandidateApplication::factory()->create()->id, 'interviewer_id' => $interviewer->employee_id, 'status' => InterviewStatus::Confirmed, 'scheduled_at' => '2026-12-04 15:00:00']);
    RecruitmentRequisition::factory()->create(['status' => RequisitionStatus::PendingApproval]);
    $offer = Offer::factory()->create([
        'candidate_application_id' => CandidateApplication::factory()->create(['recruiter_id' => $this->recruiter->employee_id, 'current_stage' => CandidateStage::OfferInitiated])->id,
        'status' => OfferStatus::Initiated,
    ]);

    $sent = $this->summary->send();

    expect($sent)->toBe(4)
        ->and(bellOf($this->chro)['Your summary for Tuesday, 08 Dec'])->toStartWith('Waiting for you: requisitions to approve (1), offers to release (1). Today: 1 interview, 1 follow-up.')
        ->and(bellOf($this->manager)['Your summary for Tuesday, 08 Dec'])->toStartWith('Waiting for you: offers to release (1). Today: 1 interview, 1 follow-up.')
        ->and(bellOf($this->recruiter)['Your summary for Tuesday, 08 Dec'])->toStartWith('Today: 1 interview, 1 follow-up.')
        ->and(bellOf($interviewer))->toBe(['Your summary for Tuesday, 08 Dec' => 'Waiting for you: interviews waiting for your feedback (1). Today: 1 interview.'])
        ->and(bellLinkOf($this->recruiter, 'Your summary for Tuesday, 08 Dec'))->toBe(Dashboard::getUrl())
        ->and(bellLinkOf($interviewer, 'Your summary for Tuesday, 08 Dec'))->toBe(InterviewResource::getUrl())
        ->and(json_encode(bellOf($this->chro)))->not->toContain($offer->candidateApplication->candidate->full_name);
});

test('it is sent once a day, however often the reminders run', function (): void {
    followUpToday();

    $this->summary->send();
    $this->travel(1)->hours();
    $second = $this->summary->send();

    expect($second)->toBe(0)
        ->and($this->recruiter->notifications()->count())->toBe(1);
});

test('it is sent on working mornings only', function (string $moment, int $sent): void {
    followUpToday();
    $this->travelTo(Carbon::parse($moment, 'Asia/Kolkata'));

    expect($this->summary->send() > 0)->toBe($sent > 0);
})->with([
    'before nine' => ['2026-12-08 08:59:00', 0],
    'at nine' => ['2026-12-08 09:00:00', 1],
    'a late run in the morning' => ['2026-12-08 11:59:00', 1],
    'at noon' => ['2026-12-08 12:00:00', 0],
    'on Saturday' => ['2026-12-12 09:30:00', 0],
]);

test('somebody with nothing to do, or who left, gets no summary', function (): void {
    $colleague = staffMember('employee');
    followUpToday();
    $this->recruiter->memberships()->update(['status' => 'suspended']);

    $this->summary->send();

    expect(bellOf($colleague))->toBe([])
        ->and(bellOf($this->recruiter))->toBe([]);
});

test('somebody who leads a team reads what happened since the last working day', function (): void {
    $this->travelTo(Carbon::parse('2026-12-11 14:00:00', 'Asia/Kolkata'));
    $offer = Offer::factory()->create([
        'candidate_application_id' => CandidateApplication::factory()->create(['recruiter_id' => $this->recruiter->employee_id, 'current_stage' => CandidateStage::OfferReleased])->id,
        'status' => OfferStatus::Released,
        'offer_expiry' => '2026-12-31',
        'expected_joining_date' => '2027-01-15',
    ]);
    app(OfferService::class)->moveTo($offer, OfferStatus::Accepted);
    CandidateJoining::factory()->create([
        'candidate_application_id' => CandidateApplication::factory()->create(['recruiter_id' => $this->recruiter->employee_id])->id, 'status' => JoiningStatus::Joined, 'actual_doj' => '2026-12-11',
    ]);
    $this->travelTo(Carbon::parse('2026-12-14 09:30:00', 'Asia/Kolkata'));

    $this->summary->send();

    expect(bellOf($this->manager)['Your summary for Monday, 14 Dec'])->toContain('Since Friday: 1 offer accepted, 1 candidate joined.')
        ->and(bellOf($this->recruiter)['Your summary for Monday, 14 Dec'] ?? '')->not->toContain('Since Friday');
});
