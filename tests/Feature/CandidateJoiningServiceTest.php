<?php

use App\Enums\ApplicationStatus;
use App\Enums\CandidateStage;
use App\Enums\DocumentStatus;
use App\Enums\JoiningStatus;
use App\Models\CandidateApplication;
use App\Models\CandidateJoining;
use App\Models\Employee;
use App\Models\RecruitmentRejectionReason;
use App\Models\User;
use App\Services\CandidateJoiningService;

beforeEach(function (): void {
    joiningStepsDone();
    $this->service = app(CandidateJoiningService::class);
});

test('confirming a joining updates status and syncs the application stage', function (): void {
    $application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::OfferAccepted]);
    $joining = CandidateJoining::factory()->create(['candidate_application_id' => $application->id]);

    $this->service->confirm($joining);

    expect($joining->refresh()->status)->toBe(JoiningStatus::Confirmed)
        ->and($joining->confirmed_at)->not->toBeNull()
        ->and($application->refresh()->current_stage)->toBe(CandidateStage::JoiningConfirmed);
});

test('marking joined updates status, actual DOJ, and syncs the application stage', function (): void {
    $application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::JoiningConfirmed]);
    $joining = CandidateJoining::factory()->withAcceptedOffer()->create([
        'candidate_application_id' => $application->id,
        'status' => JoiningStatus::Confirmed,
    ]);

    $this->service->markJoined($joining);

    expect($joining->refresh()->status)->toBe(JoiningStatus::Joined)
        ->and($joining->actual_doj)->not->toBeNull()
        ->and($application->refresh()->current_stage)->toBe(CandidateStage::Joined);
});

test('marking no-show sets the dropout status on the application', function (): void {
    $joining = CandidateJoining::factory()->create();
    $reason = RecruitmentRejectionReason::factory()->create();

    $this->service->markNoShow($joining, $reason);

    expect($joining->refresh()->status)->toBe(JoiningStatus::NoShow)
        ->and($joining->candidateApplication->refresh()->status)->toBe(ApplicationStatus::Dropout);
});

test('a joining that already joined cannot be changed further', function (): void {
    $joining = CandidateJoining::factory()->create(['status' => JoiningStatus::Joined]);

    $this->service->confirm($joining);
})->throws(DomainException::class);

test('marking a dropout notifies the recruiter', function (): void {
    $recruiter = Employee::factory()->create();
    $user = User::factory()->create(['employee_id' => $recruiter->id]);
    $application = CandidateApplication::factory()->create(['recruiter_id' => $recruiter->id]);
    $joining = CandidateJoining::factory()->create(['candidate_application_id' => $application->id]);
    $reason = RecruitmentRejectionReason::factory()->create();

    $this->service->markDropout($joining, $reason);

    expect($user->notifications()->count())->toBe(1)
        ->and($user->notifications()->first()->data['title'])->toBe('[Candidates] Candidate dropped out');
});

test('documents completed can only be recorded once the candidate has joined', function (): void {
    $joining = CandidateJoining::factory()->create(['status' => JoiningStatus::Confirmed]);

    $this->service->markDocumentsCompleted($joining);
})->throws(DomainException::class, 'once the candidate has joined');

test('marking documents completed verifies documents and advances the application stage', function (): void {
    $application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::Joined]);
    $joining = CandidateJoining::factory()->create(['candidate_application_id' => $application->id, 'status' => JoiningStatus::Joined]);

    $this->service->markDocumentsCompleted($joining);

    expect($joining->refresh()->documents_status)->toBe(DocumentStatus::Verified)
        ->and($application->refresh()->current_stage)->toBe(CandidateStage::DocumentsCompleted)
        ->and(fn () => $this->service->markDocumentsCompleted($joining->refresh()))->toThrow(DomainException::class, 'already been recorded');
});

test('onboarding completed requires documents to be completed first', function (): void {
    $application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::Joined]);
    $joining = CandidateJoining::factory()->create(['candidate_application_id' => $application->id, 'status' => JoiningStatus::Joined]);

    expect(fn () => $this->service->markOnboardingCompleted($joining))->toThrow(DomainException::class, 'Documents must be completed');

    $this->service->markDocumentsCompleted($joining);
    $this->service->markOnboardingCompleted($joining->refresh());

    expect($application->refresh()->current_stage)->toBe(CandidateStage::OnboardingCompleted);
});
