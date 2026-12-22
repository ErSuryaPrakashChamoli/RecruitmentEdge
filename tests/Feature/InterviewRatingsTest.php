<?php

use App\Enums\CandidateStage;
use App\Enums\InterviewResult;
use App\Enums\InterviewRoundNumber;
use App\Enums\InterviewStatus;
use App\Enums\StageHistoryEvent;
use App\Filament\Resources\CandidateApplications\Pages\ViewCandidateApplication;
use App\Filament\Resources\Interviews\Pages\ListInterviews;
use App\Livewire\ApplicationWorkspace;
use App\Models\AuditLog;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\Interview;
use App\Models\Interviewer;
use App\Models\InterviewFeedback;
use App\Models\InterviewScorecard;
use App\Models\RecruitmentRejectionReason;
use App\Models\RecruitmentRequisition;
use App\Models\RecruitmentStage;
use App\Models\User;
use App\Services\InterviewFeedbackService;
use App\Services\InterviewRatings\InterviewRatingService;
use App\Services\InterviewRatings\InterviewRatingSummary;
use App\Services\InterviewRatings\InterviewScorecardService;
use App\Services\InterviewSchedulingService;
use App\Services\InterviewService;
use App\Services\PipelineTemplateService;
use App\Services\RecruitmentSettingService;
use App\Services\StageTransitionService;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Select;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

/**
 * Interview ratings: factors by weightage make a round's rating, rounds by weightage make the final rating, and below
 * the pass mark a candidate cannot go ahead.
 */
beforeEach(function (): void {
    informationFormsReceived();
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('chro');
    actingAs($this->admin);

    $this->hrRound = InterviewScorecard::factory()->rating(['Communication' => 60, 'Attitude' => 40])->create(['name' => 'HR Round', 'weight' => 30]);
    $this->managerRound = InterviewScorecard::factory()->rating(['Job Knowledge' => 100])->create(['name' => 'Hiring Manager Round', 'weight' => 70]);
    $this->application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::InterviewScheduled]);
});

function interviewRatingPassMark(int $percent): void
{
    app(RecruitmentSettingService::class)->update(test()->admin, ['interview_pass_percent' => $percent], 'Agreed with the hiring team');
}

/**
 * An interview of the test's application, rated with $ratings (factor key => 1–5).
 *
 * @param  array<string, int>  $ratings
 * @param  array<string, mixed>  $attributes
 */
function ratedInterview(InterviewScorecard $scorecard, array $ratings, array $attributes = []): Interview
{
    $interview = Interview::factory()->create(['candidate_application_id' => test()->application->id, 'interviewer_id' => test()->admin->employee_id, 'scorecard_id' => $scorecard->id, ...$attributes]);
    app(InterviewFeedbackService::class)->submit($interview, ['recommendation' => 'recommend', 'feedback' => 'Notes', 'ratings' => $ratings], test()->admin);

    return $interview->fresh();
}

function interviewRatingSummary(): InterviewRatingSummary
{
    return app(InterviewRatingService::class)->summary(test()->application->fresh());
}

test('a round rating is each factor out of 5 by its weightage', function (array $ratings, float $percent): void {
    expect(ratedInterview($this->hrRound, $ratings)->ratingPercent())->toBe($percent);
})->with([
    'all excellent' => [['communication' => 5, 'attitude' => 5], 100.0],
    'the heavier factor counts more' => [['communication' => 5, 'attitude' => 1], 68.0],
    'the lighter factor counts less' => [['communication' => 1, 'attitude' => 5], 52.0],
    'all poor' => [['communication' => 1, 'attitude' => 1], 20.0],
]);

test('the final rating adds up the rounds by their weightage', function (): void {
    ratedInterview($this->hrRound, ['communication' => 5, 'attitude' => 5], ['round_number' => 1]);

    expect(interviewRatingSummary()->percent())->toBe(100.0);

    ratedInterview($this->managerRound, ['job_knowledge' => 3], ['round_number' => 2]);

    // 100% × 30 + 60% × 70
    expect(interviewRatingSummary()->percent())->toBe(72.0)
        ->and(interviewRatingSummary()->rounds->map->points()->all())->toBe([30.0, 42.0]);
});

test('a round held again replaces its earlier attempt, and a round that did not take place does not count', function (): void {
    ratedInterview($this->managerRound, ['job_knowledge' => 1], ['round_number' => 1]);
    ratedInterview($this->managerRound, ['job_knowledge' => 4], ['round_number' => 1]);
    $cancelled = ratedInterview($this->managerRound, ['job_knowledge' => 1], ['round_number' => 2]);
    lifecycleFixture(fn () => $cancelled->forceFill(['status' => InterviewStatus::Cancelled])->save());

    expect(interviewRatingSummary()->percent())->toBe(80.0);
});

test('every factor must be rated', function (): void {
    ratedInterview($this->hrRound, ['communication' => 4]);
})->throws(DomainException::class, 'Still missing: Attitude');

test('a round without a round type is rated on the default one', function (): void {
    InterviewScorecard::factory()->rating(['Presence' => 100])->default()->create(['name' => 'General']);
    $interview = Interview::factory()->create(['candidate_application_id' => $this->application->id]);

    expect($interview->ratingScorecard()->name)->toBe('General');
});

test('changing a round type leaves ratings already given as they were, also when they are corrected', function (): void {
    $interview = ratedInterview($this->hrRound, ['communication' => 5, 'attitude' => 1]);

    app(InterviewScorecardService::class)->update($this->admin, $this->hrRound, [
        'name' => 'HR Round', 'weight' => 90, 'factors' => [['name' => 'Salary Fit', 'weight' => 100]],
    ]);
    $correction = app(InterviewFeedbackService::class)->correct($interview->feedback->sole(), [
        'recommendation' => 'recommend', 'feedback' => 'Notes', 'ratings' => ['communication' => 5, 'attitude' => 2],
    ], 'Typing mistake', $this->admin);

    expect($interview->fresh()->ratingPercent())->toBe(76.0)
        ->and($correction->ratingsSummary())->toBe('Communication 5/5 · Attitude 2/5')
        ->and(interviewRatingSummary()->rounds->sole()->weight)->toBe(30);
});

test('without a pass mark a low rating stops nobody', function (): void {
    $interview = ratedInterview($this->managerRound, ['job_knowledge' => 1]);

    app(InterviewService::class)->complete($interview, InterviewResult::Selected);
    app(InterviewService::class)->selectCandidate($interview->fresh());

    expect($this->application->fresh()->current_stage)->toBe(CandidateStage::Selected);
});

describe('with a pass mark of 60%', function (): void {
    beforeEach(fn () => interviewRatingPassMark(60));

    test('a round rated below it cannot be completed as Selected, but can be rejected or put on hold', function (InterviewResult $other): void {
        $interview = ratedInterview($this->hrRound, ['communication' => 3, 'attitude' => 2]);

        expect(fn () => app(InterviewService::class)->complete($interview, InterviewResult::Selected))->toThrow(DomainException::class, 'The interview rating so far is 52%; at least 60% is needed')
            ->and($interview->fresh()->status)->toBe(InterviewStatus::Scheduled);

        app(InterviewService::class)->complete($interview->fresh(), $other, null, RecruitmentRejectionReason::factory()->create());

        expect($interview->fresh()->result)->toBe($other);
    })->with([InterviewResult::OnHold, InterviewResult::Rejected]);

    test('a rating of exactly the pass mark goes ahead', function (): void {
        $interview = ratedInterview($this->managerRound, ['job_knowledge' => 3]);

        app(InterviewService::class)->complete($interview, InterviewResult::Selected);
        app(InterviewService::class)->selectCandidate($interview->fresh());

        expect($this->application->fresh()->current_stage)->toBe(CandidateStage::Selected);
    });

    test('below it every way ahead is closed', function (Closure $goAhead): void {
        $interview = ratedInterview($this->managerRound, ['job_knowledge' => 2], ['round_number' => 1]);
        app(InterviewService::class)->complete($interview, InterviewResult::OnHold);

        expect(fn () => $goAhead->call($this, $this->application->fresh()))->toThrow(DomainException::class, 'The interview rating so far is 40%')
            ->and($this->application->fresh()->current_stage)->toBe(CandidateStage::Interview1)
            ->and($this->application->interviews()->count())->toBe(1);
    })->with([
        'scheduling the next round' => [fn (CandidateApplication $application) => app(InterviewService::class)->schedule($application, ['round_number' => 2, 'interviewer_id' => Interviewer::factory()->create()->employee_id, 'scheduled_at' => now()->addDay(), 'mode' => 'phone'])],
        'inviting the candidate to book the next round' => [fn (CandidateApplication $application) => app(InterviewSchedulingService::class)->invite($application)],
        'the next stage' => [fn (CandidateApplication $application) => app(StageTransitionService::class)->advance($application, CandidateStage::Interview2)],
        'leaving the further rounds out' => [fn (CandidateApplication $application) => app(StageTransitionService::class)->advance($application, CandidateStage::Selected)],
        'selection' => [fn (CandidateApplication $application) => app(StageTransitionService::class)->transitionTo($application, CandidateStage::Selected)],
    ]);

    test('below it no extra round can be added', function (): void {
        $this->application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::Interview2]);
        ratedInterview($this->managerRound, ['job_knowledge' => 2], ['round_number' => 2]);

        expect(fn () => app(StageTransitionService::class)->addInterviewRound($this->application->fresh()))->toThrow(DomainException::class, 'The interview rating so far is 40%')
            ->and($this->application->fresh()->awaited_round)->toBeNull();
    });

    test('the round chosen for the candidate is measured against the rounds before it', function (): void {
        $this->application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::Interview2, 'awaited_round' => InterviewRoundNumber::Second]);
        ratedInterview($this->managerRound, ['job_knowledge' => 4], ['round_number' => 1]);
        $cancelled = ratedInterview($this->managerRound, ['job_knowledge' => 1], ['round_number' => 2]);
        lifecycleFixture(fn () => $cancelled->forceFill(['status' => InterviewStatus::Cancelled])->save());

        $interview = app(InterviewService::class)->schedule($this->application->fresh(), ['interviewer_id' => Interviewer::factory()->create()->employee_id, 'scheduled_at' => now()->addDay(), 'mode' => 'phone']);

        expect($interview->round_number)->toBe(2);
    });

    test('the move dialog explains the rating and offers neither a stage nor an override', function (): void {
        $pipelines = app(PipelineTemplateService::class);
        $requisition = RecruitmentRequisition::factory()->create();
        $pipelines->applyToRequisition($requisition, $pipelines->ensureDefaultTemplate());
        $this->application = CandidateApplication::factory()->create(['requisition_id' => $requisition->id, 'current_stage' => CandidateStage::Interview1]);
        ratedInterview($this->managerRound, ['job_knowledge' => 2], ['round_number' => 1]);
        $dialog = fn () => Livewire::test(ViewCandidateApplication::class, ['record' => $this->application->getRouteKey()])->mountAction('advanceStage');

        $dialog()->assertMountedActionModalSee(['The interview rating so far is 40%; at least 60% is needed to go ahead.', 'the interview rating is high enough'])
            ->assertMountedActionModalDontSee(['Override', 'Save and move']);

        // A round held again but not rated yet: the feedback is asked for first, still without an override that would be refused.
        Interview::factory()->create(['candidate_application_id' => $this->application->id, 'round_number' => 1]);

        $dialog()->assertMountedActionModalSee('has no feedback yet')->assertMountedActionModalDontSee(['Override', 'Save and move']);
    });

    test('the round that was rated too low can be held again', function (): void {
        $interview = ratedInterview($this->managerRound, ['job_knowledge' => 2], ['round_number' => 1]);
        app(InterviewService::class)->complete($interview, InterviewResult::OnHold);

        app(InterviewService::class)->schedule($this->application->fresh(), ['round_number' => 1, 'interviewer_id' => Interviewer::factory()->create()->employee_id, 'scheduled_at' => now()->addDay(), 'mode' => 'phone']);

        expect($this->application->interviews()->count())->toBe(2);
    });

    test('a corrected rating opens the way again', function (): void {
        $interview = ratedInterview($this->managerRound, ['job_knowledge' => 2]);
        app(InterviewService::class)->complete($interview, InterviewResult::OnHold);
        app(InterviewFeedbackService::class)->correct($interview->fresh()->feedback->sole(), ['recommendation' => 'recommend', 'feedback' => 'Notes', 'ratings' => ['job_knowledge' => 4]], 'Meant 4', $this->admin);

        app(StageTransitionService::class)->transitionTo($this->application->fresh(), CandidateStage::Selected);

        expect($this->application->fresh()->current_stage)->toBe(CandidateStage::Selected);
    });

    test('nobody is selected without a rated round', function (): void {
        app(StageTransitionService::class)->transitionTo($this->application, CandidateStage::Selected);
    })->throws(DomainException::class, 'No interview round has been rated yet');

    test('a pipeline override alone does not get past the rating', function (): void {
        $interviewing = RecruitmentStage::factory()->milestone(CandidateStage::Interview1)->create();
        $selected = RecruitmentStage::factory()->milestone(CandidateStage::Selected)->create();
        $requisition = RecruitmentRequisition::factory()->create();
        $pipelines = app(PipelineTemplateService::class);
        $pipelines->applyToRequisition($requisition, $pipelines->create(['name' => 'Two steps'], [['recruitment_stage_id' => $interviewing->id], ['recruitment_stage_id' => $selected->id]]));
        [$first, $last] = $requisition->pipelineStages()->get()->all();
        $this->application = CandidateApplication::factory()->create(['requisition_id' => $requisition->id, 'current_stage' => CandidateStage::Interview1]);
        $this->application->forceFill(['pipeline_stage_id' => $first->id])->save();
        ratedInterview($this->managerRound, ['job_knowledge' => 2]);

        expect(fn () => app(StageTransitionService::class)->moveToStage($this->application->fresh(), $last, $this->admin->employee, 'Fast track', override: true))
            ->toThrow(DomainException::class, 'The interview rating so far is 40%');
    });

    describe('and the permission of an authorised person', function (): void {
        beforeEach(function (): void {
            $this->low = ratedInterview($this->managerRound, ['job_knowledge' => 2], ['round_number' => 1]);
            app(InterviewService::class)->complete($this->low, InterviewResult::OnHold);
        });

        test('a low-rated candidate goes ahead on every path', function (Closure $goAhead): void {
            app(StageTransitionService::class)->allowLowRating($this->application->fresh(), $this->admin->employee, 'Strong references');

            $goAhead->call($this, $this->application->fresh());

            expect($this->application->fresh()->current_stage !== CandidateStage::Interview1 || $this->application->interviews()->count() === 2)->toBeTrue();
        })->with([
            'scheduling the next round' => [fn (CandidateApplication $application) => app(InterviewService::class)->schedule($application, ['interviewer_id' => Interviewer::factory()->create()->employee_id, 'scheduled_at' => now()->addDay(), 'mode' => 'phone'])],
            'the next stage' => [fn (CandidateApplication $application) => app(StageTransitionService::class)->advance($application, CandidateStage::Interview2)],
            'selection' => [fn (CandidateApplication $application) => app(InterviewService::class)->selectCandidate($this->low->fresh())],
        ]);

        test('it is recorded with its reason and is not a stage move', function (): void {
            app(StageTransitionService::class)->allowLowRating($this->application->fresh(), $this->admin->employee, ' Strong references ');

            $entry = $this->application->stageHistory()->where('event', StageHistoryEvent::LowRatingAllowed)->sole();
            expect($entry)->remarks->toBe('Strong references')->is_override->toBeTrue()->changed_by->toBe($this->admin->employee_id)
                ->and($entry->isMilestoneEntry())->toBeFalse()
                ->and($this->application->fresh()->current_stage)->toBe(CandidateStage::Interview1)
                ->and(AuditLog::query()->where('action', 'low_rating_allowed')->sole())->reason->toBe('Strong references')
                ->and(AuditLog::query()->where('action', 'low_rating_allowed')->sole()->getAttribute('changes'))->toMatchArray(['rating_percent' => 40, 'pass_percent' => 60])
                ->and(interviewRatingSummary()->permissionNote())->toContain($this->admin->employee->fullName(), 'Strong references');
        });

        test('it is dated by the client\'s calendar', function (): void {
            $this->travelTo(CarbonImmutable::parse(now()->addDay()->toDateString().' 19:00', 'UTC'));
            app(StageTransitionService::class)->allowLowRating($this->application->fresh(), $this->admin->employee, 'Strong references');

            // Half past midnight in India, the next day.
            expect(interviewRatingSummary()->permissionNote())->toContain(now()->addDay()->format('d M Y'));
        });

        test('it covers only the ratings given before it', function (): void {
            app(StageTransitionService::class)->allowLowRating($this->application->fresh(), $this->admin->employee, 'Strong references');
            $this->travel(1)->minutes();
            ratedInterview($this->managerRound, ['job_knowledge' => 3], ['round_number' => 2]);

            expect(app(InterviewRatingService::class)->stageBlocker($this->application->fresh(), CandidateStage::Selected))->toContain('The interview rating so far is 50%');
        });

        test('it is refused', function (Closure $arrange, string $reason, string $message): void {
            $actor = $arrange->call($this);

            expect(fn () => app(StageTransitionService::class)->allowLowRating($this->application->fresh(), $actor, $reason))->toThrow(DomainException::class, $message)
                ->and($this->application->stageHistory()->where('event', StageHistoryEvent::LowRatingAllowed)->count())->toBe(0);
        })->with([
            'from someone without override permission' => [fn () => User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('recruiter')->employee, 'Please', 'You are not allowed'],
            'from nobody' => [fn () => null, 'Please', 'You are not allowed'],
            'without a reason' => [fn () => $this->admin->employee, '  ', 'A reason is required'],
            'when no rating holds the candidate back' => [function () {
                interviewRatingPassMark(40);

                return $this->admin->employee;
            }, 'Just in case', 'does not need permission'],
        ]);

        test('an authorised person is led to it from the move dialog and gives it on the candidate page', function (): void {
            $card = fn () => Livewire::test(ApplicationWorkspace::class, ['applicationId' => $this->application->id]);

            $card()->mountAction('advanceStage')->assertMountedActionModalSee(['The interview rating so far is 40%', 'Allow to go ahead'])->assertMountedActionModalDontSee(['An authorised person', 'Save and move']);
            $card()->callAction('allowLowRating', ['reason' => ''])->assertHasActionErrors(['reason' => 'required']);
            $card()->callAction('allowLowRating', ['reason' => 'Strong references'])->assertHasNoErrors()->assertSee(['Strong references', 'See all rounds'])->assertActionHidden('allowLowRating');
            $card()->mountAction('advanceStage')->assertMountedActionModalSee('Save and move')->assertMountedActionModalDontSee('The interview rating so far');
        });

        test('a recruiter is told who can give it and cannot do so', function (): void {
            actingAs(User::factory()->create(['employee_id' => $this->application->recruiter_id])->assignRole('recruiter'));

            Livewire::test(ApplicationWorkspace::class, ['applicationId' => $this->application->id])
                ->assertActionHidden('allowLowRating')
                ->mountAction('advanceStage')
                ->assertMountedActionModalSee('An authorised person (override permission) can let the candidate go ahead, with a written reason.')
                ->assertMountedActionModalDontSee(['Allow to go ahead', 'Save and move']);
        });
    });

    test('someone already selected is not held back by a pass mark set later', function (): void {
        interviewRatingPassMark(0);
        ratedInterview($this->managerRound, ['job_knowledge' => 2]);
        app(StageTransitionService::class)->transitionTo($this->application->fresh(), CandidateStage::Selected);
        interviewRatingPassMark(60);

        app(StageTransitionService::class)->transitionTo($this->application->fresh(), CandidateStage::OfferInitiated);

        expect($this->application->fresh()->current_stage)->toBe(CandidateStage::OfferInitiated);
    });

    test('the complete form explains the rating and does not offer Selected', function (): void {
        $interview = ratedInterview($this->managerRound, ['job_knowledge' => 2]);

        Livewire::test(ListInterviews::class)
            ->mountAction(TestAction::make('complete')->table($interview))
            ->assertMountedActionModalSee('The interview rating so far is 40%; at least 60% is needed to go ahead.')
            ->assertFormFieldExists('result', fn (Select $field): bool => $field->isOptionDisabled(InterviewResult::Selected->value, 'Selected')
                && ! $field->isOptionDisabled(InterviewResult::Rejected->value, 'Rejected'));
    });

    test('selecting from the interviews list explains the rating instead of selecting', function (): void {
        $interview = ratedInterview($this->managerRound, ['job_knowledge' => 2]);
        lifecycleFixture(fn () => $interview->forceFill(['status' => InterviewStatus::Completed, 'result' => InterviewResult::Selected])->save());

        Livewire::test(ListInterviews::class)
            ->filterTable('rounds', 'all')
            ->mountAction(TestAction::make('selectCandidate')->table($interview))
            ->assertMountedActionModalSee('The interview rating so far is 40%; at least 60% is needed to go ahead.')
            ->callMountedAction();

        expect($this->application->fresh()->current_stage)->toBe(CandidateStage::InterviewScheduled);
    });
});

test('a round\'s own minimum holds although the other rounds lift the final rating', function (): void {
    $this->hrRound->update(['pass_percent' => 50]);
    ratedInterview($this->hrRound, ['communication' => 2, 'attitude' => 2], ['round_number' => 1]);
    ratedInterview($this->managerRound, ['job_knowledge' => 5], ['round_number' => 2]);

    expect(interviewRatingSummary()->percent())->toBe(82.0)
        ->and(app(InterviewRatingService::class)->stageBlocker($this->application->fresh(), CandidateStage::Selected))->toBe('First round (HR Round) was rated 40%; it needs at least 50%.');
});

test('the feedback form asks for the factors of the interview\'s round type and works the rating out', function (): void {
    $interview = Interview::factory()->create(['candidate_application_id' => $this->application->id, 'interviewer_id' => $this->admin->employee_id, 'scorecard_id' => $this->hrRound->id]);

    Livewire::test(ListInterviews::class)
        ->mountAction(TestAction::make('addFeedback')->table($interview))
        ->assertFormFieldExists('ratings.communication')
        ->assertFormFieldExists('ratings.attitude')
        ->assertFormFieldDoesNotExist('ratings.technical')
        ->assertFormFieldDoesNotExist('score')
        ->fillForm(['ratings' => ['communication' => 4, 'attitude' => 3], 'recommendation' => 'recommend', 'feedback' => 'Notes'])
        ->assertMountedActionModalSee('Round rating: 72%.')
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect(InterviewFeedback::query()->sole())
        ->score_percent->toEqual(72)
        ->score->toEqual(7.2)
        ->scorecard_id->toBe($this->hrRound->id);
});

test('the ratings review shows every round, its factors and how they add up', function (): void {
    interviewRatingPassMark(75);
    ratedInterview($this->hrRound, ['communication' => 5, 'attitude' => 5], ['round_number' => 1]);
    $second = ratedInterview($this->managerRound, ['job_knowledge' => 3], ['round_number' => 2]);
    $expected = ['Final rating so far', '72%', 'Cannot go ahead', 'First round (HR Round)', 'Second round (Hiring Manager Round)', 'Communication', 'Attitude', 'Job Knowledge', '3 – Average'];

    $this->get(ViewCandidateApplication::getUrl(['record' => $this->application]))->assertSuccessful()->assertSee($expected);

    Livewire::test(ListInterviews::class)
        ->filterTable('rounds', 'all')
        ->mountAction(TestAction::make('viewRatings')->table($second))
        ->assertMountedActionModalSee($expected);
});

test('the interviews list shows the round type and the rating given', function (): void {
    $rated = ratedInterview($this->hrRound, ['communication' => 4, 'attitude' => 3]);
    $unrated = Interview::factory()->create(['scorecard_id' => $this->managerRound->id]);

    Livewire::test(ListInterviews::class)
        ->assertTableColumnHasDescription('round_number', 'HR Round', $rated)
        ->assertTableColumnHasDescription('status', 'Rated 72%', $rated)
        ->assertTableColumnHasDescription('status', null, $unrated);
});

test('ratings are offered for review only once there are some', function (): void {
    $interview = Interview::factory()->create(['candidate_application_id' => $this->application->id]);

    Livewire::test(ListInterviews::class)->assertActionHidden(TestAction::make('viewRatings')->table($interview));
});
