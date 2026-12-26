<?php

use App\Enums\ApplicationStatus;
use App\Enums\CandidateStage;
use App\Enums\InterviewMode;
use App\Enums\InterviewResult;
use App\Enums\InterviewStatus;
use App\Enums\JoiningStatus;
use App\Enums\OfferStatus;
use App\Enums\OpeningStep;
use App\Enums\RequisitionStatus;
use App\Filament\Resources\CandidateApplications\Pages\ListCandidateApplications;
use App\Filament\Resources\CandidateApplications\Pages\ViewCandidateApplication;
use App\Filament\Resources\RecruitmentRequisitions\Pages\EditRecruitmentRequisition;
use App\Filament\Resources\RecruitmentRequisitions\Pages\ListRecruitmentRequisitions;
use App\Filament\Resources\RecruitmentRequisitions\Pages\ViewRecruitmentRequisition;
use App\Models\CandidateApplication;
use App\Models\CandidateJoining;
use App\Models\Employee;
use App\Models\Interview;
use App\Models\Interviewer;
use App\Models\InterviewFeedback;
use App\Models\Offer;
use App\Models\RecruitmentRejectionReason;
use App\Models\RecruitmentRequisition;
use App\Models\User;
use App\Services\AI\Tools\ToolRegistry;
use App\Services\ApplicationAssignmentService;
use App\Services\CandidateJoiningService;
use App\Services\InterviewSchedulingService;
use App\Services\InterviewService;
use App\Services\OfferResponseService;
use App\Services\OfferService;
use App\Services\Openings\RequisitionOpenings;
use App\Services\PipelineTemplateService;
use App\Services\RequisitionService;
use App\Services\StageTransitionService;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

/*
 * Never more people than openings (owner, 2026-12-20): several recruiters work on one requisition, and a candidate takes
 * up one of its openings from the moment they are selected, whoever found them. RequisitionOpenings decides it.
 */
beforeEach(function (): void {
    joiningStepsDone();
    Mail::fake();
    $this->seed(RolePermissionSeeder::class);
    informationFormsReceived();

    $this->manager = openingsStaff('chro', 'Meera', 'Iyer');
    $this->rina = openingsStaff('recruiter', 'Rina', 'Rao');
    $this->vikram = openingsStaff('recruiter', 'Vikram', 'Shah');
    $this->transitions = app(StageTransitionService::class);
    $this->openings = app(RequisitionOpenings::class);
});

function openingsStaff(string $role, string $first, string $last): User
{
    return User::factory()->create(['employee_id' => Employee::factory()->create(['first_name' => $first, 'last_name' => $last])->id])->assignRole($role);
}

function openingsRequisition(int $openings, User ...$recruiters): RecruitmentRequisition
{
    $requisition = lifecycleFixture(fn () => RecruitmentRequisition::factory()->create(['openings' => $openings, 'status' => RequisitionStatus::Open]));
    $requisition->recruiters()->attach(array_map(fn (User $user): int => $user->employee_id, $recruiters));

    return $requisition;
}

function openingsApplication(RecruitmentRequisition $requisition, User $recruiter, CandidateStage $stage = CandidateStage::FinalInterview, ?OfferStatus $offer = null, ?JoiningStatus $joining = null, ApplicationStatus $status = ApplicationStatus::Active): CandidateApplication
{
    $application = CandidateApplication::factory()->create(['requisition_id' => $requisition->id, 'recruiter_id' => $recruiter->employee_id, 'current_stage' => $stage, 'status' => $status]);
    $made = $offer !== null ? Offer::factory()->create(['candidate_application_id' => $application->id, 'status' => $offer]) : null;

    if ($joining !== null) {
        CandidateJoining::factory()->create(['candidate_application_id' => $application->id, 'offer_id' => $made?->id, 'status' => $joining]);
    }

    return $application;
}

/**
 * @return list<string>
 */
function openingsAlerts(User $user): array
{
    return $user->notifications()->where('data->title', 'like', '[Requisitions]%')->reorder('created_at')->get()->map(fn ($notification): string => $notification->data['title'].' '.$notification->data['body'])->all();
}

test('who takes up an opening, and how far they have come', function (CandidateStage $stage, ?OfferStatus $offer, ?JoiningStatus $joining, ApplicationStatus $status, ?OpeningStep $step): void {
    $requisition = openingsRequisition(3);
    $application = openingsApplication($requisition, $this->rina, $stage, $offer, $joining, $status);

    expect($this->openings->summary($requisition)->holders->get($application->id))->toBe($step)
        ->and($this->openings->holds($application))->toBe($step !== null)
        ->and((int) RecruitmentRequisition::query()->withTakenOpeningsCount()->sole()->taken_openings_count)->toBe($step === null ? 0 : 1)
        ->and($requisition->fresh()->freeOpenings())->toBe($step === null ? 3 : 2);
})->with([
    'still interviewing' => [CandidateStage::FinalInterview, null, null, ApplicationStatus::Active, null],
    'selected' => [CandidateStage::Selected, null, null, ApplicationStatus::Active, OpeningStep::Selected],
    'selected, then on hold' => [CandidateStage::Selected, null, null, ApplicationStatus::OnHold, null],
    'selected, then rejected' => [CandidateStage::Selected, null, null, ApplicationStatus::Rejected, null],
    'offer being prepared' => [CandidateStage::OfferInitiated, OfferStatus::Initiated, null, ApplicationStatus::Active, OpeningStep::Offered],
    'offer released' => [CandidateStage::OfferReleased, OfferStatus::Released, null, ApplicationStatus::Active, OpeningStep::Released],
    'offer released, on hold' => [CandidateStage::OfferReleased, OfferStatus::Released, null, ApplicationStatus::OnHold, OpeningStep::Released],
    'offer lapsed, nothing decided yet' => [CandidateStage::OfferReleased, OfferStatus::Expired, null, ApplicationStatus::Active, OpeningStep::Selected],
    'offer accepted' => [CandidateStage::OfferAccepted, OfferStatus::Accepted, JoiningStatus::Expected, ApplicationStatus::Active, OpeningStep::Accepted],
    'joined' => [CandidateStage::Joined, OfferStatus::Accepted, JoiningStatus::Joined, ApplicationStatus::Active, OpeningStep::Joined],
    'did not join' => [CandidateStage::OfferAccepted, OfferStatus::Accepted, JoiningStatus::NoShow, ApplicationStatus::Dropout, null],
]);

describe('selecting', function (): void {
    test('the only opening goes to the first recruiter, and no path selects a second candidate', function (): void {
        $requisition = openingsRequisition(1, $this->rina, $this->vikram);
        $this->transitions->transitionTo(openingsApplication($requisition, $this->rina), CandidateStage::Selected, $this->rina->employee);

        $second = openingsApplication($requisition, $this->vikram);
        $interview = Interview::factory()->create(['candidate_application_id' => $second->id, 'status' => InterviewStatus::Completed, 'result' => InterviewResult::Selected]);
        InterviewFeedback::factory()->create(['interview_id' => $interview->id]);
        $says = "The only opening of {$requisition->code} is taken: 1 selected. No other candidate can be selected";

        expect($this->transitions->openingBlocker($second))->toStartWith($says)
            ->and(fn () => $this->transitions->transitionTo($second, CandidateStage::Selected))->toThrow(DomainException::class, $says)
            ->and(fn () => $this->transitions->advance($second, CandidateStage::Selected, $this->vikram->employee))->toThrow(DomainException::class, $says)
            ->and(fn () => app(InterviewService::class)->selectCandidate($interview, $this->vikram->employee))->toThrow(DomainException::class, $says)
            ->and($second->fresh()->current_stage)->toBe(CandidateStage::FinalInterview);
    });

    test('not even an override on a configured pipeline passes it', function (): void {
        $requisition = openingsRequisition(1);
        app(PipelineTemplateService::class)->applyToRequisition($requisition, app(PipelineTemplateService::class)->ensureDefaultTemplate());
        openingsApplication($requisition, $this->rina, CandidateStage::Selected);
        $second = openingsApplication($requisition, $this->vikram)->fresh();
        $selected = $requisition->pipelineStages()->where('milestone', CandidateStage::Selected->value)->sole();

        expect(fn () => $this->transitions->moveToStage($second, $selected, $this->manager->employee, 'He is better', override: true))
            ->toThrow(DomainException::class, 'is taken: 1 selected');
    });

    test('five openings take five candidates of any recruiter, not a sixth', function (): void {
        $requisition = openingsRequisition(5, $this->rina, $this->vikram);

        foreach ([$this->rina, $this->vikram, $this->rina, $this->vikram, $this->vikram] as $recruiter) {
            $this->transitions->transitionTo(openingsApplication($requisition, $recruiter), CandidateStage::Selected);
        }

        expect(fn () => $this->transitions->transitionTo(openingsApplication($requisition, $this->rina), CandidateStage::Selected))
            ->toThrow(DomainException::class, "All 5 openings of {$requisition->code} are taken: 5 selected.")
            ->and($this->openings->summary($requisition)->free())->toBe(0);
    });

    test('a candidate who leaves gives the opening to the next one', function (Closure $leave): void {
        $requisition = openingsRequisition(1);
        $first = openingsApplication($requisition, $this->rina, CandidateStage::Selected);
        $second = openingsApplication($requisition, $this->vikram);

        $leave($this->transitions, $first, RecruitmentRejectionReason::factory()->create());

        expect($this->transitions->transitionTo($second, CandidateStage::Selected)->current_stage)->toBe(CandidateStage::Selected)
            ->and(fn () => $this->transitions->reactivate($first->fresh(), $this->rina->employee))->toThrow(DomainException::class, 'The only opening');
    })->with([
        'rejected' => [fn (StageTransitionService $transitions, CandidateApplication $application, RecruitmentRejectionReason $reason) => $transitions->reject($application, $reason)],
        'dropped out' => [fn (StageTransitionService $transitions, CandidateApplication $application, RecruitmentRejectionReason $reason) => $transitions->dropout($application, $reason)],
        'put on hold' => [fn (StageTransitionService $transitions, CandidateApplication $application) => $transitions->hold($application, null, 'Asked to wait')],
    ]);

    test('a selected candidate moves to another requisition only where an opening is free', function (): void {
        $full = openingsRequisition(1);
        openingsApplication($full, $this->rina, CandidateStage::Selected);
        $from = openingsRequisition(1);
        $selected = openingsApplication($from, $this->vikram, CandidateStage::Selected);
        $interviewed = openingsApplication($from, $this->vikram);
        $assign = app(ApplicationAssignmentService::class);

        expect(fn () => $assign->moveToRequisition($selected, $full, $this->manager, 'Better fit'))->toThrow(DomainException::class, "The only opening of {$full->code} is taken")
            ->and($selected->fresh()->requisition_id)->toBe($from->id)
            ->and($assign->moveToRequisition($interviewed, $full, $this->manager, 'Better fit')->requisition_id)->toBe($full->id);
    });
});

describe('where more candidates than openings were selected before the rule', function (): void {
    beforeEach(function (): void {
        $this->requisition = openingsRequisition(1, $this->rina, $this->vikram);
    });

    test('the first offer takes the opening', function (): void {
        $first = openingsApplication($this->requisition, $this->rina, CandidateStage::Selected);
        $second = openingsApplication($this->requisition, $this->vikram, CandidateStage::Selected);
        $offers = app(OfferService::class);
        $terms = fn (CandidateApplication $application): array => [...Offer::factory()->raw(['candidate_application_id' => $application->id]), 'status' => OfferStatus::Draft];

        expect($offers->canRaiseOffer($first))->toBeTrue()->and($offers->canRaiseOffer($second))->toBeTrue();

        $offers->raise($terms($first), $this->rina->employee);

        expect($offers->canRaiseOffer($second))->toBeFalse()
            ->and(fn () => $offers->raise($terms($second), $this->vikram->employee))->toThrow(DomainException::class, '1 offer being prepared. No other offer can be made')
            ->and($second->offers()->count())->toBe(0);
    });

    test('releasing, accepting and joining each stop at the number of openings', function (): void {
        openingsApplication($this->requisition, $this->rina, CandidateStage::Joined, OfferStatus::Accepted, JoiningStatus::Joined);
        $initiated = openingsApplication($this->requisition, $this->vikram, CandidateStage::OfferInitiated, OfferStatus::Initiated)->offers()->sole();
        $released = openingsApplication($this->requisition, $this->vikram, CandidateStage::OfferReleased, OfferStatus::Released)->offers()->sole();
        $accepted = openingsApplication($this->requisition, $this->vikram, CandidateStage::OfferAccepted, OfferStatus::Accepted, JoiningStatus::Expected)->joining;

        expect(fn () => app(OfferService::class)->moveTo($initiated, OfferStatus::Released, $this->manager->employee))->toThrow(DomainException::class, 'No other offer can be released')
            ->and(fn () => app(OfferService::class)->moveTo($released, OfferStatus::Accepted, $this->manager->employee))->toThrow(DomainException::class, 'No other offer can be accepted')
            ->and(fn () => app(CandidateJoiningService::class)->markJoined($accepted))->toThrow(DomainException::class, 'Nobody else can be marked as joined')
            ->and($accepted->fresh()->status)->toBe(JoiningStatus::Expected);
    });

    test('a candidate who answers too late reads that the position is filled, and nothing is accepted', function (): void {
        openingsApplication($this->requisition, $this->rina, CandidateStage::OfferAccepted, OfferStatus::Accepted, JoiningStatus::Expected);
        $late = openingsApplication($this->requisition, $this->vikram, CandidateStage::OfferReleased, OfferStatus::Released)->offers()->sole();
        $answers = app(OfferResponseService::class);

        expect($answers->blocker($late))->toBe('This position has been filled in the meantime. Please contact your recruiter.')
            ->and(fn () => $answers->accept($late, $answers->release($late), drawnSignatureFile()))->toThrow(DomainException::class, 'This position has been filled')
            ->and($late->fresh()->status)->toBe(OfferStatus::Released);
    });
});

describe('the number of openings', function (): void {
    test('never goes below the openings already taken, and raising it makes room', function (): void {
        $requisition = openingsRequisition(2, $this->vikram);
        openingsApplication($requisition, $this->rina, CandidateStage::Selected);
        openingsApplication($requisition, $this->rina, CandidateStage::Joined, OfferStatus::Accepted, JoiningStatus::Joined);
        $next = openingsApplication($requisition, $this->vikram);
        $service = app(RequisitionService::class);

        expect(fn () => $service->update($requisition, $this->manager, ['openings' => 1]))->toThrow(DomainException::class, '2 openings are already taken (1 joined, 1 selected), so the number cannot go below 2.');

        actingAs($this->manager);
        Livewire::test(EditRecruitmentRequisition::class, ['record' => $requisition->getKey()])
            ->fillForm(['openings' => 1, 'hiring_manager_id' => $this->manager->employee_id])->call('save')->assertHasFormErrors(['openings'])
            ->fillForm(['openings' => 3])->call('save')->assertHasNoFormErrors();

        expect($requisition->fresh()->openings)->toBe(3)
            ->and($this->transitions->transitionTo($next, CandidateStage::Selected)->current_stage)->toBe(CandidateStage::Selected)
            ->and(openingsAlerts($this->vikram))->toHaveCount(1)
            ->and(openingsAlerts($this->vikram)[0])->toContain('An opening is free again')->toContain('1 of 3 openings is free');
    });

    test('a recruiter cannot raise it', function (): void {
        $requisition = openingsRequisition(1, $this->rina);

        expect(fn () => app(RequisitionService::class)->update($requisition, $this->rina, ['openings' => 2]))->toThrow(DomainException::class, 'You cannot change this requisition.');
    });
});

describe('once everybody has joined', function (): void {
    test('no more interviews are scheduled and everybody is asked to close the requisition', function (): void {
        $requisition = openingsRequisition(1, $this->rina, $this->vikram);
        $requisition->update(['hiring_manager_id' => $this->manager->employee_id]);
        $joining = openingsApplication($requisition, $this->rina, CandidateStage::OfferAccepted, OfferStatus::Accepted, JoiningStatus::Expected)->joining;
        $waiting = openingsApplication($requisition, $this->vikram, CandidateStage::Shortlisted);
        $interviewer = Interviewer::factory()->create();
        $details = ['interviewer_id' => $interviewer->employee_id, 'scheduled_at' => now()->addDay(), 'mode' => InterviewMode::InPerson];

        expect($this->openings->filledBlocker($waiting))->toBeNull();

        app(CandidateJoiningService::class)->markJoined($joining, actor: $this->rina->employee);

        $says = "The only opening of {$requisition->code} is filled: 1 joined. No more interviews can be scheduled";
        expect(fn () => app(InterviewService::class)->schedule($waiting, $details))->toThrow(DomainException::class, $says)
            ->and(fn () => app(InterviewSchedulingService::class)->invite($waiting))->toThrow(DomainException::class, $says)
            ->and($waiting->interviews()->count())->toBe(0)
            ->and(openingsAlerts($this->vikram))->toHaveCount(1)
            ->and(openingsAlerts($this->vikram)[0])->toContain('All openings are filled')->toContain('Please close the requisition')
            ->and(openingsAlerts($this->manager))->toHaveCount(1)
            ->and(openingsAlerts($this->rina))->toBe([]);

        actingAs($this->manager);
        Livewire::test(ViewCandidateApplication::class, ['record' => $waiting->getKey()])
            ->mountAction('scheduleInterview')
            ->assertMountedActionModalSee(['This position is filled', 'No opening is left'])
            ->assertMountedActionModalDontSee(['Interviewer', 'Information form needed']);
    });

    test('while offers are only out, the others go on interviewing', function (): void {
        $requisition = openingsRequisition(1);
        openingsApplication($requisition, $this->rina, CandidateStage::OfferAccepted, OfferStatus::Accepted, JoiningStatus::Expected);
        $waiting = openingsApplication($requisition, $this->vikram, CandidateStage::Shortlisted);

        $interview = app(InterviewService::class)->schedule($waiting, ['interviewer_id' => Interviewer::factory()->create()->employee_id, 'scheduled_at' => now()->addDay(), 'mode' => InterviewMode::InPerson]);

        expect($interview->exists)->toBeTrue();
    });
});

describe('the recruiters are told', function (): void {
    test('when the last opening is taken and when one is free again, without the candidate\'s name', function (): void {
        $requisition = openingsRequisition(2, $this->rina, $this->vikram);
        $first = openingsApplication($requisition, $this->rina);
        $second = openingsApplication($requisition, $this->rina);

        $this->transitions->transitionTo($first, CandidateStage::Selected, $this->rina->employee);
        expect(openingsAlerts($this->vikram))->toBe([]);

        $this->transitions->transitionTo($second, CandidateStage::Selected, $this->rina->employee);
        $this->travel(1)->seconds();
        $this->transitions->reject($second, RecruitmentRejectionReason::factory()->create(), $this->rina->employee);
        $this->transitions->reject($first, RecruitmentRejectionReason::factory()->create(), $this->rina->employee);

        $alerts = openingsAlerts($this->vikram);
        expect($alerts)->toHaveCount(2)
            ->and($alerts[0])->toContain('All openings are taken')->toContain($requisition->code)->toContain('(2 selected)')
            ->and($alerts[1])->toContain('An opening is free again')->toContain('1 of 2 openings is free')
            ->and(implode(' ', $alerts))->not->toContain($first->candidate->full_name)->not->toContain($second->candidate->full_name)
            ->and(openingsAlerts($this->rina))->toBe([]);
    });

    test('also when a candidate does not join', function (): void {
        $requisition = openingsRequisition(1, $this->vikram);
        $joining = openingsApplication($requisition, $this->rina, CandidateStage::OfferAccepted, OfferStatus::Accepted, JoiningStatus::Expected)->joining;

        app(CandidateJoiningService::class)->markNoShow($joining, RecruitmentRejectionReason::factory()->create());

        expect($this->openings->summary($requisition)->free())->toBe(1)
            ->and(openingsAlerts($this->vikram))->toHaveCount(1)
            ->and(openingsAlerts($this->vikram)[0])->toContain('An opening is free again');
    });
});

describe('on screen', function (): void {
    test('a recruiter sees who holds the opening, not whom: the dialogs, the page and the list', function (): void {
        $requisition = openingsRequisition(1, $this->rina, $this->vikram);
        $taken = openingsApplication($requisition, $this->rina, CandidateStage::OfferReleased, OfferStatus::Released);
        $mine = openingsApplication($requisition, $this->vikram);
        $interview = Interview::factory()->create(['candidate_application_id' => $mine->id, 'status' => InterviewStatus::Completed, 'result' => InterviewResult::Selected]);
        InterviewFeedback::factory()->create(['interview_id' => $interview->id]);

        actingAs($this->vikram);

        Livewire::test(ListCandidateApplications::class)
            ->mountAction(TestAction::make('advanceStage')->table($mine))
            ->assertMountedActionModalSee(['No opening is left', 'Rina Rao (Offer released)'])
            ->assertMountedActionModalDontSee([$taken->candidate->full_name, 'Save and move']);

        Livewire::test(ViewCandidateApplication::class, ['record' => $mine->getKey()])
            ->mountAction('selectCandidate')
            ->assertMountedActionModalSee(['No opening is left', 'Rina Rao (Offer released)'])
            ->assertMountedActionModalDontSee(['Confirm', 'Are you sure']);

        Livewire::test(ViewRecruitmentRequisition::class, ['record' => $requisition->getKey()])
            ->assertSee(['Who takes up the openings', 'Rina Rao', 'Offer released', 'A colleague\'s candidate'], false)
            ->assertDontSee($taken->candidate->full_name);

        Livewire::test(ListRecruitmentRequisitions::class)->assertTableColumnStateSet('free_openings', '0', $requisition);

        actingAs($this->rina);
        Livewire::test(ViewRecruitmentRequisition::class, ['record' => $requisition->getKey()])->assertSee($taken->candidate->full_name);
    });

    test('the Copilot tells openings nobody has joined for from openings that are free', function (string $tool, string $path): void {
        $requisition = openingsRequisition(3);
        openingsApplication($requisition, $this->rina, CandidateStage::OfferReleased, OfferStatus::Released);
        openingsApplication($requisition, $this->rina, CandidateStage::Joined, OfferStatus::Accepted, JoiningStatus::Joined);

        $data = app(ToolRegistry::class)->find($tool)->handle(['requisition_id' => $requisition->id], $this->manager)->data;

        expect(data_get($data, $path.'remaining_openings'))->toBe(2)->and(data_get($data, $path.'free_openings'))->toBe(1);
    })->with([['search_requisitions', 'requisitions.0.'], ['get_requisition', ''], ['get_requisition_pipeline', '']]);

    test('the list marks a requisition with more candidates than openings', function (): void {
        $requisition = openingsRequisition(1);
        openingsApplication($requisition, $this->rina, CandidateStage::Selected);
        openingsApplication($requisition, $this->vikram, CandidateStage::OfferReleased, OfferStatus::Released);

        actingAs($this->manager);
        Livewire::test(ListRecruitmentRequisitions::class)->assertTableColumnStateSet('free_openings', '1 too many', $requisition);
    });
});
