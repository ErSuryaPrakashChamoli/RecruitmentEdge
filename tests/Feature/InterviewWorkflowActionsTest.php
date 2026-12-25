<?php

use App\Enums\ApplicationStatus;
use App\Enums\CandidateStage;
use App\Enums\InterviewResult;
use App\Enums\InterviewRoundNumber;
use App\Enums\InterviewStatus;
use App\Filament\Resources\CandidateApplications\Pages\ViewCandidateApplication;
use App\Filament\Resources\CandidateApplications\RelationManagers\InterviewsRelationManager;
use App\Filament\Resources\Interviews\Pages\CreateInterview;
use App\Filament\Resources\Interviews\Pages\EditInterview;
use App\Filament\Resources\Interviews\Pages\ListInterviews;
use App\Filament\Resources\Interviews\RelationManagers\FeedbackRelationManager;
use App\Filament\Resources\Interviews\Tables\InterviewsTable;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\Interview;
use App\Models\Interviewer;
use App\Models\InterviewFeedback;
use App\Models\InterviewScorecard;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Select;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    informationFormsReceived();
    $this->seed(RolePermissionSeeder::class);

    $this->actor = User::factory()->create();
    $this->actor->assignRole('chro');
    actingAs($this->actor);
});

test('the create interview page schedules through the service and advances the stage', function (): void {
    $application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::Screened]);

    Livewire::test(CreateInterview::class)
        ->fillForm([
            'candidate_application_id' => $application->id,
            'interviewer_id' => Interviewer::factory()->create()->employee_id,
            'scheduled_at' => now()->addDay(),
            'mode' => 'in_person',
            'location' => 'Office',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect($application->interviews()->sole()->round_number)->toBe(1)
        ->and($application->refresh()->current_stage)->toBe(CandidateStage::InterviewScheduled);
});

test('the create interview page offers fixed round numbers and the active round types', function (): void {
    $hrRound = InterviewScorecard::factory()->create(['name' => 'HR Round']);
    InterviewScorecard::factory()->create(['name' => 'Old Round', 'is_active' => false]);

    Livewire::test(CreateInterview::class)
        ->assertFormFieldExists('round_number', fn (Select $field): bool => $field->getOptions() === [1 => 'First', 2 => 'Second', 3 => 'Third', 4 => 'Fourth', 5 => 'Final'])
        ->assertFormFieldExists('scorecard_id', fn (Select $field): bool => $field->getOptions() === [$hrRound->id => 'HR Round']);
});

test('the create interview page saves the selected round number and round type', function (): void {
    $application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::Screened]);
    // The rounds go in turn (owner, 2026-12-22): the Final may follow a first round.
    Interview::factory()->for($application)->create(['round_number' => 1, 'status' => InterviewStatus::Completed]);

    Livewire::test(CreateInterview::class)
        ->fillForm([
            'candidate_application_id' => $application->id,
            'round_number' => InterviewRoundNumber::Final->value,
            'scorecard_id' => InterviewScorecard::factory()->create(['name' => 'HR Round'])->id,
            'interviewer_id' => Interviewer::factory()->create()->employee_id,
            'scheduled_at' => now()->addDay(),
            'mode' => 'in_person',
            'location' => 'Head office, 4th floor',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect($application->interviews()->where('round_number', '!=', 1)->sole())
        ->round_number->toBe(5)
        ->round_name->toBe('HR Round');
});

test('the interviews table shows the round number label', function (): void {
    $interview = Interview::factory()->create(['round_number' => 2]);

    Livewire::test(ListInterviews::class)
        ->assertTableColumnFormattedStateSet('round_number', 'Second', $interview);
});

test('the interviews list shows one row per candidate, for the earliest round still open', function (): void {
    $application = CandidateApplication::factory()->create();
    $first = Interview::factory()->for($application)->create(['round_number' => 1, 'status' => InterviewStatus::Confirmed]);
    $second = Interview::factory()->for($application)->create(['round_number' => 2, 'status' => InterviewStatus::Rescheduled, 'scheduled_at' => '2026-12-21 15:30:00']);
    $otherCandidate = Interview::factory()->create();

    Livewire::test(ListInterviews::class)
        ->assertCanSeeTableRecords([$first, $otherCandidate])
        ->assertCanNotSeeTableRecords([$second])
        ->assertCountTableRecords(2)
        ->assertSee('Next: Second, 21 Dec 2026, 03:30 PM');
});

test('finishing a round replaces it in the list with the next open round', function (): void {
    $application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::InterviewScheduled]);
    $first = Interview::factory()->for($application)->create(['round_number' => 1, 'status' => InterviewStatus::Confirmed]);
    $second = Interview::factory()->for($application)->create(['round_number' => 2]);
    InterviewFeedback::factory()->create(['interview_id' => $first->id]);

    Livewire::test(ListInterviews::class)
        ->callAction(TestAction::make('complete')->table($first), data: ['result' => InterviewResult::Selected->value])
        ->assertNotified('Interview completed')
        ->assertCanSeeTableRecords([$second])
        ->assertCanNotSeeTableRecords([$first]);
});

test('a candidate whose rounds are all finished keeps one row, for the latest round', function (): void {
    $application = CandidateApplication::factory()->create();
    $first = Interview::factory()->for($application)->create(['round_number' => 1, 'status' => InterviewStatus::Completed]);
    $noShow = Interview::factory()->for($application)->create(['round_number' => 2, 'status' => InterviewStatus::NoShow]);
    $second = Interview::factory()->for($application)->create(['round_number' => 2, 'status' => InterviewStatus::Completed]);

    Livewire::test(ListInterviews::class)
        ->assertCanSeeTableRecords([$second])
        ->assertCanNotSeeTableRecords([$first, $noShow]);
});

test('the rounds filter brings finished rounds back', function (): void {
    $application = CandidateApplication::factory()->create();
    $rounds = collect([
        Interview::factory()->for($application)->create(['round_number' => 1, 'status' => InterviewStatus::Completed]),
        Interview::factory()->for($application)->create(['round_number' => 2]),
    ]);

    Livewire::test(ListInterviews::class)
        ->filterTable('rounds', InterviewsTable::ALL_ROUNDS)
        ->assertCanSeeTableRecords($rounds);
});

test('an interviewer keeps their own round in the list while an earlier round of someone else is open', function (): void {
    $interviewer = Employee::factory()->create();
    $user = User::factory()->create(['employee_id' => $interviewer->id]);
    $user->assignRole('recruiter');
    $application = CandidateApplication::factory()->create(['recruiter_id' => Employee::factory()->create()->id]);
    $first = Interview::factory()->for($application)->create(['round_number' => 1]);
    $own = Interview::factory()->for($application)->create(['round_number' => 2, 'interviewer_id' => $interviewer->id]);
    Interview::factory()->for($application)->create(['round_number' => 3]);

    actingAs($user);

    Livewire::test(ListInterviews::class)
        ->assertCanSeeTableRecords([$own])
        ->assertCanNotSeeTableRecords([$first])
        ->assertDontSee('Next: Third');
});

test('the next round is scheduled from the list, with the round already chosen', function (): void {
    $application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::Interview1]);
    $first = Interview::factory()->for($application)->create(['round_number' => 1, 'status' => InterviewStatus::Completed, 'result' => InterviewResult::Selected]);
    $interviewer = Interviewer::factory()->create();

    Livewire::test(ListInterviews::class)
        ->assertActionHasLabel(TestAction::make('scheduleNextRound')->table($first), 'Schedule Next Round')
        ->mountAction(TestAction::make('scheduleNextRound')->table($first))
        ->assertSchemaStateSet(['round_number' => 2])
        ->fillForm(['interviewer_id' => $interviewer->employee_id, 'scheduled_at' => now()->addDay(), 'mode' => 'phone'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('Interview scheduled')
        ->assertCanNotSeeTableRecords([$first]);

    $second = $application->interviews()->where('round_number', 2)->sole();

    expect($second)
        ->status->toBe(InterviewStatus::Scheduled)
        ->interviewer_id->toBe($interviewer->employee_id)
        ->and($application->refresh()->current_stage)->toBe(CandidateStage::Interview1);
});

test('an interviewer removed from the interviewer list is not offered for the next round', function (): void {
    $removed = Interviewer::factory()->inactive()->create();
    $available = Interviewer::factory()->create();
    $interview = Interview::factory()->create(['interviewer_id' => $removed->employee_id, 'status' => InterviewStatus::Completed]);

    Livewire::test(ListInterviews::class)
        ->mountAction(TestAction::make('scheduleNextRound')->table($interview))
        ->assertFormFieldExists('interviewer_id', fn (Select $select): bool => array_keys($select->getOptions()) === [$available->employee_id]);
});

test('a round that did not take place is offered again as the same round', function (InterviewStatus $status): void {
    $application = CandidateApplication::factory()->create();
    Interview::factory()->for($application)->create(['round_number' => 1, 'status' => InterviewStatus::Completed]);
    $second = Interview::factory()->for($application)->create(['round_number' => 2, 'status' => $status]);

    Livewire::test(ListInterviews::class)
        ->assertActionHasLabel(TestAction::make('scheduleNextRound')->table($second), 'Schedule Again')
        ->mountAction(TestAction::make('scheduleNextRound')->table($second))
        ->assertSchemaStateSet(['round_number' => 2]);
})->with(['cancelled' => InterviewStatus::Cancelled, 'no-show' => InterviewStatus::NoShow]);

test('the next round is not offered once interviewing is over', function (array $application, int $round): void {
    $interview = Interview::factory()
        ->for(CandidateApplication::factory()->create($application))
        ->create(['round_number' => $round, 'status' => InterviewStatus::Completed]);

    Livewire::test(ListInterviews::class)
        ->assertActionHidden(TestAction::make('scheduleNextRound')->table($interview));
})->with([
    'application rejected' => [['status' => ApplicationStatus::Rejected], 1],
    'candidate already selected' => [['current_stage' => CandidateStage::Selected], 1],
    'final round held' => [[], 5],
]);

test('the next round is not offered when a later round is already booked', function (): void {
    $application = CandidateApplication::factory()->create();
    $first = Interview::factory()->for($application)->create(['round_number' => 1]);
    Interview::factory()->for($application)->create(['round_number' => 2]);

    Livewire::test(ListInterviews::class)
        ->assertActionHidden(TestAction::make('scheduleNextRound')->table($first));
});

test('an interviewer from outside the recruiting team cannot schedule the next round', function (): void {
    $interviewer = Employee::factory()->create();
    $user = User::factory()->create(['employee_id' => $interviewer->id]);
    $user->assignRole('recruiter');
    $interview = Interview::factory()
        ->for(CandidateApplication::factory()->create(['recruiter_id' => Employee::factory()->create()->id]))
        ->create(['interviewer_id' => $interviewer->id, 'status' => InterviewStatus::Completed]);

    actingAs($user);

    Livewire::test(ListInterviews::class)
        ->assertCanSeeTableRecords([$interview])
        ->assertActionHidden(TestAction::make('scheduleNextRound')->table($interview));
});

test('the create interview page shows a notification for an inactive application', function (): void {
    $application = CandidateApplication::factory()->create(['status' => ApplicationStatus::Dropout]);

    Livewire::test(CreateInterview::class)
        ->fillForm([
            'candidate_application_id' => $application->id,
            'interviewer_id' => Interviewer::factory()->create()->employee_id,
            'scheduled_at' => now()->addDay(),
            'mode' => 'phone',
        ])
        ->call('create')
        ->assertNotified('Interview could not be scheduled');

    expect(Interview::query()->count())->toBe(0);
});

test('the edit interview page and its feedback ratings render', function (): void {
    $interview = Interview::factory()->create();
    InterviewFeedback::factory()->create(['interview_id' => $interview->id, 'ratings' => ['technical' => 5]]);

    $this->get("/admin/acme/interviews/{$interview->id}/edit")
        ->assertSuccessful()
        ->assertSee('Meeting Link');

    Livewire::test(FeedbackRelationManager::class, [
        'ownerRecord' => $interview,
        'pageClass' => EditInterview::class,
    ])->assertSee('Technical 5/5');
});

test('rescheduling from the table uses the Rescheduled status', function (): void {
    $interview = Interview::factory()->create(['status' => InterviewStatus::Scheduled]);

    Livewire::test(ListInterviews::class)
        ->callAction(TestAction::make('reschedule')->table($interview), data: ['scheduled_at' => now()->addDays(2), 'remarks' => 'Clash']);

    expect($interview->fresh()->status)->toBe(InterviewStatus::Rescheduled);
});

test('a rescheduled interview can be confirmed from the table', function (): void {
    $interview = Interview::factory()->create(['status' => InterviewStatus::Rescheduled]);

    Livewire::test(ListInterviews::class)
        ->assertActionVisible(TestAction::make('confirm')->table($interview))
        ->callAction(TestAction::make('confirm')->table($interview));

    expect($interview->fresh()->status)->toBe(InterviewStatus::Confirmed);
});

test('holding an interview from the table requires remarks', function (): void {
    $interview = Interview::factory()->create(['status' => InterviewStatus::Scheduled]);

    Livewire::test(ListInterviews::class)
        ->callAction(TestAction::make('hold')->table($interview), data: ['remarks' => ''])
        ->assertHasFormErrors(['remarks' => 'required']);

    Livewire::test(ListInterviews::class)
        ->callAction(TestAction::make('hold')->table($interview), data: ['remarks' => 'Panel unavailable']);

    expect($interview->fresh()->status)->toBe(InterviewStatus::Hold);
});

test('feedback criteria ratings are captured from the table and default the overall score', function (): void {
    $interview = Interview::factory()->create(['status' => InterviewStatus::Scheduled]);
    actingAs(User::factory()->create(['employee_id' => $interview->interviewer_id])->assignRole('recruiter'));

    Livewire::test(ListInterviews::class)
        ->callAction(TestAction::make('addFeedback')->table($interview), data: [
            'ratings' => ['technical' => '4', 'communication' => '4', 'problem_solving' => '2', 'culture_fit' => '2'],
            'recommendation' => 'neutral',
            'feedback' => 'Mixed.',
        ]);

    $feedback = InterviewFeedback::query()->where('interview_id', $interview->id)->sole();

    expect($feedback->ratings)->toBeJsonEquivalent(['technical' => 4, 'communication' => 4, 'problem_solving' => 2, 'culture_fit' => 2])
        ->and($feedback->score)->toBe('6.0');
});

test('each feedback rating says in words what the number means', function (string $criterion): void {
    $interview = Interview::factory()->create(['status' => InterviewStatus::Scheduled]);
    actingAs(User::factory()->create(['employee_id' => $interview->interviewer_id])->assignRole('recruiter'));

    Livewire::test(ListInterviews::class)
        ->mountAction(TestAction::make('addFeedback')->table($interview))
        ->assertFormFieldExists("ratings.{$criterion}", fn (Select $select): bool => $select->getOptions() === [
            1 => '1 – Poor',
            2 => '2 – Below Average',
            3 => '3 – Average',
            4 => '4 – Good',
            5 => '5 – Excellent',
        ]);
})->with(['technical', 'communication', 'problem_solving', 'culture_fit']);

test('select candidate is offered only for a completed, non-rejected interview and moves the application to Selected', function (): void {
    $application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::Interview2]);
    $completed = Interview::factory()->create([
        'candidate_application_id' => $application->id,
        'status' => InterviewStatus::Completed,
        'result' => InterviewResult::Selected,
    ]);
    $rejected = Interview::factory()->create(['status' => InterviewStatus::Completed, 'result' => InterviewResult::Rejected]);
    $pending = Interview::factory()->create(['status' => InterviewStatus::Scheduled]);

    Livewire::test(ListInterviews::class)
        ->assertActionHidden(TestAction::make('selectCandidate')->table($rejected))
        ->assertActionHidden(TestAction::make('selectCandidate')->table($pending))
        ->callAction(TestAction::make('selectCandidate')->table($completed));

    expect($application->refresh()->current_stage)->toBe(CandidateStage::Selected);
});

test('select candidate is hidden without the pipeline.transition permission', function (): void {
    $interview = Interview::factory()->create(['status' => InterviewStatus::Completed, 'result' => InterviewResult::Selected]);

    $this->actor->roles->each(fn ($role) => $role->revokePermissionTo('pipeline.transition'));
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    Livewire::test(ListInterviews::class)
        ->assertActionHidden(TestAction::make('selectCandidate')->table($interview));
});

test('the schedule pop-up fills in the Office as the venue of an in-person interview', function (): void {
    $application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::Screened]);

    Livewire::test(ViewCandidateApplication::class, ['record' => $application->getRouteKey()])
        ->mountAction('scheduleInterview')
        ->fillForm([
            'interviewer_id' => Interviewer::factory()->create()->employee_id,
            'scheduled_at' => now()->addDay(),
            'mode' => 'in_person',
        ])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect($application->interviews()->sole()->location)->toBe('Office');
});

test('the candidate 360 schedule action captures round, location and meeting link and advances the stage', function (): void {
    $application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::Sourced]);
    // The rounds go in turn (owner, 2026-12-22): the second follows a first round.
    Interview::factory()->for($application)->create(['round_number' => 1, 'status' => InterviewStatus::Completed]);

    Livewire::test(ViewCandidateApplication::class, ['record' => $application->getRouteKey()])
        ->callAction(TestAction::make('scheduleInterview'), data: [
            'round_number' => 2,
            'interviewer_id' => Interviewer::factory()->create()->employee_id,
            'scheduled_at' => now()->addDay(),
            'mode' => 'video_call',
            'location' => 'Remote',
            'meeting_link' => 'https://meet.example.com/xyz',
        ])
        ->assertHasNoFormErrors();

    $interview = $application->interviews()->where('round_number', '!=', 1)->sole();

    expect($interview->round_number)->toBe(2)
        ->and($interview->meeting_link)->toBe('https://meet.example.com/xyz')
        ->and($application->refresh()->current_stage)->toBe(CandidateStage::InterviewScheduled);
});

test('the candidate 360 select candidate action selects from the latest completed interview', function (): void {
    $application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::FinalInterview]);
    Interview::factory()->create([
        'candidate_application_id' => $application->id,
        'round_number' => 3,
        'status' => InterviewStatus::Completed,
        'result' => InterviewResult::Selected,
    ]);

    Livewire::test(ViewCandidateApplication::class, ['record' => $application->getRouteKey()])
        ->callAction(TestAction::make('selectCandidate'));

    expect($application->refresh()->current_stage)->toBe(CandidateStage::Selected);
});

test('the candidate 360 select candidate action is hidden without a completed interview', function (): void {
    $application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::InterviewScheduled]);
    Interview::factory()->create(['candidate_application_id' => $application->id, 'status' => InterviewStatus::Scheduled]);

    Livewire::test(ViewCandidateApplication::class, ['record' => $application->getRouteKey()])
        ->assertActionHidden(TestAction::make('selectCandidate'));
});

test('an interview can be scheduled from the application interviews tab', function (): void {
    $application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::Shortlisted]);

    Livewire::test(InterviewsRelationManager::class, [
        'ownerRecord' => $application,
        'pageClass' => ViewCandidateApplication::class,
    ])
        ->callAction(TestAction::make('scheduleInterview')->table(), data: [
            'interviewer_id' => Interviewer::factory()->create()->employee_id,
            'scheduled_at' => now()->addDay(),
            'mode' => 'phone',
        ])
        ->assertHasNoFormErrors();

    expect($application->interviews()->count())->toBe(1)
        ->and($application->refresh()->current_stage)->toBe(CandidateStage::InterviewScheduled);
});

test('the schedule form lists only candidates who are not selected yet', function (): void {
    $interviewing = CandidateApplication::factory()->create(['current_stage' => CandidateStage::FinalInterview]);
    CandidateApplication::factory()->create(['current_stage' => CandidateStage::Selected]);
    CandidateApplication::factory()->create(['current_stage' => CandidateStage::OfferInitiated]);

    Livewire::test(CreateInterview::class)
        ->assertFormFieldExists('candidate_application_id', fn (Select $field): bool => array_keys($field->getOptions()) === [$interviewing->id]);
});

test('the application page offers "Schedule Interview" until the candidate is selected', function (CandidateStage $stage, bool $isOffered): void {
    $application = CandidateApplication::factory()->create(['current_stage' => $stage]);

    $page = Livewire::test(ViewCandidateApplication::class, ['record' => $application->getKey()]);

    $isOffered ? $page->assertActionVisible('scheduleInterview') : $page->assertActionHidden('scheduleInterview');
})->with(['final interview' => [CandidateStage::FinalInterview, true], 'selected' => [CandidateStage::Selected, false]]);
