<?php

use App\Enums\ApplicationStatus;
use App\Enums\CandidateStage;
use App\Enums\CommunicationChannel;
use App\Enums\OfferStatus;
use App\Enums\RequisitionStatus;
use App\Events\CommunicationFailed;
use App\Filament\Resources\CandidateApplications\CandidateApplicationResource;
use App\Filament\Resources\Candidates\Pages\ViewCandidate;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\CandidateCommunication;
use App\Models\Designation;
use App\Models\Offer;
use App\Models\RecruitmentRejectionReason;
use App\Models\RecruitmentRequisition;
use App\Services\ApplicationAssignmentService;
use App\Services\CandidateJoiningService;
use App\Services\StageTransitionService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    joiningStepsDone();
    $this->seed(RolePermissionSeeder::class);
    $this->stages = app(StageTransitionService::class);
    $this->manager = staffMember('manager');
    $this->recruiter = staffMember('recruiter', $this->manager);
    $this->requisition = RecruitmentRequisition::factory()->create([
        'code' => 'REQ-1',
        'designation_id' => Designation::factory()->create(['name' => 'Sales Executive'])->id,
        'openings' => 5,
        'status' => RequisitionStatus::Open,
        'manager_id' => $this->manager->employee_id,
    ]);
    $this->application = CandidateApplication::factory()->create([
        'candidate_id' => Candidate::factory()->create(['full_name' => 'Asha Verma'])->id,
        'requisition_id' => $this->requisition->id,
        'recruiter_id' => $this->recruiter->employee_id,
        'current_stage' => CandidateStage::Sourced,
    ]);
});

test('reassigning a candidate tells the new recruiter and the previous one, not the manager who did it', function (): void {
    $newRecruiter = staffMember('recruiter', $this->manager);

    app(ApplicationAssignmentService::class)->reassignRecruiter($this->application, $newRecruiter->employee, $this->manager);

    expect(bellOf($newRecruiter))->toBe(['Candidate given to you' => 'Asha Verma, for REQ-1 (Sales Executive), is now yours. Stage: Sourced.'])
        ->and(bellLinkOf($newRecruiter, 'Candidate given to you'))->toBe(CandidateApplicationResource::getUrl('view', ['record' => $this->application]))
        ->and(bellOf($this->recruiter))->toBe(['Candidate given to another recruiter' => "Asha Verma, for REQ-1 (Sales Executive), is now with {$newRecruiter->employee->fullName()}."])
        ->and(bellLinkOf($this->recruiter, 'Candidate given to another recruiter'))->toBeNull()
        ->and(bellOf($this->manager))->toBe([]);
});

test('an application started for a recruiter is announced to them unless they started it themselves', function (string $starter, array $titles): void {
    $candidate = Candidate::factory()->create();
    CandidateApplication::factory()->create(['candidate_id' => $candidate->id, 'recruiter_id' => $this->recruiter->employee_id]);
    $this->requisition->recruiters()->attach($this->recruiter->employee_id);
    actingAs($this->{$starter});

    Livewire::test(ViewCandidate::class, ['record' => $candidate->getRouteKey()])
        ->callAction('applyToPosition', ['requisition_id' => $this->requisition->id, 'recruiter_id' => $this->recruiter->employee_id, 'priority' => 'high'])
        ->assertHasNoActionErrors();

    expect(array_keys(bellOf($this->recruiter)))->toBe($titles);
})->with([
    'by their manager' => ['manager', ['New candidate for you']],
    'by the recruiter' => ['recruiter', []],
]);

test('a candidate moved to another requisition by somebody else is announced to their recruiter', function (): void {
    $destination = RecruitmentRequisition::factory()->create(['code' => 'REQ-2', 'designation_id' => $this->requisition->designation_id, 'status' => RequisitionStatus::Open, 'manager_id' => $this->manager->employee_id]);

    app(ApplicationAssignmentService::class)->moveToRequisition($this->application, $destination, $this->manager, 'Better fit');

    expect(bellOf($this->recruiter))->toBe(['Candidate moved to another requisition' => 'Asha Verma was moved from REQ-1 (Sales Executive) to REQ-2 (Sales Executive).']);
});

test('the recruiter hears what somebody else decided about their candidate', function (): void {
    $by = $this->manager->employee->fullName();

    $this->stages->hold($this->application, $this->manager->employee, 'Waiting for budget');
    $this->stages->reactivate($this->application, $this->manager->employee);
    $this->stages->reject($this->application, RecruitmentRejectionReason::factory()->create(['name' => 'Skill mismatch']), $this->manager->employee);

    expect(bellOf($this->recruiter))->toEqual([
        'Candidate put on hold' => "Asha Verma, for REQ-1 (Sales Executive), was put on hold by {$by}. Reason: Waiting for budget.",
        'Candidate is active again' => 'Asha Verma, for REQ-1 (Sales Executive), is active again. Stage: Sourced.',
        'Candidate rejected' => "Asha Verma, for REQ-1 (Sales Executive), was rejected by {$by}. Reason: Skill mismatch.",
    ])->and(bellOf($this->manager))->toBe([]);
});

test('the manager hears of a lost candidate only once that candidate was selected', function (CandidateStage $stage, array $titles): void {
    $this->application->forceFill(['current_stage' => $stage]);
    lifecycleFixture(fn () => $this->application->save());

    $this->stages->dropout($this->application, RecruitmentRejectionReason::factory()->create(), $this->recruiter->employee);

    expect(array_keys(bellOf($this->manager)))->toBe($titles)
        ->and(bellOf($this->recruiter))->toBe([]);
})->with([
    'before selection' => [CandidateStage::Shortlisted, []],
    'after selection' => [CandidateStage::Selected, ['Candidate dropped out']],
]);

test('an ordinary move tells nobody, and a selection made by somebody else tells the recruiter', function (): void {
    $this->stages->transitionTo($this->application, CandidateStage::Shortlisted, $this->manager->employee);

    expect(bellOf($this->recruiter))->toBe([]);

    $this->stages->transitionTo($this->application, CandidateStage::Selected, $this->manager->employee);

    expect(bellOf($this->recruiter))->toBe(['Candidate selected' => 'Asha Verma was selected for REQ-1 (Sales Executive). The next step is the offer.'])
        ->and(bellOf($this->manager))->toBe([]);
});

test('a joining is announced to everybody who waited for it, except the one who recorded it', function (): void {
    $hiringManager = staffMember('employee');
    $requester = staffMember('vp_hr');
    $this->requisition->update(['hiring_manager_id' => $hiringManager->employee_id, 'created_by' => $requester->employee_id]);
    $this->application->forceFill(['current_stage' => CandidateStage::OfferAccepted]);
    lifecycleFixture(fn () => $this->application->save());
    $joinings = app(CandidateJoiningService::class);
    $joining = $joinings->createForAcceptedOffer(Offer::factory()->create(['candidate_application_id' => $this->application->id, 'status' => OfferStatus::Accepted]));

    $joinings->markJoined($joining, Carbon::parse('2026-12-18'), $this->recruiter->employee);

    $notice = ['Candidate joined' => 'Asha Verma joined for REQ-1 (Sales Executive) on 18 Dec 2026.'];

    expect(bellOf($this->manager))->toBe($notice)
        ->and(bellOf($hiringManager))->toBe($notice)
        ->and(bellOf($requester))->toBe($notice)
        ->and(bellOf($this->recruiter))->toBe([]);
});

test('messages a candidate did not get are announced once a day for each way of reaching them', function (): void {
    $failed = fn (CommunicationChannel $channel): CandidateCommunication => CandidateCommunication::factory()->create([
        'candidate_id' => $this->application->candidate_id, 'candidate_application_id' => $this->application->id, 'channel' => $channel,
    ]);

    CommunicationFailed::dispatch($failed(CommunicationChannel::Email));
    CommunicationFailed::dispatch($failed(CommunicationChannel::Email));

    expect($this->recruiter->notifications()->count())->toBe(1)
        ->and(bellOf($this->recruiter))->toBe(['Message did not reach the candidate' => 'An email to Asha Verma was not delivered. Check their email address, or call them.']);

    CommunicationFailed::dispatch($failed(CommunicationChannel::Sms));

    expect($this->recruiter->notifications()->count())->toBe(2);
});

test('a message that failed for a closed application is nobody\'s work', function (): void {
    $this->application->forceFill(['status' => ApplicationStatus::Rejected]);
    lifecycleFixture(fn () => $this->application->save());

    CommunicationFailed::dispatch(CandidateCommunication::factory()->create(['candidate_id' => $this->application->candidate_id, 'candidate_application_id' => $this->application->id]));

    expect(bellOf($this->recruiter))->toBe([]);
});
