<?php

use App\Enums\CandidateStage;
use App\Enums\FeedbackRecommendation;
use App\Enums\InterviewMode;
use App\Enums\InterviewResult;
use App\Enums\InterviewStatus;
use App\Enums\RequisitionStatus;
use App\Filament\Resources\Interviews\InterviewResource;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\CandidatePortalAccount;
use App\Models\Designation;
use App\Models\Interview;
use App\Models\Interviewer;
use App\Models\InterviewFeedback;
use App\Models\RecruitmentRejectionReason;
use App\Models\RecruitmentRequisition;
use App\Services\CandidatePortalService;
use App\Services\InterviewFeedbackService;
use App\Services\InterviewService;
use App\Services\StageTransitionService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Carbon;

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-12-14 09:00:00'));
    informationFormsReceived();
    $this->seed(RolePermissionSeeder::class);
    $this->interviews = app(InterviewService::class);
    $this->recruiter = staffMember('recruiter', staffMember('manager'));
    $this->interviewer = staffMember('employee');
    $this->application = CandidateApplication::factory()->create([
        'candidate_id' => Candidate::factory()->create(['full_name' => 'Asha Verma'])->id,
        'requisition_id' => RecruitmentRequisition::factory()->create(['code' => 'REQ-1', 'designation_id' => Designation::factory()->create(['name' => 'Sales Executive'])->id, 'openings' => 5, 'status' => RequisitionStatus::Open])->id,
        'recruiter_id' => $this->recruiter->employee_id,
        'current_stage' => CandidateStage::InterviewScheduled,
    ]);
});

/**
 * @param  array<string, mixed>  $attributes
 */
function noticeInterview(array $attributes = []): Interview
{
    return Interview::factory()->create([
        'candidate_application_id' => test()->application->id,
        'interviewer_id' => test()->interviewer->employee_id,
        'scheduled_at' => '2026-12-16 15:00:00',
        'mode' => InterviewMode::VideoCall,
        'meeting_link' => 'https://meet.example.test/asha',
        'status' => InterviewStatus::Scheduled,
        ...$attributes,
    ]);
}

test('the interviewer learns when and where they interview; the recruiter who scheduled it is not told', function (): void {
    Interviewer::factory()->create(['employee_id' => $this->interviewer->employee_id]);

    $this->interviews->schedule($this->application, [
        'round_number' => 1,
        'interviewer_id' => $this->interviewer->employee_id,
        'scheduled_at' => Carbon::parse('2026-12-16 15:00:00'),
        'mode' => InterviewMode::InPerson,
        'location' => 'Meeting room 2',
    ], $this->recruiter->employee);

    expect(bellOf($this->interviewer))->toBe(['Interview scheduled' => 'Interview round 1 with Asha Verma is scheduled for 16 Dec 2026, 03:00 PM. '.InterviewMode::InPerson->label().': Meeting room 2. When it is over, open it and add your feedback: only you can give it.'])
        ->and(bellLinkOf($this->interviewer, 'Interview scheduled'))->toBe(InterviewResource::getUrl('view', ['record' => $this->application->interviews()->sole()]))
        ->and(bellOf($this->recruiter))->toBe([]);
});

test('an interview moved to somebody else tells both interviewers', function (): void {
    $newInterviewer = staffMember('employee');
    Interviewer::factory()->create(['employee_id' => $newInterviewer->employee_id]);

    $this->interviews->reschedule(noticeInterview(), Carbon::parse('2026-12-17 11:00:00'), null, $this->recruiter->employee, ['interviewer_id' => $newInterviewer->employee_id]);

    expect(bellOf($newInterviewer))->toBe(['Interview rescheduled' => 'The interview for Asha Verma has been rescheduled to 17 Dec 2026, 11:00 AM. '.InterviewMode::VideoCall->label().': https://meet.example.test/asha. When it is over, open it and add your feedback: only you can give it.'])
        ->and(bellOf($this->interviewer))->toBe(['Interview given to someone else' => 'You no longer interview Asha Verma. The interview was moved and given to another interviewer.'])
        ->and(bellOf($this->recruiter))->toBe([]);
});

test('an interview given to somebody else after it was held asks them for the feedback', function (): void {
    $newInterviewer = staffMember('employee');
    Interviewer::factory()->create(['employee_id' => $newInterviewer->employee_id]);

    $this->interviews->changeInterviewer(noticeInterview(['scheduled_at' => '2026-12-11 15:00:00']), $newInterviewer->employee_id, null, staffMember('manager')->employee);

    $told = "{$newInterviewer->employee->fullName()} is now the interviewer of round 1 with Asha Verma, 11 Dec 2026, 03:00 PM.";

    expect(bellOf($newInterviewer))->toBe(['Interviewer changed' => $told.' Please open it and add your feedback: only you can give it.'])
        ->and(bellOf($this->interviewer))->toBe(['Interview given to someone else' => 'You no longer interview Asha Verma. The interview was given to another interviewer.'])
        ->and(bellOf($this->recruiter))->toBe(['Interviewer changed' => $told]);
});

test('an interview on hold frees the interviewer and tells them why', function (): void {
    $this->interviews->hold(noticeInterview(), 'Candidate is travelling', $this->recruiter->employee);

    expect(bellOf($this->interviewer))->toBe(['Interview put on hold' => 'The interview for Asha Verma on 16 Dec 2026, 03:00 PM is on hold and will not take place as planned. Reason: Candidate is travelling.'])
        ->and(bellOf($this->recruiter))->toBe([]);
});

test('a closed application frees the interviewer of what is ahead, and its recruiter hears of the closure only', function (): void {
    noticeInterview();

    app(StageTransitionService::class)->reject($this->application, RecruitmentRejectionReason::factory()->create(), staffMember('manager')->employee);

    expect(array_keys(bellOf($this->interviewer)))->toBe(['Interview cancelled'])
        ->and(array_keys(bellOf($this->recruiter)))->toBe(['Candidate rejected']);
});

test('an interview that is already past is cancelled without a word when its application closes', function (): void {
    noticeInterview(['scheduled_at' => '2026-12-11 15:00:00']);

    app(StageTransitionService::class)->reject($this->application, RecruitmentRejectionReason::factory()->create(), $this->recruiter->employee);

    expect(bellOf($this->interviewer))->toBe([]);
});

test('the recruiter is told that feedback is in, without what was written', function (): void {
    $interview = noticeInterview(['scheduled_at' => '2026-12-11 15:00:00']);

    app(InterviewFeedbackService::class)->submit($interview, [
        'recommendation' => FeedbackRecommendation::Recommend,
        'feedback' => 'Private remarks about the candidate',
        'ratings' => ['technical' => 4, 'communication' => 4, 'problem_solving' => 4, 'culture_fit' => 4],
    ], $this->interviewer);

    expect(bellOf($this->recruiter))->toBe(['Interview feedback received' => 'The feedback for round 1 with Asha Verma is in: '.FeedbackRecommendation::Recommend->label().". Record the interview's result to go on."])
        ->and(bellLinkOf($this->recruiter, 'Interview feedback received'))->toBe(InterviewResource::getUrl('view', ['record' => $interview]))
        ->and(bellOf($this->interviewer))->toBe([]);
});

test('the recruiter is told of a result somebody else recorded', function (): void {
    $interview = noticeInterview(['scheduled_at' => '2026-12-11 15:00:00']);
    InterviewFeedback::factory()->create(['interview_id' => $interview->id, 'interviewer_id' => $interview->interviewer_id]);

    $this->interviews->complete($interview, InterviewResult::OnHold, $this->interviewer->employee);

    expect(bellOf($this->recruiter))->toBe(['Interview result recorded' => 'The result of round 1 with Asha Verma is: '.InterviewResult::OnHold->label().'.']);
});

test('a candidate who confirms in the portal saves the recruiter a call', function (): void {
    $interview = noticeInterview();
    $account = CandidatePortalAccount::factory()->create(['candidate_id' => $this->application->candidate_id]);

    app(CandidatePortalService::class)->confirmInterview($account, $interview);

    expect(bellOf($this->recruiter))->toBe(['Candidate confirmed the interview' => 'Asha Verma confirmed the interview on 16 Dec 2026, 03:00 PM.'])
        ->and(bellOf($this->interviewer))->toBe([]);
});
