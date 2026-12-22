<?php

use App\Enums\ApplicationStatus;
use App\Enums\CandidateStage;
use App\Enums\InformationSheetStatus;
use App\Enums\InterviewStatus;
use App\Enums\SchedulingChannel;
use App\Filament\Resources\CandidateApplications\Pages\ViewCandidateApplication;
use App\Filament\Resources\CandidateApplications\RelationManagers\InterviewsRelationManager;
use App\Filament\Resources\Interviews\Pages\CreateInterview;
use App\Livewire\ApplicationWorkspace;
use App\Mail\CandidateInformationSheetLink;
use App\Models\CandidateApplication;
use App\Models\CandidateInformationSheet;
use App\Models\Employee;
use App\Models\Interview;
use App\Models\InterviewAvailabilitySlot;
use App\Models\Interviewer;
use App\Models\InterviewSchedulingInvitation;
use App\Models\RecruitmentRejectionReason;
use App\Models\RecruitmentStage;
use App\Models\RequisitionPipelineStage;
use App\Models\User;
use App\Services\InformationSheets\InformationFormGate;
use App\Services\InformationSheets\InformationSheetLinks;
use App\Services\InterviewSchedulingService;
use App\Services\InterviewService;
use App\Services\PipelineTemplateService;
use App\Services\StageTransitionService;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

/*
 * No first interview before the candidate's information form (owner, 2026-12-19): scheduling it starts with sending the
 * form, and until the filled-in form is received nothing is scheduled and the candidate moves no further. It is asked for
 * once: later rounds do not wait for it.
 */
beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    Mail::fake();

    $this->recruiter = Employee::factory()->create();
    $this->user = User::factory()->create(['employee_id' => $this->recruiter->id])->assignRole('chro');
    actingAs($this->user);

    $this->application = CandidateApplication::factory()->create(['recruiter_id' => $this->recruiter->id, 'current_stage' => CandidateStage::Shortlisted]);
});

/**
 * @return array<string, mixed>
 */
function formGateInterview(): array
{
    return ['interviewer_id' => Interviewer::factory()->create()->employee_id, 'scheduled_at' => now()->addDay()->format('Y-m-d H:i:s'), 'mode' => 'phone'];
}

function formGateSheet(CandidateApplication $application, string $state = 'received'): CandidateInformationSheet
{
    $sheet = CandidateInformationSheet::factory()->state(['recruiter_id' => $application->recruiter_id]);

    return match ($state) {
        'waiting' => $sheet->create(['candidate_id' => $application->candidate_id]),
        'expired' => $sheet->expired()->create(['candidate_id' => $application->candidate_id]),
        'needs check' => $sheet->needsCheck()->create(['matched_candidate_id' => $application->candidate_id]),
        'received' => $sheet->received()->create(['candidate_id' => $application->candidate_id]),
        'changes asked' => $sheet->received()->changesAsked()->create(['candidate_id' => $application->candidate_id]),
    };
}

describe('the rule', function (): void {
    test('the first interview is not scheduled until the filled-in form is received', function (?string $state, string $reason): void {
        if ($state !== null) {
            formGateSheet($this->application, $state);
        }

        expect(fn () => app(InterviewService::class)->schedule($this->application, formGateInterview()))->toThrow(DomainException::class, $reason)
            ->and($this->application->interviews()->count())->toBe(0)
            ->and($this->application->fresh()->current_stage)->toBe(CandidateStage::Shortlisted);

        formGateSheet($this->application);
        app(InterviewService::class)->schedule($this->application->fresh(), formGateInterview());

        expect($this->application->fresh()->current_stage)->toBe(CandidateStage::InterviewScheduled);
    })->with([
        'never sent' => [null, 'has not been sent the information form'],
        'sent, not filled in' => ['waiting', 'has not filled it in yet'],
        'link expired' => ['expired', 'its link has expired'],
        'held for a check' => ['needs check', 'still needs a check'],
        'sent back for changes' => ['changes asked', 'have not come back yet'],
    ]);

    test('somebody else\'s form does not count, and one form covers all applications of the same person', function (): void {
        formGateSheet(CandidateApplication::factory()->create());
        expect(fn () => app(InterviewService::class)->schedule($this->application, formGateInterview()))->toThrow(DomainException::class);

        formGateSheet($this->application);
        $second = CandidateApplication::factory()->create(['candidate_id' => $this->application->candidate_id, 'current_stage' => CandidateStage::Shortlisted]);

        expect(app(InterviewService::class)->schedule($second, formGateInterview())->status)->toBe(InterviewStatus::Scheduled);
    });

    test('a form sent back counts again as soon as the recruiter keeps it as it is', function (): void {
        $sheet = formGateSheet($this->application, 'changes asked');
        expect(app(InformationFormGate::class)->isMissing($this->application))->toBeTrue();

        app(InformationSheetLinks::class)->withdrawChanges($sheet);

        expect(app(InformationFormGate::class)->isMissing($this->application))->toBeFalse();
    });

    test('a candidate moves freely up to Profile Shortlisted and no further without the form', function (): void {
        $stages = app(StageTransitionService::class);
        $application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::Screened]);

        expect($stages->informationFormBlocker($application))->toBeNull()
            ->and($stages->advance($application, CandidateStage::Shortlisted)->current_stage)->toBe(CandidateStage::Shortlisted)
            ->and(fn () => $stages->advance($application, CandidateStage::InterviewScheduled))->toThrow(DomainException::class, 'information form');

        formGateSheet($application);

        expect($stages->advance($application->fresh(), CandidateStage::InterviewScheduled)->current_stage)->toBe(CandidateStage::InterviewScheduled);
    });

    test('later rounds, and a first round booked again, never ask for the form', function (InterviewStatus $firstRound, int $nextRound): void {
        $this->application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::InterviewScheduled]);
        Interview::factory()->create(['candidate_application_id' => $this->application->id, 'round_number' => 1, 'status' => $firstRound]);

        expect(app(InterviewService::class)->schedule($this->application, formGateInterview())->round_number)->toBe($nextRound)
            ->and(app(InterviewSchedulingService::class)->invite($this->application)->isOpen())->toBeTrue();
    })->with([
        'after the first round' => [InterviewStatus::Completed, 2],
        // A first round that did not take place is booked again (owner, 2026-12-22: the rounds go in turn).
        'after a cancelled first round' => [InterviewStatus::Cancelled, 1],
        'after a missed first round' => [InterviewStatus::NoShow, 1],
    ]);

    test('a candidate already being interviewed moves on without it', function (): void {
        $application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::Interview1]);
        Interview::factory()->create(['candidate_application_id' => $application->id, 'round_number' => 1, 'status' => InterviewStatus::Completed]);
        $unrecorded = CandidateApplication::factory()->create(['current_stage' => CandidateStage::Interview2]);

        expect(app(StageTransitionService::class)->advance($application, CandidateStage::Interview2)->current_stage)->toBe(CandidateStage::Interview2)
            ->and(app(InterviewService::class)->schedule($unrecorded, formGateInterview())->status)->toBe(InterviewStatus::Scheduled);
    });

    test('a pipeline override does not get past it', function (): void {
        $shortlisted = RecruitmentStage::factory()->milestone(CandidateStage::Shortlisted)->create();
        $selected = RecruitmentStage::factory()->milestone(CandidateStage::Selected)->create();
        $template = app(PipelineTemplateService::class)->create(['name' => 'Short'], [['recruitment_stage_id' => $shortlisted->id], ['recruitment_stage_id' => $selected->id]]);
        app(PipelineTemplateService::class)->applyToRequisition($this->application->requisition, $template);
        $target = RequisitionPipelineStage::query()->where('code', $selected->code)->sole();
        $override = fn () => app(StageTransitionService::class)->moveToStage($this->application->fresh(), $target, $this->recruiter, 'Correction', true);

        expect($override)->toThrow(DomainException::class, 'information form');

        formGateSheet($this->application);

        expect($override()->current_stage)->toBe(CandidateStage::Selected);
    });

    test('a candidate without a form can still be rejected', function (): void {
        $reason = RecruitmentRejectionReason::factory()->create();

        expect(app(StageTransitionService::class)->reject($this->application, $reason)->status)->toBe(ApplicationStatus::Rejected);
    });

    test('a candidate can neither be invited to choose a time nor book one from an older invitation', function (): void {
        $invitation = InterviewSchedulingInvitation::query()->create(['candidate_application_id' => $this->application->id, 'expires_at' => now()->addWeek()]);
        $slot = InterviewAvailabilitySlot::factory()->create();

        expect(fn () => app(InterviewSchedulingService::class)->invite($this->application))->toThrow(DomainException::class, 'information form')
            ->and(fn () => app(InterviewSchedulingService::class)->book($invitation, $slot, SchedulingChannel::SignedLink))->toThrow(DomainException::class, 'Please fill in your information form first')
            ->and($slot->fresh()->booked_count)->toBe(0);
    });
});

describe('on screen', function (): void {
    test('"Schedule Interview" sends the form first and schedules once it is back', function (): void {
        $card = fn () => Livewire::test(ApplicationWorkspace::class, ['applicationId' => $this->application->id]);

        $card()->mountAction('scheduleInterview')
            ->assertMountedActionModalSee(['Information form needed from '.$this->application->candidate->full_name, 'has not been sent', 'Send form'])
            ->assertMountedActionModalDontSee('Interviewer')
            ->callMountedAction()
            // The link itself, to copy or pass on by WhatsApp.
            ->assertMountedActionModalSee('Form link for '.$this->application->candidate->full_name);

        $sheet = CandidateInformationSheet::query()->sole();
        expect($sheet->only(['candidate_id', 'requisition_id', 'recruiter_id']))->toBe([
            'candidate_id' => $this->application->candidate_id,
            'requisition_id' => $this->application->requisition_id,
            'recruiter_id' => $this->recruiter->id,
        ])->and($this->application->interviews()->count())->toBe(0);
        Mail::assertQueued(CandidateInformationSheetLink::class, 1);

        // Asking again sends the same form, not a second one.
        $card()->mountAction('scheduleInterview')
            ->assertMountedActionModalSee(['has not filled it in yet', 'Send form again'])
            ->callMountedAction();
        expect(CandidateInformationSheet::query()->count())->toBe(1);
        Mail::assertQueued(CandidateInformationSheetLink::class, 2);

        $sheet->update(['submitted_at' => now()]);

        $card()->mountAction('scheduleInterview')
            ->assertMountedActionModalSee('Schedule an interview for '.$this->application->candidate->full_name)
            ->fillForm(formGateInterview())
            ->callMountedAction()
            ->assertHasNoErrors()
            ->assertNotified('Interview scheduled');
        expect($this->application->fresh()->current_stage)->toBe(CandidateStage::InterviewScheduled);
    });

    test('"Schedule Interview" sends a form that was sent back once more, and starts no second one', function (): void {
        $sheet = formGateSheet($this->application, 'changes asked');

        Livewire::test(ApplicationWorkspace::class, ['applicationId' => $this->application->id])
            ->mountAction('scheduleInterview')
            ->assertMountedActionModalSee(['have not come back yet', 'Open the form', 'Send form again'])
            ->callMountedAction()
            ->assertMountedActionModalSee('Form link for '.$sheet->full_name);

        expect(CandidateInformationSheet::query()->sole())->changes_requested->toBe(['photo'])->status()->toBe(InformationSheetStatus::ChangesAsked);
    });

    test('the form coming back while the window is open does not schedule anything by itself', function (): void {
        $window = Livewire::test(ViewCandidateApplication::class, ['record' => $this->application->getRouteKey()])->mountAction('scheduleInterview');
        formGateSheet($this->application);

        $window->callMountedAction();

        expect($this->application->interviews()->count())->toBe(0);
        Mail::assertNothingQueued();
    });

    test('the link window left open says the form has come in, and closing it leads on to scheduling', function (): void {
        $name = $this->application->candidate->full_name;
        $card = Livewire::test(ApplicationWorkspace::class, ['applicationId' => $this->application->id])
            ->mountAction('scheduleInterview')
            ->callMountedAction()
            ->assertMountedActionModalSee(['Form link for '.$name, 'Share on WhatsApp']);

        CandidateInformationSheet::query()->sole()->update(['submitted_at' => now()]);

        $card->call('$refresh')
            ->assertOk()
            ->assertMountedActionModalSee([$name.' has filled in the form', 'Open the form'])
            ->assertMountedActionModalDontSee(['Form link for', 'Share on WhatsApp'])
            ->call('unmountAction')
            ->assertOk()
            ->mountAction('scheduleInterview')
            ->assertMountedActionModalSee('Schedule an interview for '.$name);
    });

    test('the link window left open says when the form that came in needs a check', function (): void {
        $card = Livewire::test(ApplicationWorkspace::class, ['applicationId' => $this->application->id])->mountAction('scheduleInterview')->callMountedAction();

        CandidateInformationSheet::query()->sole()->update(['submitted_at' => now(), 'candidate_id' => null, 'matched_candidate_id' => $this->application->candidate_id]);

        $card->call('$refresh')->assertOk()->assertMountedActionModalSee(['needs a check first', 'Open the form']);
    });

    test('somebody who may not send forms is told why, without a button', function (): void {
        $this->user->syncRoles([]);
        $this->user->givePermissionTo(['candidates.viewAny', 'interviews.manage']);

        Livewire::test(ViewCandidateApplication::class, ['record' => $this->application->getRouteKey()])
            ->mountAction('scheduleInterview')
            ->assertMountedActionModalSee('has not been sent the information form')
            ->assertMountedActionModalDontSee('Send form');
    });

    test('the move dialog says what it waits for and offers no move, not even an override', function (): void {
        Livewire::test(ApplicationWorkspace::class, ['applicationId' => $this->application->id])
            ->mountAction('advanceStage')
            ->assertMountedActionModalSee(['The information form is needed first', 'information form is received', 'Send the form'])
            ->assertMountedActionModalSeeHtml('action=scheduleInterview')
            ->assertMountedActionModalDontSee(['Save and move', 'Override'])
            ->callMountedAction()
            ->assertNotified('Application could not be updated');

        expect($this->application->fresh()->current_stage)->toBe(CandidateStage::Shortlisted);
    });

    test('a new interview says at once that the picked candidate has no form yet', function (): void {
        $page = Livewire::test(CreateInterview::class)
            ->assertDontSee('The information form is needed first')
            ->fillForm(['candidate_application_id' => $this->application->id])
            ->assertSee('The information form is needed first')
            ->fillForm(formGateInterview())
            ->call('create')
            ->assertNotified('Interview could not be scheduled');
        expect(Interview::query()->count())->toBe(0);

        formGateSheet($this->application);

        $page->call('create')->assertHasNoFormErrors();
        expect(Interview::query()->count())->toBe(1);
    });

    test('the Interviews tab asks for the form before the first round, and not before the next', function (): void {
        $tab = fn () => Livewire::test(InterviewsRelationManager::class, ['ownerRecord' => $this->application->fresh(), 'pageClass' => ViewCandidateApplication::class])
            ->mountAction(TestAction::make('scheduleInterview')->table());

        $tab()->assertMountedActionModalSee('Send form')
            ->callMountedAction()
            ->assertMountedActionModalSee('Form link for');
        expect(CandidateInformationSheet::query()->sole()->candidate_id)->toBe($this->application->candidate_id);

        Interview::factory()->create(['candidate_application_id' => $this->application->id, 'round_number' => 1]);

        $tab()->assertMountedActionModalDontSee('Send form')
            ->fillForm(formGateInterview())
            ->callMountedAction()
            ->assertHasNoFormErrors();
        expect($this->application->interviews()->count())->toBe(2);
    });
});

test('"Shortlisted" becomes "Profile Shortlisted" everywhere it was copied, but not where a client renamed it', function (): void {
    $stage = RecruitmentStage::factory()->milestone(CandidateStage::Shortlisted)->create(['code' => 'shortlisted', 'name' => 'Shortlisted']);
    $template = app(PipelineTemplateService::class)->create(['name' => 'Flow'], [['recruitment_stage_id' => $stage->id]]);
    app(PipelineTemplateService::class)->applyToRequisition($this->application->requisition, $template);
    $migration = require database_path('migrations/2026_12_19_150000_rename_shortlisted_stage_to_profile_shortlisted.php');

    $migration->up();
    expect($stage->fresh()->name)->toBe(CandidateStage::Shortlisted->label())
        ->and(RequisitionPipelineStage::query()->sole()->name)->toBe('Profile Shortlisted');

    DB::table('recruitment_stages')->where('id', $stage->id)->update(['name' => 'CV approved']);
    $migration->up();
    expect($stage->fresh()->name)->toBe('CV approved');
});
