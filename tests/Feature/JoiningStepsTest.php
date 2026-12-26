<?php

use App\Enums\CandidateStage;
use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\JoiningStatus;
use App\Enums\JoiningStep;
use App\Enums\OfferStatus;
use App\Filament\Pages\Pipeline;
use App\Filament\Resources\CandidateApplications\Pages\ListCandidateApplications;
use App\Filament\Resources\CandidateJoinings\Pages\ListCandidateJoinings;
use App\Models\CandidateApplication;
use App\Models\CandidateDocument;
use App\Models\CandidateJoining;
use App\Models\Offer;
use App\Models\RecruitmentRequisition;
use App\Models\RecruitmentStage;
use App\Models\RequisitionPipelineStage;
use App\Services\CandidateJoiningService;
use App\Services\CandidateOnboardingService;
use App\Services\JoiningSteps;
use App\Services\JoiningVerificationService;
use App\Services\OfferService;
use App\Services\PipelineTemplateService;
use App\Services\StageTransitionService;
use Database\Factories\CandidateOnboardingDetailFactory;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

/**
 * After an accepted offer the steps are taken in order (owner, 2026-12-26): preboarding link, joining confirmed, details
 * and documents collected, both verified, joined with the date. Nobody jumps to Joined by moving the stage.
 */
beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    Mail::fake();
    $this->user = staffMember('chro');
    actingAs($this->user);
    $this->application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::OfferAccepted, 'recruiter_id' => $this->user->employee_id]);
    // Not through the acceptance, which sends the link by itself.
    $this->joining = CandidateJoining::factory()->withAcceptedOffer()->create(['candidate_application_id' => $this->application->id]);
    $this->joinings = app(CandidateJoiningService::class);
    $this->next = fn (): ?JoiningStep => app(JoiningSteps::class)->next($this->application->fresh());
});

function collectJoiningPapers(CandidateJoining $joining): void
{
    $candidate = $joining->candidateApplication->candidate;
    app(CandidateOnboardingService::class)->save($candidate, CandidateOnboardingDetailFactory::complete());

    foreach ([DocumentType::IdProof, DocumentType::AddressProof, DocumentType::EducationCertificate, DocumentType::ExperienceLetter] as $type) {
        CandidateDocument::factory()->create(['candidate_id' => $candidate->id, 'candidate_joining_id' => $joining->id, 'document_type' => $type, 'file_path' => "papers/{$type->value}.pdf", 'status' => DocumentStatus::Submitted]);
    }
}

test('each step opens the next one, up to joined with the real date', function (): void {
    $join = fn () => $this->joinings->markJoined($this->joining->fresh(), now()->subDay(), $this->user->employee);

    expect(($this->next)())->toBe(JoiningStep::SendLink)
        ->and(fn () => $this->joinings->confirm($this->joining, $this->user->employee))->toThrow(DomainException::class, 'preboarding link first')
        ->and($join)->toThrow(DomainException::class, 'preboarding link first');

    app(CandidateOnboardingService::class)->request($this->joining, $this->user->employee);
    expect(($this->next)())->toBe(JoiningStep::Confirm)
        ->and($join)->toThrow(DomainException::class, 'Confirm the joining.');

    $this->joinings->confirm($this->joining->fresh(), $this->user->employee);
    expect(($this->next)())->toBe(JoiningStep::Collect)
        ->and($join)->toThrow(DomainException::class, 'KYC and statutory numbers');

    collectJoiningPapers($this->joining->fresh());
    expect(($this->next)())->toBe(JoiningStep::Verify)
        ->and($join)->toThrow(DomainException::class, 'Not verified yet');

    $verification = app(JoiningVerificationService::class);
    CandidateDocument::query()->get()->each(fn (CandidateDocument $document) => $verification->verifyDocument($document, $this->user));
    expect(($this->next)())->toBe(JoiningStep::Verify)
        ->and($join)->toThrow(DomainException::class, 'The details are not verified yet.');

    $verification->verifyDetails($this->joining->fresh(), $this->user);
    expect(($this->next)())->toBe(JoiningStep::Join);

    $join();
    expect($this->joining->fresh())->status->toBe(JoiningStatus::Joined)->actual_doj->toDateString()->toBe(now()->subDay()->toDateString())
        ->and($this->application->fresh()->current_stage)->toBe(CandidateStage::Joined)
        ->and(($this->next)())->toBe(JoiningStep::CompleteDocuments);
});

test('the stage is not moved on by hand after the offer is accepted', function (CandidateStage $at, CandidateStage $to): void {
    lifecycleFixture(fn () => $this->application->forceFill(['current_stage' => $at])->save());

    expect(fn () => app(StageTransitionService::class)->advance($this->application->fresh(), $to, $this->user->employee))->toThrow(DomainException::class, 'follow the joining')
        ->and($this->application->fresh()->current_stage)->toBe($at);
})->with([
    'to Joining Confirmed' => [CandidateStage::OfferAccepted, CandidateStage::JoiningConfirmed],
    'to Joined' => [CandidateStage::JoiningConfirmed, CandidateStage::Joined],
    'to Documents Completed' => [CandidateStage::Joined, CandidateStage::DocumentsCompleted],
]);

test('not even an override jumps to Joined on a configured pipeline', function (): void {
    $stages = [];
    foreach ([CandidateStage::OfferAccepted, CandidateStage::JoiningConfirmed, CandidateStage::Joined] as $milestone) {
        $stages[] = RecruitmentStage::factory()->milestone($milestone)->create();
    }
    $requisition = RecruitmentRequisition::factory()->create();
    informationFormsReceived();
    $template = app(PipelineTemplateService::class)->create(['name' => 'Joining'], array_map(fn (RecruitmentStage $stage): array => ['recruitment_stage_id' => $stage->id], $stages));
    app(PipelineTemplateService::class)->applyToRequisition($requisition, $template);
    $application = CandidateApplication::factory()->create(['requisition_id' => $requisition->id, 'current_stage' => CandidateStage::OfferAccepted])->fresh();
    $joined = RequisitionPipelineStage::query()->where('requisition_id', $requisition->id)->where('code', $stages[2]->code)->current()->sole();
    $transitions = app(StageTransitionService::class);

    expect($transitions->overridableStages($application))->toBeEmpty()
        ->and(fn () => $transitions->moveToStage($application, $joined, $this->user->employee, 'Joined already', override: true))->toThrow(DomainException::class, 'follow the joining');
});

test('the move dialog names the next step and leads to it, with nothing to save', function (): void {
    $dialog = fn () => Livewire::test(ListCandidateApplications::class)->mountAction(TestAction::make('advanceStage')->table($this->application));

    $dialog()->assertMountedActionModalSee(['Send the preboarding link', 'Send preboarding link'])->assertMountedActionModalDontSee('Save and move');

    app(CandidateOnboardingService::class)->request($this->joining, $this->user->employee);
    $dialog()->assertMountedActionModalSee(['Confirm the joining', 'Confirm joining'])->assertMountedActionModalDontSee('Save and move');

    $this->joinings->confirm($this->joining->fresh(), $this->user->employee);
    $dialog()->assertMountedActionModalSee(['Collect the details and documents', 'Open onboarding details'])->assertMountedActionModalDontSee('Save and move');
});

test('Mark Joined lists what is still open instead of asking for the date', function (): void {
    Livewire::test(ListCandidateJoinings::class)
        ->mountAction(TestAction::make('markJoined')->table($this->joining))
        ->assertMountedActionModalSee(['Not yet. First:', 'Send the candidate the preboarding link first.'])
        ->assertMountedActionModalDontSee('Joined on');
});

test('a card is not dropped on the Joining column', function (): void {
    Livewire::test(Pipeline::class)->call('handleSort', $this->application->id, 0, 'joining');

    expect($this->application->fresh()->current_stage)->toBe(CandidateStage::OfferAccepted);
});

test('accepting the offer sends the preboarding link by itself, so confirming comes next', function (): void {
    $application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::OfferReleased]);
    $offer = Offer::factory()->create(['candidate_application_id' => $application->id, 'status' => OfferStatus::Released]);
    app(OfferService::class)->moveTo($offer, OfferStatus::Accepted, $this->user->employee);

    expect(app(JoiningSteps::class)->next($application->fresh()))->toBe(JoiningStep::Confirm);
});
