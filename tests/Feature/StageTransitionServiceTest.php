<?php

use App\Enums\ApplicationStatus;
use App\Enums\CandidateStage;
use App\Enums\InterviewStatus;
use App\Models\CandidateApplication;
use App\Models\Interview;
use App\Models\InterviewFeedback;
use App\Models\RecruitmentRejectionReason;
use App\Services\StageTransitionService;

beforeEach(function (): void {
    $this->service = app(StageTransitionService::class);
});

test('transitioning forward updates the stage and writes a history row', function (): void {
    $application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::Sourced]);

    $this->service->transitionTo($application, CandidateStage::Connected);

    $application->refresh();

    expect($application->current_stage)->toBe(CandidateStage::Connected)
        ->and($application->last_activity_at)->not->toBeNull();

    $history = $application->stageHistory()->first();

    expect($history->previous_stage)->toBe(CandidateStage::Sourced)
        ->and($history->new_stage)->toBe(CandidateStage::Connected);
});

test('advancing without a configured pipeline accepts only the next stage', function (): void {
    $application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::Sourced]);

    expect(fn () => $this->service->advance($application, CandidateStage::Connected))
        ->toThrow(DomainException::class, 'The next stage after Sourced is Contact Attempted.');
    expect($application->fresh()->current_stage)->toBe(CandidateStage::Sourced);

    $this->service->advance($application, CandidateStage::ContactAttempted);
    $this->service->advance($application->fresh(), CandidateStage::Connected);

    expect($application->fresh()->current_stage)->toBe(CandidateStage::Connected)
        ->and($application->stageHistory()->count())->toBe(2);
});

test('a candidate stays at an interview stage until the interview has its feedback', function (CandidateStage $stage, CandidateStage $next): void {
    $application = CandidateApplication::factory()->create(['current_stage' => $stage]);
    $interview = Interview::factory()->create(['candidate_application_id' => $application->id, 'round_number' => 1]);

    expect(fn () => $this->service->advance($application, $next))->toThrow(DomainException::class, 'Interview round 1 on')
        ->and($application->fresh()->current_stage)->toBe($stage)
        ->and($application->stageHistory()->count())->toBe(0);

    InterviewFeedback::factory()->create(['interview_id' => $interview->id]);
    $this->service->advance($application->fresh(), $next);

    expect($application->fresh()->current_stage)->toBe($next);
})->with([
    'interview scheduled' => [CandidateStage::InterviewScheduled, CandidateStage::Interview1],
    'interview 1' => [CandidateStage::Interview1, CandidateStage::Interview2],
    'interview 2' => [CandidateStage::Interview2, CandidateStage::FinalInterview],
    'final interview' => [CandidateStage::FinalInterview, CandidateStage::Selected],
]);

test('feedback on an earlier round does not cover a later round still waiting for its own', function (): void {
    $application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::Interview1]);
    $first = Interview::factory()->create(['candidate_application_id' => $application->id, 'round_number' => 1]);
    InterviewFeedback::factory()->create(['interview_id' => $first->id]);
    Interview::factory()->create(['candidate_application_id' => $application->id, 'round_number' => 2]);

    $this->service->advance($application, CandidateStage::Interview2);
})->throws(DomainException::class, 'Interview round 2 on');

test('an interview that never took place does not count as held', function (InterviewStatus $status): void {
    $application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::InterviewScheduled]);
    Interview::factory()->create(['candidate_application_id' => $application->id, 'status' => $status]);

    expect(fn () => $this->service->advance($application, CandidateStage::Interview1))->toThrow(DomainException::class, 'No interview has been held');

    $again = Interview::factory()->create(['candidate_application_id' => $application->id]);
    InterviewFeedback::factory()->create(['interview_id' => $again->id]);

    expect($this->service->advance($application->fresh(), CandidateStage::Interview1)->current_stage)->toBe(CandidateStage::Interview1);
})->with([InterviewStatus::Cancelled, InterviewStatus::NoShow]);

test('a completed interview never blocks, since feedback can no longer be added to it', function (): void {
    $application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::Interview1]);
    Interview::factory()->create(['candidate_application_id' => $application->id, 'status' => InterviewStatus::Completed]);

    expect($this->service->advance($application, CandidateStage::Interview2)->current_stage)->toBe(CandidateStage::Interview2);
});

test('there is nothing to advance to after the last stage', function (): void {
    $application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::OnboardingCompleted]);

    expect($this->service->nextCanonicalStage($application))->toBeNull();

    $this->service->advance($application, CandidateStage::OnboardingCompleted);
})->throws(DomainException::class, 'already at Onboarding Completed');

test('transitioning backward is rejected', function (): void {
    $application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::Interested]);

    $this->service->transitionTo($application, CandidateStage::Sourced);
})->throws(DomainException::class);

test('cannot change the stage of an application that is not active', function (): void {
    $application = CandidateApplication::factory()->create([
        'current_stage' => CandidateStage::Sourced,
        'status' => ApplicationStatus::Rejected,
    ]);

    $this->service->transitionTo($application, CandidateStage::Connected);
})->throws(DomainException::class);

test('rejecting an application sets status and reason without moving the stage', function (): void {
    $application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::Screened]);
    $reason = RecruitmentRejectionReason::factory()->create();

    $this->service->reject($application, $reason, remarks: 'Not a fit');

    $application->refresh();

    expect($application->status)->toBe(ApplicationStatus::Rejected)
        ->and($application->rejection_reason_id)->toBe($reason->id)
        ->and($application->current_stage)->toBe(CandidateStage::Screened);
});

test('rejecting an already-rejected application throws', function (): void {
    $application = CandidateApplication::factory()->create(['status' => ApplicationStatus::Rejected]);
    $reason = RecruitmentRejectionReason::factory()->create();

    $this->service->reject($application, $reason);
})->throws(DomainException::class);

test('dropout sets a distinct status and reason column from rejection', function (): void {
    $application = CandidateApplication::factory()->create();
    $reason = RecruitmentRejectionReason::factory()->create();

    $this->service->dropout($application, $reason);

    $application->refresh();

    expect($application->status)->toBe(ApplicationStatus::Dropout)
        ->and($application->dropout_reason_id)->toBe($reason->id)
        ->and($application->rejection_reason_id)->toBeNull();
});

test('reactivating clears both reason columns and restores active status', function (): void {
    $application = CandidateApplication::factory()->create();
    $reason = RecruitmentRejectionReason::factory()->create();

    $this->service->reject($application, $reason);
    $this->service->reactivate($application->fresh());

    $application->refresh();

    expect($application->status)->toBe(ApplicationStatus::Active)
        ->and($application->rejection_reason_id)->toBeNull();
});

test('putting an application on hold sets the status and writes a history row with the remarks', function (): void {
    $application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::Screened]);

    $this->service->hold($application, null, 'Requisition paused by client');

    $application->refresh();

    expect($application->status)->toBe(ApplicationStatus::OnHold)
        ->and($application->current_stage)->toBe(CandidateStage::Screened)
        ->and($application->stageHistory()->first()->remarks)->toContain('Requisition paused by client');
});

test('only an active application can be put on hold', function (): void {
    $application = CandidateApplication::factory()->create(['status' => ApplicationStatus::Rejected]);

    $this->service->hold($application, null, 'Waiting');
})->throws(DomainException::class);

test('putting an application on hold requires remarks', function (): void {
    $application = CandidateApplication::factory()->create();

    $this->service->hold($application, null, '   ');
})->throws(DomainException::class, 'Remarks are required');

test('reactivating an on-hold application restores active status and records the remarks', function (): void {
    $application = CandidateApplication::factory()->create();

    $this->service->hold($application, null, 'Waiting for budget');
    $this->service->reactivate($application->fresh(), remarks: 'Budget approved');

    $application->refresh();

    expect($application->status)->toBe(ApplicationStatus::Active)
        ->and($application->stageHistory()->where('remarks', 'Budget approved')->exists())->toBeTrue();
});

test('reactivating an already-active application throws', function (): void {
    $application = CandidateApplication::factory()->create();

    $this->service->reactivate($application);
})->throws(DomainException::class);

test('rejecting or dropping out with an inactive reason is refused', function (string $method): void {
    $application = CandidateApplication::factory()->create();
    $reason = RecruitmentRejectionReason::factory()->create(['is_active' => false]);

    expect(fn () => $this->service->{$method}($application, $reason))->toThrow(DomainException::class, 'no longer active');

    expect($application->fresh()->status)->toBe(ApplicationStatus::Active);
})->with(['reject', 'dropout']);
