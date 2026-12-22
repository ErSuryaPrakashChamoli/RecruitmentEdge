<?php

use App\Enums\ApplicationStatus;
use App\Enums\CandidateStage;
use App\Enums\InterviewResult;
use App\Enums\InterviewRoundNumber;
use App\Enums\InterviewStatus;
use App\Enums\StageHistoryEvent;
use App\Filament\Resources\CandidateApplications\Tables\CandidateApplicationsTable;
use App\Filament\Resources\Interviews\Pages\CreateInterview;
use App\Filament\Resources\Interviews\Pages\ListInterviews;
use App\Livewire\ApplicationWorkspace;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\Interview;
use App\Models\Interviewer;
use App\Models\InterviewFeedback;
use App\Models\RecruitmentRequisition;
use App\Models\RecruitmentStage;
use App\Models\RequisitionPipelineStage;
use App\Models\User;
use App\Services\InterviewService;
use App\Services\PipelineTemplateService;
use App\Services\StageTransitionService;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Select;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

/**
 * After an interview the recruiter decides which rounds are still needed (owner, 2026-12-19): the second and the final
 * round may be left out, a round may be added before the final, and a round once chosen must be held, with feedback.
 */
beforeEach(function (): void {
    $this->service = app(StageTransitionService::class);
});

/**
 * An application at $stage whose rounds $held each have their feedback.
 *
 * @param  array<int, int>  $held
 * @param  array<string, mixed>  $attributes
 */
function roundChoiceApplication(CandidateStage $stage, array $held = [1], array $attributes = []): CandidateApplication
{
    $application = CandidateApplication::factory()->create(['current_stage' => $stage, ...$attributes]);

    foreach ($held as $round) {
        roundChoiceHold($application, $round);
    }

    return $application;
}

function roundChoiceHold(CandidateApplication $application, int $round): Interview
{
    $interview = Interview::factory()->for($application)->create(['round_number' => $round]);
    InterviewFeedback::factory()->create(['interview_id' => $interview->id]);

    return $interview;
}

/**
 * An application at the first of $stages, which make up its requisition's own pipeline.
 *
 * @param  array<int, RecruitmentStage>  $stages
 */
function roundChoiceOnPipeline(array $stages): CandidateApplication
{
    $requisition = RecruitmentRequisition::factory()->create();
    $pipelines = app(PipelineTemplateService::class);
    $pipelines->applyToRequisition($requisition, $pipelines->create(
        ['name' => 'Flow '.uniqid()],
        array_map(fn (RecruitmentStage $stage): array => ['recruitment_stage_id' => $stage->id], $stages),
    ));

    return roundChoiceApplication($stages[0]->milestone, [1], ['requisition_id' => $requisition->id]);
}

function roundChoiceStage(CandidateApplication $application, RecruitmentStage $stage): RequisitionPipelineStage
{
    return $application->requisition->pipelineStages()->where('code', $stage->code)->sole();
}

function roundChoiceSignIn(): User
{
    test()->seed(RolePermissionSeeder::class);
    $user = User::factory()->create(['employee_id' => Employee::factory()->create()->id]);
    $user->assignRole('chro');
    actingAs($user);

    return $user;
}

test('after an interview the further rounds and the stage behind them are offered', function (CandidateStage $stage, array $offered): void {
    $application = CandidateApplication::factory()->create(['current_stage' => $stage]);

    expect($this->service->allowedNextCanonicalStages($application)->all())->toBe($offered);
})->with([
    'before interviewing' => [CandidateStage::Shortlisted, [CandidateStage::InterviewScheduled]],
    'first round still to be recorded' => [CandidateStage::InterviewScheduled, [CandidateStage::Interview1]],
    'after the first round' => [CandidateStage::Interview1, [CandidateStage::Interview2, CandidateStage::FinalInterview, CandidateStage::Selected]],
    'after the second round' => [CandidateStage::Interview2, [CandidateStage::FinalInterview, CandidateStage::Selected]],
    'after the final round' => [CandidateStage::FinalInterview, [CandidateStage::Selected]],
    'after selection' => [CandidateStage::Selected, [CandidateStage::OfferInitiated]],
    'at the last stage' => [CandidateStage::OnboardingCompleted, []],
]);

test('a candidate is selected after the first round when no further round is needed', function (): void {
    $application = roundChoiceApplication(CandidateStage::Interview1);

    $this->service->advance($application, CandidateStage::Selected);

    expect($application->fresh())
        ->current_stage->toBe(CandidateStage::Selected)
        ->awaited_round->toBeNull();
});

test('a chosen round holds the candidate until it is held and has its feedback', function (CandidateStage $choice, InterviewRoundNumber $round): void {
    $application = roundChoiceApplication(CandidateStage::Interview1);
    $this->service->advance($application, $choice);

    expect(fn () => $this->service->advance($application->fresh(), CandidateStage::Selected))
        ->toThrow(DomainException::class, "The {$round->label()} round was chosen for this candidate and has not been held yet.");

    $interview = Interview::factory()->for($application)->create(['round_number' => $round->value]);
    expect(fn () => $this->service->advance($application->fresh(), CandidateStage::Selected))
        ->toThrow(DomainException::class, 'has no feedback yet')
        ->and($application->fresh()->current_stage)->toBe($choice);

    InterviewFeedback::factory()->create(['interview_id' => $interview->id]);
    $this->service->advance($application->fresh(), CandidateStage::Selected);

    expect($application->fresh()->current_stage)->toBe(CandidateStage::Selected);
})->with([
    'second round' => [CandidateStage::Interview2, InterviewRoundNumber::Second],
    'final round' => [CandidateStage::FinalInterview, InterviewRoundNumber::Final],
]);

test('a chosen round that did not take place is still to be held', function (InterviewStatus $status): void {
    $application = roundChoiceApplication(CandidateStage::Interview1);
    $this->service->advance($application, CandidateStage::FinalInterview);
    Interview::factory()->for($application)->create(['round_number' => 5, 'status' => $status]);

    $this->service->advance($application->fresh(), CandidateStage::Selected);
})->with([InterviewStatus::Cancelled, InterviewStatus::NoShow])->throws(DomainException::class, 'The Final round was chosen');

test('a round held before its stage was chosen is not asked for again', function (): void {
    $application = roundChoiceApplication(CandidateStage::Interview1, [1, 2]);

    $this->service->advance($application, CandidateStage::Interview2);

    expect($this->service->interviewFeedbackBlocker($application->fresh()))->toBeNull();
});

test('an extra round is added before the final one and does not count as the final', function (): void {
    $actor = Employee::factory()->create();
    $application = roundChoiceApplication(CandidateStage::Interview2, [1, 2]);

    $this->service->addInterviewRound($application, $actor, 'Meet the client');

    expect($application->fresh())
        ->current_stage->toBe(CandidateStage::Interview2)
        ->awaited_round->toBe(InterviewRoundNumber::Third)
        ->and($application->stageHistory()->sole())
        ->event->toBe(StageHistoryEvent::InterviewRoundAdded)
        ->remarks->toBe('Third round: Meet the client')
        ->changed_by->toBe($actor->id);
    expect(fn () => $this->service->advance($application->fresh(), CandidateStage::FinalInterview))
        ->toThrow(DomainException::class, 'The Third round was chosen');

    app(InterviewService::class)->complete(roundChoiceHold($application, 3), InterviewResult::Selected);
    expect($application->fresh()->current_stage)->toBe(CandidateStage::Interview2);

    $this->service->advance($application->fresh(), CandidateStage::FinalInterview);

    expect($this->service->interviewFeedbackBlocker($application->fresh()))->toContain('The Final round was chosen');
});

test('an extra round is offered only between the first and the final round', function (CandidateStage $stage, array $held, ?InterviewRoundNumber $offered): void {
    expect($this->service->extraRoundOnOffer(roundChoiceApplication($stage, $held)))->toBe($offered);
})->with([
    'the second round has a stage of its own' => [CandidateStage::Interview1, [1], null],
    'after the second round' => [CandidateStage::Interview2, [1, 2], InterviewRoundNumber::Third],
    'after the third round' => [CandidateStage::Interview2, [1, 2, 3], InterviewRoundNumber::Fourth],
    'no round left before the final' => [CandidateStage::Interview2, [1, 2, 3, 4], null],
    'at the final round' => [CandidateStage::FinalInterview, [1, 5], null],
    'before interviewing' => [CandidateStage::Shortlisted, [], null],
]);

test('an extra round is refused while a round waits for feedback or the application is closed', function (array $attributes, string $reason): void {
    $application = roundChoiceApplication(CandidateStage::Interview2, [1, 2], $attributes);
    Interview::factory()->for($application)->create(['round_number' => 3]);

    expect(fn () => $this->service->addInterviewRound($application))->toThrow(DomainException::class, $reason)
        ->and($application->fresh()->awaited_round)->toBeNull();
})->with([
    'waiting for feedback' => [[], 'has no feedback yet'],
    'rejected' => [['status' => ApplicationStatus::Rejected], 'not active'],
]);

test('completing the chosen round keeps the stage without recording a second entry into it', function (): void {
    $application = roundChoiceApplication(CandidateStage::Interview1);
    $this->service->advance($application, CandidateStage::Interview2);

    app(InterviewService::class)->complete(roundChoiceHold($application, 2), InterviewResult::Selected);

    expect($application->stageHistory()->sole()->new_stage)->toBe(CandidateStage::Interview2)
        ->and($application->fresh())
        ->current_stage->toBe(CandidateStage::Interview2)
        ->awaited_round->toBeNull();
});

test('an earlier round completed late does not move the candidate back', function (): void {
    $application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::Interview1]);
    $first = roundChoiceHold($application, 1);
    $this->service->advance($application, CandidateStage::FinalInterview);

    app(InterviewService::class)->complete($first, InterviewResult::Selected);

    expect($application->fresh())
        ->current_stage->toBe(CandidateStage::FinalInterview)
        ->awaited_round->toBe(InterviewRoundNumber::Final);
});

test('the next interview takes the number of the round that was chosen', function (): void {
    $application = roundChoiceApplication(CandidateStage::Interview1);
    $this->service->advance($application, CandidateStage::FinalInterview);

    $interview = app(InterviewService::class)->schedule($application->fresh(), [
        'interviewer_id' => Interviewer::factory()->create()->employee_id,
        'scheduled_at' => now()->addDay(),
        'mode' => 'phone',
    ]);

    expect($interview->round_number)->toBe(5);
});

test('"Select Candidate" does not pass a chosen round that was not held', function (): void {
    roundChoiceSignIn();
    $application = roundChoiceApplication(CandidateStage::Interview1, []);
    $first = Interview::factory()->for($application)->create(['round_number' => 1, 'status' => InterviewStatus::Completed, 'result' => InterviewResult::Selected]);
    Livewire::test(ApplicationWorkspace::class, ['applicationId' => $application->id])->assertActionVisible('selectCandidate');

    $this->service->advance($application, CandidateStage::Interview2);

    Livewire::test(ApplicationWorkspace::class, ['applicationId' => $application->id])->assertActionHidden('selectCandidate');
    Livewire::test(ListInterviews::class)->assertActionHidden(TestAction::make('selectCandidate')->table($first));
    expect(fn () => app(InterviewService::class)->selectCandidate($first->fresh()))->toThrow(DomainException::class, 'The Second round was chosen')
        ->and($application->fresh()->current_stage)->toBe(CandidateStage::Interview2);
});

test('a configured pipeline offers its own rounds as a choice and holds the candidate for the one chosen', function (): void {
    $technical = RecruitmentStage::factory()->milestone(CandidateStage::Interview1)->create();
    $manager = RecruitmentStage::factory()->milestone(CandidateStage::Interview2)->create();
    $director = RecruitmentStage::factory()->milestone(CandidateStage::Interview2)->create();
    $select = RecruitmentStage::factory()->milestone(CandidateStage::Selected)->create();
    $application = roundChoiceOnPipeline([$technical, $manager, $director, $select]);

    expect($this->service->allowedNextStages($application)->pluck('code')->all())->toBe([$manager->code, $director->code, $select->code]);

    $this->service->moveToStage($application, roundChoiceStage($application, $manager));
    roundChoiceHold($application, 2);
    $this->service->moveToStage($application->fresh(), roundChoiceStage($application, $director));

    expect($application->fresh()->awaited_round)->toBe(InterviewRoundNumber::Third)
        ->and(fn () => $this->service->moveToStage($application->fresh(), roundChoiceStage($application, $select)))
        ->toThrow(DomainException::class, 'The Third round was chosen');
});

test('a round marked as required in the pipeline cannot be left out', function (): void {
    $first = RecruitmentStage::factory()->milestone(CandidateStage::Interview1)->create();
    $final = RecruitmentStage::factory()->milestone(CandidateStage::FinalInterview)->required()->create();
    $select = RecruitmentStage::factory()->milestone(CandidateStage::Selected)->create();

    expect($this->service->allowedNextStages(roundChoiceOnPipeline([$first, $final, $select]))->pluck('code')->all())->toBe([$final->code]);
});

test('a pipeline without a second interview stage offers an extra round, held at the same stage', function (): void {
    $first = RecruitmentStage::factory()->milestone(CandidateStage::Interview1)->create();
    $select = RecruitmentStage::factory()->milestone(CandidateStage::Selected)->create();
    $application = roundChoiceOnPipeline([$first, $select]);

    $this->service->addInterviewRound($application);
    app(InterviewService::class)->complete(roundChoiceHold($application, 2), InterviewResult::Selected);

    expect($application->fresh())
        ->current_stage->toBe(CandidateStage::Interview1)
        ->awaited_round->toBeNull()
        ->pipeline_stage_id->toBe(roundChoiceStage($application, $first)->id);
});

test('the move dialog asks what comes next and leads to scheduling the chosen round', function (): void {
    roundChoiceSignIn();
    $application = roundChoiceApplication(CandidateStage::Interview1);
    $card = fn () => Livewire::test(ApplicationWorkspace::class, ['applicationId' => $application->id]);

    $card()->mountAction('advanceStage')
        ->assertMountedActionModalSee(['Choose below what comes next.', 'What comes next?', 'Interview 2', 'Final Interview', 'Selected', 'No further interview round is needed.'])
        ->callMountedAction()
        ->assertHasActionErrors(['stage' => 'required']);

    $card()->callAction('advanceStage', ['stage' => CandidateStage::FinalInterview->value])->assertHasNoErrors();
    expect($application->fresh()->current_stage)->toBe(CandidateStage::FinalInterview);

    $card()->mountAction('advanceStage')
        ->assertMountedActionModalSee(['The Final round was chosen', 'Schedule interview'])
        ->assertMountedActionModalDontSee('Save and move');
    $card()->mountAction('scheduleInterview')->assertSchemaStateSet(['round_number' => 5]);
});

test('the move dialog adds an extra round, with and without a configured pipeline', function (bool $configured): void {
    roundChoiceSignIn();
    $requisition = RecruitmentRequisition::factory()->create();

    if ($configured) {
        $pipelines = app(PipelineTemplateService::class);
        $pipelines->applyToRequisition($requisition, $pipelines->ensureDefaultTemplate());
    }

    $application = roundChoiceApplication(CandidateStage::Interview2, [1, 2], ['requisition_id' => $requisition->id]);

    Livewire::test(ApplicationWorkspace::class, ['applicationId' => $application->id])
        ->mountAction('advanceStage')
        ->assertMountedActionModalSee(['Choose below what comes next.', 'Another interview round (Third)'])
        ->setActionData([$configured ? 'pipeline_stage_id' : 'stage' => CandidateApplicationsTable::EXTRA_ROUND])
        ->callMountedAction()
        ->assertHasNoErrors()
        ->assertNotified('Interview round added');

    expect($application->fresh())
        ->awaited_round->toBe(InterviewRoundNumber::Third)
        ->current_stage->toBe(CandidateStage::Interview2);
})->with(['standard stages' => false, 'configured pipeline' => true]);

test('the interviews list books the chosen round next', function (): void {
    roundChoiceSignIn();
    $application = roundChoiceApplication(CandidateStage::Interview1, []);
    $first = Interview::factory()->for($application)->create(['round_number' => 1, 'status' => InterviewStatus::Completed]);
    $this->service->advance($application, CandidateStage::FinalInterview);

    Livewire::test(ListInterviews::class)
        ->mountAction(TestAction::make('scheduleNextRound')->table($first))
        ->assertSchemaStateSet(['round_number' => 5]);
});

test('the journey shows a round that was left out as not held', function (bool $configured): void {
    $requisition = RecruitmentRequisition::factory()->create();

    if ($configured) {
        $pipelines = app(PipelineTemplateService::class);
        $pipelines->applyToRequisition($requisition, $pipelines->ensureDefaultTemplate());
    }

    $application = roundChoiceApplication(CandidateStage::InterviewScheduled, [1], ['requisition_id' => $requisition->id]);

    foreach ([CandidateStage::Interview1, CandidateStage::FinalInterview] as $stage) {
        $this->service->advance($application, $stage);
    }

    roundChoiceHold($application, 5);
    $this->service->advance($application->fresh(), CandidateStage::Selected);

    expect(array_column(CandidateApplicationsTable::stageJourney($application->fresh()), 'state', 'label'))->toMatchArray([
        'Interview 1' => 'done',
        'Interview 2' => 'skipped',
        'Final Interview' => 'done',
        'Selected' => 'current',
        'Offer Initiated' => 'next',
        'Offer Released' => 'upcoming',
    ]);
})->with(['standard stages' => false, 'configured pipeline' => true]);

describe('the rounds are booked in turn, and the final may follow any of them (owner, 2026-12-22)', function (): void {
    /**
     * @return array<string, mixed>
     */
    function roundOrderBooking(int $round): array
    {
        return ['round_number' => $round, 'interviewer_id' => Interviewer::factory()->create()->employee_id, 'scheduled_at' => now()->addDay(), 'mode' => 'phone'];
    }

    test('the next round in turn and the final are offered, and any earlier round again', function (array $held, array $offered): void {
        $application = roundChoiceApplication(CandidateStage::Interview1, $held);

        expect($this->service->roundsOnOffer($application))->toBe($offered);
    })->with([
        'no round yet' => [[], [InterviewRoundNumber::First]],
        'after the first' => [[1], [InterviewRoundNumber::First, InterviewRoundNumber::Second, InterviewRoundNumber::Final]],
        'after the second' => [[1, 2], [InterviewRoundNumber::First, InterviewRoundNumber::Second, InterviewRoundNumber::Third, InterviewRoundNumber::Final]],
        'after the fourth' => [[1, 2, 3, 4], InterviewRoundNumber::cases()],
        'after the final' => [[1, 5], [InterviewRoundNumber::First, InterviewRoundNumber::Second, InterviewRoundNumber::Final]],
    ]);

    test('a round that was cancelled or missed does not count as held', function (InterviewStatus $status): void {
        $application = roundChoiceApplication(CandidateStage::Interview1);
        Interview::factory()->for($application)->create(['round_number' => 2, 'status' => $status]);

        expect($this->service->roundsOnOffer($application))->toBe([InterviewRoundNumber::First, InterviewRoundNumber::Second, InterviewRoundNumber::Final]);
    })->with([InterviewStatus::Cancelled, InterviewStatus::NoShow]);

    test('the final round is booked after the first, the second or the third round', function (array $held): void {
        $application = roundChoiceApplication(CandidateStage::Interview1, $held);

        $interview = app(InterviewService::class)->schedule($application, roundOrderBooking(5));

        expect($interview->round_number)->toBe(5);
    })->with([
        'after the first' => [[1]],
        'after the second' => [[1, 2]],
        'after the third' => [[1, 2, 3]],
    ]);

    test('a round is not jumped over, and nothing comes before the first', function (array $held, int $round, string $reason): void {
        informationFormsReceived();
        $application = roundChoiceApplication(CandidateStage::Interview1, $held);

        expect(fn () => app(InterviewService::class)->schedule($application, roundOrderBooking($round)))
            ->toThrow(DomainException::class, $reason)
            ->and($application->interviews()->count())->toBe(count($held));
    })->with([
        'the fourth after the first' => [[1], 4, 'The Fourth round cannot be booked yet: the rounds are held in turn, and the Final round can follow any of them. Choose the First, Second or Final round.'],
        'the third after the first' => [[1], 3, 'The Third round cannot be booked yet'],
        'the final as the first interview' => [[], 5, 'A candidate\'s first interview is the First round. The Final round can follow it.'],
        'a round that does not exist' => [[1], 6, 'There is no interview round 6.'],
    ]);

    test('without a round given, the next one in turn is booked, past a cancelled interview', function (): void {
        $application = roundChoiceApplication(CandidateStage::Interview1, [1, 2]);
        Interview::factory()->for($application)->create(['round_number' => 3, 'status' => InterviewStatus::Cancelled]);

        $interview = app(InterviewService::class)->schedule($application, [...roundOrderBooking(3), 'round_number' => null]);

        expect($interview->round_number)->toBe(3);
    });

    test('"Schedule Next Round" offers only the rounds that may come next', function (): void {
        roundChoiceSignIn();
        $application = roundChoiceApplication(CandidateStage::Interview1, []);
        $first = Interview::factory()->for($application)->create(['round_number' => 1, 'status' => InterviewStatus::Completed]);

        Livewire::test(ListInterviews::class)
            ->mountAction(TestAction::make('scheduleNextRound')->table($first))
            ->assertFormFieldExists('round_number', fn (Select $field): bool => $field->getOptions() === [1 => 'First', 2 => 'Second', 5 => 'Final']);
    });

    test('the new interview page offers the rounds of the application picked', function (): void {
        roundChoiceSignIn();
        $application = roundChoiceApplication(CandidateStage::Interview1, [1, 2], ['status' => ApplicationStatus::Active]);

        Livewire::test(CreateInterview::class)
            ->fillForm(['candidate_application_id' => $application->id])
            ->assertFormFieldExists('round_number', fn (Select $field): bool => array_keys($field->getOptions()) === [1, 2, 3, 5]);
    });
});
