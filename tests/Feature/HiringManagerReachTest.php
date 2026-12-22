<?php

use App\Enums\CandidateStage;
use App\Filament\Pages\Pipeline;
use App\Filament\Resources\CandidateApplications\CandidateApplicationResource;
use App\Filament\Resources\CandidateApplications\Pages\ListCandidateApplications;
use App\Filament\Resources\Interviews\Pages\ListInterviews;
use App\Filament\Resources\Interviews\Pages\ViewInterview;
use App\Filament\Resources\Interviews\RelationManagers\FeedbackRelationManager;
use App\Filament\Resources\RecruitmentRequisitions\Pages\ViewRecruitmentRequisition;
use App\Filament\Resources\RecruitmentRequisitions\RelationManagers\ApplicationsRelationManager;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\Interview;
use App\Models\InterviewFeedback;
use App\Models\RecruitmentRequisition;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\actingAs;

/*
 * Owner's requirement (2026-12-22): the person named Hiring Manager on a requisition reaches its candidates whoever
 * recruits them: sees them, moves them on or rejects them and manages their interviews. Editing them and giving them
 * to another recruiter stay with the recruiter's reporting line. The named hiring manager also sees the pay the interviewers
 * proposed in every round; the people above them do not. The hiring manager here is outside the recruiting
 * team and holds the permissions suggested for a "Hiring Manager" role.
 */
beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);

    Role::findOrCreate('hiring_manager')->syncPermissions([
        'requisitions.viewAny', 'requisitions.create', 'requisitions.update',
        'candidates.viewAny', 'interviews.manage', 'pipeline.transition', 'referrals.submit',
    ]);

    $this->hiringManager = Employee::factory()->create();
    $this->user = User::factory()->create(['employee_id' => $this->hiringManager->id])->assignRole('hiring_manager');
    $recruiter = Employee::factory()->reportingTo(Employee::factory()->create())->create();

    $this->ownRequisition = RecruitmentRequisition::factory()->create(['hiring_manager_id' => $this->hiringManager->id]);
    $otherRequisition = RecruitmentRequisition::factory()->create(['hiring_manager_id' => Employee::factory()->create()->id]);

    $this->ownApplication = CandidateApplication::factory()->create(['requisition_id' => $this->ownRequisition->id, 'recruiter_id' => $recruiter->id, 'current_stage' => CandidateStage::Sourced]);
    $this->otherApplication = CandidateApplication::factory()->create(['requisition_id' => $otherRequisition->id, 'recruiter_id' => $recruiter->id, 'current_stage' => CandidateStage::Sourced]);
});

test('a hiring manager reaches the applications and candidates of their own requisitions and no others', function (): void {
    expect(CandidateApplication::query()->visibleTo($this->user)->pluck('id')->all())->toBe([$this->ownApplication->id])
        ->and(Candidate::query()->visibleTo($this->user)->pluck('id')->all())->toBe([$this->ownApplication->candidate_id]);
});

test('a hiring manager replaced on the requisition no longer reaches its candidates', function (): void {
    $this->ownRequisition->update(['hiring_manager_id' => Employee::factory()->create()->id]);

    expect(CandidateApplication::query()->visibleTo($this->user)->exists())->toBeFalse()
        ->and($this->ownApplication->fresh()->isVisibleTo($this->user))->toBeFalse();
});

test('a hiring manager may see and move the candidates of their requisition but never edit or reassign them', function (): void {
    $this->user->givePermissionTo(['candidates.update', 'candidates.reassign']);
    $application = $this->ownApplication;

    expect([
        'view application' => $this->user->can('view', $application),
        'move stage' => $this->user->can('transitionStage', $application),
        'edit application' => $this->user->can('update', $application),
        'move to another requisition' => $this->user->can('move', $application),
        'reassign recruiter' => $this->user->can('reassign', $application),
        'view candidate' => $this->user->can('view', $application->candidate),
        'edit candidate' => $this->user->can('update', $application->candidate),
    ])->toBe([
        'view application' => true,
        'move stage' => true,
        'edit application' => false,
        'move to another requisition' => false,
        'reassign recruiter' => false,
        'view candidate' => true,
        'edit candidate' => false,
    ]);
});

test('a hiring manager may neither see nor move the candidates of another requisition', function (): void {
    expect([
        'view application' => $this->user->can('view', $this->otherApplication),
        'move stage' => $this->user->can('transitionStage', $this->otherApplication),
        'view candidate' => $this->user->can('view', $this->otherApplication->candidate),
    ])->toBe([
        'view application' => false,
        'move stage' => false,
        'view candidate' => false,
    ]);
});

test('the requisition page lists the hiring manager every candidate of the requisition', function (): void {
    actingAs($this->user);

    Livewire::test(ApplicationsRelationManager::class, ['ownerRecord' => $this->ownRequisition, 'pageClass' => ViewRecruitmentRequisition::class])
        ->assertCanSeeTableRecords([$this->ownApplication]);
});

test('the applications list shows the hiring manager the candidates of their requisitions only', function (): void {
    actingAs($this->user);

    Livewire::test(ListCandidateApplications::class)
        ->assertCanSeeTableRecords([$this->ownApplication])
        ->assertCanNotSeeTableRecords([$this->otherApplication]);
});

test('a hiring manager opens the application page of a candidate of their requisition', function (): void {
    actingAs($this->user)
        ->get(CandidateApplicationResource::getUrl('view', ['record' => $this->ownApplication]))
        ->assertOk();
});

test('the application page of another requisition is not found for the hiring manager', function (): void {
    actingAs($this->user)
        ->get(CandidateApplicationResource::getUrl('view', ['record' => $this->otherApplication]))
        ->assertNotFound();
});

test('a hiring manager moves a candidate of their requisition on the pipeline board', function (): void {
    actingAs($this->user);

    Livewire::test(Pipeline::class)->call('handleSort', $this->ownApplication->id, 0, 'contacted');

    expect($this->ownApplication->fresh()->current_stage)->toBe(CandidateStage::ContactAttempted);
});

test('the pipeline board refuses the hiring manager a candidate of another requisition', function (): void {
    actingAs($this->user);

    Livewire::test(Pipeline::class)->call('handleSort', $this->otherApplication->id, 0, 'contacted')->assertForbidden();

    expect($this->otherApplication->fresh()->current_stage)->toBe(CandidateStage::Sourced);
});

test('a hiring manager manages the interviews of their requisition held by other interviewers', function (): void {
    $ownInterview = Interview::factory()->create(['candidate_application_id' => $this->ownApplication->id]);
    $otherInterview = Interview::factory()->create(['candidate_application_id' => $this->otherApplication->id]);

    expect([
        'own requisition' => $this->user->can('update', $ownInterview),
        'other requisition' => $this->user->can('update', $otherInterview),
    ])->toBe([
        'own requisition' => true,
        'other requisition' => false,
    ]);
});

test('the interviews list shows the hiring manager the interviews of their requisitions only', function (): void {
    $ownInterview = Interview::factory()->create(['candidate_application_id' => $this->ownApplication->id]);
    $otherInterview = Interview::factory()->create(['candidate_application_id' => $this->otherApplication->id]);
    actingAs($this->user);

    Livewire::test(ListInterviews::class)
        ->assertCanSeeTableRecords([$ownInterview])
        ->assertCanNotSeeTableRecords([$otherInterview]);
});

test('a hiring manager reads the feedback another interviewer gave on their requisition', function (): void {
    $interview = Interview::factory()->create(['candidate_application_id' => $this->ownApplication->id]);
    $feedback = InterviewFeedback::factory()->create(['interview_id' => $interview->id, 'interviewer_id' => $interview->interviewer_id]);
    actingAs($this->user);

    Livewire::test(FeedbackRelationManager::class, ['ownerRecord' => $interview, 'pageClass' => ViewInterview::class])
        ->assertCanSeeTableRecords([$feedback]);
});

test('the named hiring manager may see the pay proposed in every round of their requisition, the people above them may not', function (): void {
    $aboveHiringManager = Employee::factory()->create();
    $managerAbove = User::factory()->create(['employee_id' => $aboveHiringManager->id])->assignRole('hiring_manager');
    $hiringManager = User::factory()->create(['employee_id' => Employee::factory()->reportingTo($aboveHiringManager)->create()->id])->assignRole('hiring_manager');
    $requisition = RecruitmentRequisition::factory()->create(['hiring_manager_id' => $hiringManager->employee_id]);
    $round = Interview::factory()->create(['candidate_application_id' => CandidateApplication::factory()->create(['requisition_id' => $requisition->id])->id]);

    expect([
        'hiring manager, a round someone else took' => $hiringManager->can('viewProposedPay', $round),
        'hiring manager, another requisition' => $this->user->can('viewProposedPay', $round),
        'manager above the hiring manager' => $managerAbove->can('viewProposedPay', $round),
    ])->toBe([
        'hiring manager, a round someone else took' => true,
        'hiring manager, another requisition' => false,
        'manager above the hiring manager' => false,
    ]);
});

test('the feedback list shows the hiring manager the pay another interviewer proposed', function (): void {
    $interview = Interview::factory()->create(['candidate_application_id' => $this->ownApplication->id]);
    InterviewFeedback::factory()->create(['interview_id' => $interview->id, 'interviewer_id' => $interview->interviewer_id, 'proposed_net_salary' => 45000]);
    actingAs($this->user);

    Livewire::test(FeedbackRelationManager::class, ['ownerRecord' => $interview, 'pageClass' => ViewInterview::class])
        ->assertSee('45,000 a month');
});
