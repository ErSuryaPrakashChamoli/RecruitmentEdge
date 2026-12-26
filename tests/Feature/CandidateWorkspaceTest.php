<?php

use App\Enums\ApplicationStatus;
use App\Enums\CandidateStage;
use App\Enums\FollowupStatus;
use App\Enums\InterviewStatus;
use App\Enums\JoiningStatus;
use App\Enums\OfferStatus;
use App\Enums\RequisitionStatus;
use App\Filament\Resources\CandidateApplications\Actions\ApplicationActions;
use App\Filament\Resources\CandidateApplications\CandidateApplicationResource;
use App\Filament\Resources\CandidateApplications\Pages\ListCandidateApplications;
use App\Filament\Resources\Candidates\CandidateResource;
use App\Filament\Resources\Candidates\Pages\ListCandidates;
use App\Filament\Resources\Candidates\Pages\ViewCandidate;
use App\Filament\Support\CandidateActions;
use App\Filament\Support\RecentCandidates;
use App\Livewire\ApplicationWorkspace;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\CandidateJoining;
use App\Models\Employee;
use App\Models\Interview;
use App\Models\Interviewer;
use App\Models\InterviewFeedback;
use App\Models\Offer;
use App\Models\RecruitmentFollowup;
use App\Models\RecruitmentRejectionReason;
use App\Models\RecruitmentRequisition;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

/**
 * The candidate page as the one place to work on a candidate (owner, 2026-12-18): a card per application with every
 * action on it, its interviews, offer, joining and follow-ups.
 */
beforeEach(function (): void {
    informationFormsReceived();
    $this->seed(RolePermissionSeeder::class);

    $this->recruiter = Employee::factory()->create();
    $this->user = User::factory()->create(['employee_id' => $this->recruiter->id]);
    $this->user->assignRole('chro');
    actingAs($this->user);

    $this->application = CandidateApplication::factory()->create([
        'recruiter_id' => $this->recruiter->id,
        'current_stage' => CandidateStage::Sourced,
        'status' => ApplicationStatus::Active,
    ]);
});

/**
 * @param  array<string, mixed>  $query
 */
function applicationCard(CandidateApplication $application, array $query = []): mixed
{
    return Livewire::withQueryParams($query)->test(ApplicationWorkspace::class, ['applicationId' => $application->id]);
}

/**
 * An action of a row (interview, offer, joining, follow-up) on the card.
 */
function cardAction(string $name, mixed $record): TestAction
{
    return TestAction::make($name)->arguments(['record' => $record->getKey()]);
}

test('the candidates list offers "Take action", which opens the candidate page', function (): void {
    $candidate = $this->application->candidate;
    $takeAction = TestAction::make('view')->table($candidate);

    Livewire::test(ListCandidates::class)
        ->assertActionHasLabel($takeAction, 'Take action')
        ->assertActionHasUrl($takeAction, CandidateResource::getUrl('view', ['record' => $candidate]));
});

test('the applications list offers "Take action", which opens the application page', function (): void {
    $takeAction = TestAction::make('view')->table($this->application);

    Livewire::test(ListCandidateApplications::class)
        ->assertActionHasLabel($takeAction, 'Take action')
        ->assertActionHasUrl($takeAction, CandidateApplicationResource::getUrl('view', ['record' => $this->application]));
});

test('the candidate page shows the person, a card per application and the timeline', function (): void {
    $other = CandidateApplication::factory()->create(['candidate_id' => $this->application->candidate_id, 'recruiter_id' => $this->recruiter->id]);

    $this->get(CandidateResource::getUrl('view', ['record' => $this->application->candidate]))
        ->assertSuccessful()
        ->assertSee($this->application->candidate->full_name)
        ->assertSee($this->application->application_code)
        ->assertSee($other->application_code)
        ->assertSee('Move to next stage')
        ->assertSee('Schedule Interview')
        ->assertSee('Timeline');
});

test('a candidate without an application can be applied to an open position from their page', function (): void {
    $candidate = Candidate::factory()->create();
    $open = RecruitmentRequisition::factory()->create(['status' => RequisitionStatus::Open]);
    $closed = RecruitmentRequisition::factory()->create(['status' => RequisitionStatus::Closed]);

    $page = Livewire::test(ViewCandidate::class, ['record' => $candidate->getKey()])
        ->assertSee('Not applied to any position yet');

    $page->callAction('applyToPosition', ['requisition_id' => $closed->id, 'recruiter_id' => $this->recruiter->id, 'priority' => 'high'])
        ->assertHasActionErrors(['requisition_id']);
    expect($candidate->applications()->count())->toBe(0);

    Livewire::test(ViewCandidate::class, ['record' => $candidate->getKey()])
        ->callAction('applyToPosition', ['requisition_id' => $open->id, 'recruiter_id' => $this->recruiter->id, 'priority' => 'high'])
        ->assertHasNoActionErrors();

    expect($candidate->applications()->sole())
        ->requisition_id->toBe($open->id)
        ->current_stage->toBe(CandidateStage::Sourced)
        ->status->toBe(ApplicationStatus::Active)
        ->application_code->toStartWith('APP-');
});

test('the card moves the application one stage and then shows the new stage', function (): void {
    $next = CandidateStage::cases()[1];

    applicationCard($this->application)
        ->callAction('advanceStage', ['stage' => $next->value])
        ->assertHasNoErrors()
        ->assertDispatched('refresh-page')
        ->assertSeeHtmlInOrder(['aria-current="step"', $next->label()]);

    expect($this->application->refresh()->current_stage)->toBe($next);
});

test('an interview is scheduled, rescheduled and given feedback from the card', function (): void {
    $interviewer = Interviewer::factory()->create()->employee;

    applicationCard($this->application)->callAction('scheduleInterview', [
        'interviewer_id' => $interviewer->id,
        'scheduled_at' => now()->addDay(),
        'mode' => 'video_call',
    ])->assertHasNoErrors();

    $interview = $this->application->interviews()->sole();

    applicationCard($this->application)
        ->assertSee($interviewer->fullName())
        ->callAction(cardAction('interviewReschedule', $interview), ['scheduled_at' => '2027-01-05 11:00', 'remarks' => 'Asked for a later date'])
        ->assertHasNoErrors();

    expect($interview->refresh()->scheduled_at->format('Y-m-d H:i'))->toBe('2027-01-05 11:00');

    applicationCard($this->application)->callAction(cardAction('interviewConfirm', $interview));
    expect($interview->refresh()->status)->toBe(InterviewStatus::Confirmed);
});

test('once the candidate is selected, a held interview offers nothing more and no other interview is scheduled', function (): void {
    $interview = Interview::factory()->for($this->application)->create(['status' => InterviewStatus::Scheduled, 'scheduled_at' => now()->subDay()]);
    InterviewFeedback::factory()->create(['interview_id' => $interview->id]);
    $buttons = ['interviewConfirm', 'interviewReschedule', 'interviewComplete', 'interviewHold', 'interviewNoShow', 'interviewCancelInterview'];

    $this->application->forceFill(['current_stage' => CandidateStage::FinalInterview])->saveQuietly();
    $card = applicationCard($this->application)->assertActionVisible('scheduleInterview')->assertActionVisible('inviteToSelfSchedule');
    foreach ($buttons as $button) {
        $card->assertActionVisible(cardAction($button, $interview));
    }

    $this->application->forceFill(['current_stage' => CandidateStage::OfferInitiated])->saveQuietly();
    $card = applicationCard($this->application)
        ->assertActionHidden('scheduleInterview')
        ->assertActionHidden('inviteToSelfSchedule')
        ->assertSee('Held');
    foreach ($buttons as $button) {
        $card->assertActionHidden(cardAction($button, $interview));
    }
});

test('an interview without feedback can still be called off after the candidate is selected', function (): void {
    $this->application->forceFill(['current_stage' => CandidateStage::Selected])->saveQuietly();
    $interview = Interview::factory()->for($this->application)->create(['status' => InterviewStatus::Scheduled, 'scheduled_at' => now()->addDay()]);

    applicationCard($this->application)
        ->callAction(cardAction('interviewCancelInterview', $interview), ['remarks' => 'Already selected'])
        ->assertHasNoErrors();

    expect($interview->refresh()->status)->toBe(InterviewStatus::Cancelled);
});

test('an offer is released and a joining confirmed from the card', function (): void {
    $offer = Offer::factory()->create(['candidate_application_id' => $this->application->id, 'status' => OfferStatus::Initiated, 'offer_expiry' => now()->addMonth()]);

    applicationCard($this->application)
        ->assertSee($offer->offer_code)
        ->callAction(cardAction('offerReleaseOffer', $offer), ['details_checked' => true]);
    expect($offer->refresh()->status)->toBe(OfferStatus::Released);

    joiningStepsDone();
    $joining = lifecycleFixture(fn () => CandidateJoining::factory()->create(['candidate_application_id' => $this->application->id, 'status' => JoiningStatus::Expected]));

    applicationCard($this->application)->callAction(cardAction('joiningConfirmJoining', $joining));
    expect($joining->refresh()->status)->toBe(JoiningStatus::Confirmed);
});

test('a follow-up is added and completed from the card', function (): void {
    applicationCard($this->application)
        ->callAction('addFollowup', ['followup_type' => 'call', 'followup_date' => now()->addDay()])
        ->assertHasNoErrors();

    $followup = $this->application->followups()->sole();

    applicationCard($this->application)
        ->callAction(cardAction('followupComplete', $followup), ['outcome' => 'Will join on Monday'])
        ->assertHasNoErrors();

    expect($followup->refresh())->status->toBe(FollowupStatus::Completed)->outcome->toBe('Will join on Monday');
});

test('rejecting shows the reason and leaves only "Reactivate"', function (): void {
    $reason = RecruitmentRejectionReason::factory()->create(['name' => 'Notice period too long', 'is_active' => true]);

    applicationCard($this->application)
        ->callAction('reject', ['rejection_reason_id' => $reason->id])
        ->assertSee('Notice period too long')
        ->assertActionVisible('reactivate')
        ->assertActionHidden('advanceStage')
        ->assertActionHidden('reject');
});

test('an application outside the person\'s team cannot be opened as a card', function (): void {
    $manager = User::factory()->create(['employee_id' => Employee::factory()->create()->id]);
    $manager->assignRole('manager');
    actingAs($manager);

    applicationCard($this->application)->assertStatus(404);
});

test('an action cannot reach a record of another application', function (): void {
    $foreign = RecruitmentFollowup::factory()->create();

    applicationCard($this->application)
        ->call('mountAction', 'followupComplete', ['record' => $foreign->id])
        ->assertStatus(404);

    expect($foreign->refresh()->status)->toBe(FollowupStatus::Pending);
});

test('a person sees only the actions their role allows', function (): void {
    $employee = Employee::factory()->reportingTo($this->recruiter)->create();
    $viewer = User::factory()->create(['employee_id' => $employee->id]);
    $viewer->assignRole('recruiter');
    $viewer->roles->first()->revokePermissionTo(['pipeline.transition', 'candidates.update']);
    $own = CandidateApplication::factory()->create(['recruiter_id' => $employee->id]);
    actingAs($viewer->fresh());

    applicationCard($own)
        ->assertActionHidden('advanceStage')
        ->assertActionHidden('reject')
        ->assertActionHidden('reassignRecruiter')
        ->assertDontSee('Hold or reject');
});

test('a link opens the action on the right application, ready to fill in', function (): void {
    $other = CandidateApplication::factory()->create(['candidate_id' => $this->application->candidate_id, 'recruiter_id' => $this->recruiter->id]);
    $query = ['action' => 'addFollowup', 'actionComponent' => "application-{$this->application->id}"];

    expect(array_column(applicationCard($this->application, $query)->call('mountDefaultActions')->get('mountedActions'), 'name'))->toBe(['addFollowup'])
        ->and(applicationCard($other, $query)->call('mountDefaultActions')->get('mountedActions'))->toBe([]);
});

test('the move dialog waits for interview feedback and leads to the feedback form', function (): void {
    lifecycleFixture(fn () => $this->application->forceFill(['current_stage' => CandidateStage::InterviewScheduled])->save());
    $interview = Interview::factory()->create(['candidate_application_id' => $this->application->id, 'interviewer_id' => $this->recruiter->id]);

    $dialog = applicationCard($this->application)->mountAction('advanceStage')
        ->assertMountedActionModalSee(['Your interview feedback is needed first', 'Add feedback'])
        ->assertMountedActionModalSeeHtml('action=interviewAddFeedback')
        ->assertMountedActionModalDontSee('Save and move');

    // Saving anyway (the dialog was already open) is refused, not an error.
    $dialog->callMountedAction()->assertNotified('Application could not be updated');
    expect($this->application->fresh()->current_stage)->toBe(CandidateStage::InterviewScheduled);

    InterviewFeedback::factory()->create(['interview_id' => $interview->id]);

    applicationCard($this->application)->mountAction('advanceStage')
        ->assertMountedActionModalSee('Save and move')
        ->assertMountedActionModalDontSee('nterview feedback is needed first')
        ->callMountedAction()
        ->assertNotified('Stage updated');
    expect($this->application->fresh()->current_stage)->toBe(CandidateStage::Interview1);
});

test('the recruiter is not offered the feedback of somebody else\'s interview, but may change its interviewer', function (): void {
    lifecycleFixture(fn () => $this->application->forceFill(['current_stage' => CandidateStage::InterviewScheduled])->save());
    $interview = Interview::factory()->create(['candidate_application_id' => $this->application->id]);

    applicationCard($this->application)
        ->assertActionHidden(cardAction('interviewAddFeedback', $interview))
        ->mountAction('advanceStage')
        ->assertMountedActionModalSee(['Interview feedback is needed first', "Only the interviewer can give it: {$interview->interviewer->fullName()}", 'Change interviewer'])
        ->assertMountedActionModalSeeHtml('action=interviewReschedule')
        ->assertMountedActionModalDontSee(['Add feedback', 'Save and move']);
});

test('without any interview the move dialog leads to scheduling one', function (): void {
    lifecycleFixture(fn () => $this->application->forceFill(['current_stage' => CandidateStage::InterviewScheduled])->save());

    applicationCard($this->application)->mountAction('advanceStage')
        ->assertMountedActionModalSee(['No interview has been held', 'Schedule interview'])
        ->assertMountedActionModalDontSee('Save and move');
});

test('a form opened from the card says whom it is for', function (string $action, string $heading): void {
    expect(applicationCard($this->application)->mountAction($action)->instance()->getMountedAction()->getModalHeading())
        ->toBe(str_replace('{name}', $this->application->candidate->full_name, $heading));
})->with([
    ['scheduleInterview', 'Schedule an interview for {name}'],
    ['addFollowup', 'Add a follow-up for {name}'],
    ['inviteToSelfSchedule', 'Invite {name} to choose an interview time'],
]);

test('each candidate action has its own name and works on the record its name says', function (): void {
    foreach (CandidateActions::all() as $name => $entry) {
        expect($entry['action'])->toBeInstanceOf(Action::class)
            ->and($entry['action']->getName())->toBe($name)
            ->and(CandidateActions::typeOf($name))->toBe($entry['type']);
    }

    expect(array_keys(CandidateActions::all()))->toContain(ApplicationActions::addFollowup()->getName());
});

test('opening a candidate remembers them for the search, newest first and without repeats', function (): void {
    $second = Candidate::factory()->create();

    foreach ([$this->application->candidate, $second, $this->application->candidate] as $candidate) {
        Livewire::test(ViewCandidate::class, ['record' => $candidate->getKey()])->assertSuccessful();
    }

    expect(RecentCandidates::ids())->toBe([$this->application->candidate_id, $second->id]);
});

test('a candidate given to another team leads back to the candidates list with the reason, not to a 404', function (): void {
    $recruiter = User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('recruiter');
    $application = CandidateApplication::factory()->create(['recruiter_id' => $recruiter->employee_id]);
    $link = CandidateResource::getUrl('view', ['record' => $application->candidate_id, 'actionComponent' => "application-{$application->id}"]);

    actingAs($recruiter)->get($link)->assertOk();

    lifecycleFixture(fn () => $application->forceFill(['recruiter_id' => Employee::factory()->create()->id])->save());

    $this->get($link)->assertRedirect(CandidateResource::getUrl());
    $this->get(CandidateResource::getUrl())->assertOk();
    Notification::assertNotified('This candidate cannot be opened');
    $this->get(CandidateResource::getUrl('edit', ['record' => $application->candidate_id]))->assertRedirect(CandidateResource::getUrl());
});

test('someone who may not see candidates at all is led to their home page', function (): void {
    $user = User::factory()->create(['employee_id' => Employee::factory()->create()->id]);

    expect(actingAs($user)->get(CandidateResource::getUrl('view', ['record' => $this->application->candidate_id]))->headers->get('Location'))
        ->not->toBeNull()
        ->not->toBe(CandidateResource::getUrl());
});
