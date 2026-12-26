<?php

use App\Enums\ApplicationStatus;
use App\Enums\CandidateStage;
use App\Enums\InterviewStatus;
use App\Enums\OfferStatus;
use App\Filament\Resources\CandidateApplications\Pages\ListCandidateApplications;
use App\Filament\Resources\CandidateApplications\Tables\CandidateApplicationsTable;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\Interview;
use App\Models\Offer;
use App\Models\RecruitmentRejectionReason;
use App\Models\RecruitmentRequisition;
use App\Models\RecruitmentStage;
use App\Models\RequisitionPipelineStage;
use App\Models\User;
use App\Services\OfferService;
use App\Services\PipelineTemplateService;
use App\Services\StageTransitionService;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    $this->manager = Employee::factory()->create();
    $this->user = User::factory()->create(['employee_id' => $this->manager->id])->assignRole('chro');
    $this->transitions = app(StageTransitionService::class);
});

function offerStageApplication(CandidateStage $stage, ?OfferStatus $offer = null): CandidateApplication
{
    $application = CandidateApplication::factory()->create(['current_stage' => $stage]);

    if ($offer !== null) {
        Offer::factory()->create(['candidate_application_id' => $application->id, 'status' => $offer]);
    }

    return $application;
}

/**
 * An application at the first of these stages, on a requisition whose pipeline is exactly them.
 *
 * @param  array<int, RecruitmentStage>  $stages
 */
function offerStagePipelineApplication(array $stages): CandidateApplication
{
    $requisition = RecruitmentRequisition::factory()->create();
    $template = app(PipelineTemplateService::class)->create(['name' => 'Offer stages'], array_map(fn (RecruitmentStage $stage): array => ['recruitment_stage_id' => $stage->id], $stages));
    app(PipelineTemplateService::class)->applyToRequisition($requisition, $template);

    return CandidateApplication::factory()->create(['requisition_id' => $requisition->id, 'current_stage' => $stages[0]->milestone])->fresh();
}

function offerStageOn(CandidateApplication $application, RecruitmentStage $stage): RequisitionPipelineStage
{
    return RequisitionPipelineStage::query()->where('requisition_id', $application->requisition_id)->where('code', $stage->code)->current()->sole();
}

test('nobody sets an offer stage by hand', function (CandidateStage $at, CandidateStage $next, ?OfferStatus $offer, string $says): void {
    $application = offerStageApplication($at, $offer);

    expect($this->transitions->offerStageBlocker($application))->toContain($says)
        ->and(fn () => $this->transitions->advance($application, $next, $this->manager))->toThrow(DomainException::class, $says)
        ->and($application->fresh()->current_stage)->toBe($at);
})->with([
    'no offer yet' => [CandidateStage::Selected, CandidateStage::OfferInitiated, null, 'Raise the offer'],
    'draft offer' => [CandidateStage::Selected, CandidateStage::OfferInitiated, OfferStatus::Draft, 'still a draft'],
    'initiated offer' => [CandidateStage::OfferInitiated, CandidateStage::OfferReleased, OfferStatus::Initiated, 'not released yet'],
    'candidate has not answered' => [CandidateStage::OfferReleased, CandidateStage::OfferAccepted, OfferStatus::Released, 'waiting for the candidate'],
    'offer lapsed' => [CandidateStage::OfferReleased, CandidateStage::OfferAccepted, OfferStatus::Expired, 'Raise a new one'],
]);

test('an accepted offer opens the joining, whose steps set the stages after it', function (): void {
    $application = offerStageApplication(CandidateStage::OfferReleased, OfferStatus::Released);
    app(OfferService::class)->moveTo($application->offers()->sole(), OfferStatus::Accepted);
    $application->refresh();

    expect($application->current_stage)->toBe(CandidateStage::OfferAccepted)
        ->and($this->transitions->offerStageBlocker($application))->toBeNull()
        ->and($this->transitions->joiningStep($application))->not->toBeNull()
        ->and(fn () => $this->transitions->advance($application, CandidateStage::JoiningConfirmed, $this->manager))->toThrow(DomainException::class, 'follow the joining')
        ->and($application->fresh()->current_stage)->toBe(CandidateStage::OfferAccepted);
});

test('not even an override goes past the offer on a configured pipeline', function (): void {
    $selected = RecruitmentStage::factory()->milestone(CandidateStage::Selected)->create();
    $papers = RecruitmentStage::factory()->milestone(CandidateStage::Selected)->create();
    $accepted = RecruitmentStage::factory()->milestone(CandidateStage::OfferAccepted)->create();
    $joining = RecruitmentStage::factory()->milestone(CandidateStage::JoiningConfirmed)->create();
    informationFormsReceived();
    $application = offerStagePipelineApplication([$selected, $papers, $accepted, $joining]);

    expect($this->transitions->overridableStages($application)->pluck('code')->all())->toBe([$papers->code]);

    $this->transitions->moveToStage($application, offerStageOn($application, $papers), $this->manager);

    foreach ([$accepted, $joining] as $stage) {
        expect(fn () => $this->transitions->moveToStage($application->fresh(), offerStageOn($application, $stage), $this->manager, 'Correction', override: true))
            ->toThrow(DomainException::class, 'Raise the offer');
    }
});

test('after an interview the dialog offers the further rounds, not the offer stage behind them', function (): void {
    $first = RecruitmentStage::factory()->milestone(CandidateStage::Interview1)->create();
    $final = RecruitmentStage::factory()->milestone(CandidateStage::FinalInterview)->create();
    $accepted = RecruitmentStage::factory()->milestone(CandidateStage::OfferAccepted)->create();
    informationFormsReceived();
    $application = offerStagePipelineApplication([$first, $final, $accepted]);
    Interview::factory()->create(['candidate_application_id' => $application->id, 'round_number' => 1, 'status' => InterviewStatus::Completed]);

    actingAs($this->user);

    Livewire::test(ListCandidateApplications::class)
        ->mountAction(TestAction::make('advanceStage')->table($application))
        ->assertMountedActionModalSee(['This round is needed.', 'Save and move'])
        ->assertMountedActionModalDontSee('No further interview round is needed.');
});

test('a pipeline without a Selected stage says that the candidate must be selected before the offer', function (): void {
    $final = RecruitmentStage::factory()->milestone(CandidateStage::FinalInterview)->create();
    $accepted = RecruitmentStage::factory()->milestone(CandidateStage::OfferAccepted)->create();
    informationFormsReceived();
    $application = offerStagePipelineApplication([$final, $accepted]);

    expect($this->transitions->offerStageBlocker($application))->toContain('Select Candidate');

    $this->transitions->transitionTo($application, CandidateStage::Selected, $this->manager);

    expect(app(OfferService::class)->canRaiseOffer($application->fresh()))->toBeTrue()
        ->and($this->transitions->offerStageBlocker($application->fresh()))->toContain('Raise the offer');
});

test('raising an offer moves the candidate to Offer Initiated, also after an offer that lapsed', function (CandidateStage $at, ?OfferStatus $before, CandidateStage $after): void {
    $application = offerStageApplication($at, $before);

    $offer = app(OfferService::class)->raise(Offer::factory()->raw(['candidate_application_id' => $application->id, 'status' => OfferStatus::Draft]), $this->manager);

    expect($offer->status)->toBe(OfferStatus::Initiated)
        ->and($application->fresh()->current_stage)->toBe($after);

    app(OfferService::class)->moveTo($offer, OfferStatus::Released, $this->manager);

    expect($application->fresh()->current_stage)->toBe(CandidateStage::OfferReleased);
})->with([
    'first offer' => [CandidateStage::Selected, null, CandidateStage::OfferInitiated],
    'after a lapsed offer' => [CandidateStage::OfferReleased, OfferStatus::Expired, CandidateStage::OfferReleased],
]);

test('the move dialog shows where the offer stands and has nothing to choose', function (CandidateStage $at, ?OfferStatus $offer, string $heading, string $button): void {
    $application = offerStageApplication($at, $offer);

    actingAs($this->user);

    Livewire::test(ListCandidateApplications::class)
        ->mountAction(TestAction::make('advanceStage')->table($application))
        ->assertMountedActionModalSee([$heading, $button])
        ->assertMountedActionModalDontSee('Save and move');
})->with([
    'to raise' => [CandidateStage::Selected, null, 'Raise the offer', 'Raise offer'],
    'to release' => [CandidateStage::OfferInitiated, OfferStatus::Initiated, 'Release the offer', 'Release offer'],
    'to be answered' => [CandidateStage::OfferReleased, OfferStatus::Released, 'the candidate accepts the offer', 'Send link again'],
]);

test('a declined offer shows as Offer Declined on the journey, until the application is opened again', function (): void {
    $application = offerStageApplication(CandidateStage::OfferReleased, OfferStatus::Released);
    app(OfferService::class)->moveTo($application->offers()->sole(), OfferStatus::Rejected, rejectionReason: RecruitmentRejectionReason::factory()->create());

    $journey = collect(CandidateApplicationsTable::stageJourney($application->fresh()));

    expect($application->fresh()->status)->toBe(ApplicationStatus::Rejected)
        ->and($journey->firstWhere('state', 'declined')['label'])->toBe('Offer Declined')
        ->and($journey->pluck('label'))->not->toContain('Offer Accepted');

    $this->transitions->reactivate($application->fresh(), $this->manager);

    expect(collect(CandidateApplicationsTable::stageJourney($application->fresh()))->pluck('label'))->toContain('Offer Accepted')
        ->and($this->transitions->offerStageBlocker($application->fresh()))->toContain('declined the last offer');
});
