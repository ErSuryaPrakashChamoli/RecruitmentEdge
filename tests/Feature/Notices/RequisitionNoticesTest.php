<?php

use App\Enums\RequisitionStatus;
use App\Filament\Resources\RecruitmentRequisitions\Pages\EditRecruitmentRequisition;
use App\Filament\Resources\RecruitmentRequisitions\RecruitmentRequisitionResource;
use App\Models\CandidateApplication;
use App\Models\Designation;
use App\Models\RecruitmentRequisition;
use App\Models\User;
use App\Services\RequisitionApprovalService;
use Database\Seeders\RolePermissionSeeder;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    $this->approvals = app(RequisitionApprovalService::class);
});

/**
 * @param  array<string, mixed>  $attributes
 */
function noticeRequisition(User $requester, RequisitionStatus $status, array $attributes = []): RecruitmentRequisition
{
    return RecruitmentRequisition::factory()->create([
        'code' => 'REQ-1',
        'designation_id' => Designation::factory()->create(['name' => 'Sales Executive'])->id,
        'openings' => 2,
        'created_by' => $requester->employee_id,
        'status' => $status,
        ...$attributes,
    ]);
}

test('a submitted requisition asks everybody who may approve it, but not its requester or a manager', function (): void {
    $chro = staffMember('chro');
    $requester = staffMember('vp_hr', $chro);
    $manager = staffMember('manager', $requester);
    $requisition = noticeRequisition($requester, RequisitionStatus::Draft, ['manager_id' => $manager->employee_id]);

    $this->approvals->submitForApproval($requisition, $requester->employee);

    expect(bellOf($chro))->toBe(['Requisition waiting for your approval' => "REQ-1 (Sales Executive), 2 openings, raised by {$requester->employee->fullName()}."])
        ->and(bellLinkOf($chro, 'Requisition waiting for your approval'))->toBe(RecruitmentRequisitionResource::getUrl('view', ['record' => $requisition]))
        ->and(bellOf($requester))->toBe([])
        ->and(bellOf($manager))->toBe([]);
});

test('the requester is told that the requisition was approved, or why it came back', function (): void {
    $chro = staffMember('chro');
    $requester = staffMember('manager', $chro);
    $approved = noticeRequisition($requester, RequisitionStatus::PendingApproval);
    $returned = noticeRequisition($requester, RequisitionStatus::PendingApproval, ['code' => 'REQ-2']);

    $this->approvals->approve($approved, $chro->employee);
    $this->approvals->sendBackToDraft($returned, $chro->employee, 'Budget is for one person');

    expect(bellOf($requester))->toEqual([
        'Requisition approved' => 'REQ-1 (Sales Executive) was approved. Open it so that recruiting can start.',
        'Requisition sent back to you' => 'REQ-2 (Sales Executive) was not approved. Change it and submit it again. Reason: Budget is for one person.',
    ])->and(bellOf($chro))->toBe([]);
});

test('opening a requisition tells its recruiters that they have work and its managers who got it', function (): void {
    $chro = staffMember('chro');
    $manager = staffMember('manager', $chro);
    $recruiter = staffMember('recruiter', $manager);
    $otherRecruiter = staffMember('recruiter', $manager);
    $requisition = noticeRequisition($chro, RequisitionStatus::Approved, ['manager_id' => $manager->employee_id, 'closing_date' => '2027-01-31']);
    $requisition->recruiters()->attach($recruiter->employee_id);

    $this->approvals->open($requisition, $chro->employee);

    expect(bellOf($recruiter))->toBe(['New requisition for you' => 'REQ-1 (Sales Executive), 2 openings, is open and assigned to you. It closes on 31 Jan 2027.'])
        ->and(bellOf($manager))->toBe(['Requisition opened' => "REQ-1 (Sales Executive), 2 openings, is open. Given to {$recruiter->employee->fullName()}."])
        ->and(bellOf($otherRecruiter))->toBe([])
        ->and(bellOf($chro))->toBe([]);
});

test('the team hears why a running requisition stopped and that it goes on, and the one who did it does not', function (): void {
    $manager = staffMember('manager');
    $recruiter = staffMember('recruiter', $manager);
    $requisition = noticeRequisition($manager, RequisitionStatus::Open, ['manager_id' => $manager->employee_id]);
    $requisition->recruiters()->attach($recruiter->employee_id);

    $this->approvals->hold($requisition, $manager->employee, 'Budget review');
    $this->approvals->resume($requisition, $manager->employee);
    $this->approvals->close($requisition, $manager->employee, 'Hired internally');

    expect(bellOf($recruiter))->toEqual([
        'Requisition put on hold' => 'REQ-1 (Sales Executive) is on hold. Nobody new can be added to it for now. Reason: Budget review.',
        'Requisition is open again' => 'REQ-1 (Sales Executive) is no longer on hold. Continue with its candidates.',
        'Requisition closed' => 'REQ-1 (Sales Executive) is closed. Reason: Hired internally.',
    ])->and(bellOf($manager))->toBe([]);
});

test('a requisition cancelled before it opened concerns its requester only', function (): void {
    $chro = staffMember('chro');
    $requester = staffMember('manager', $chro);
    $recruiter = staffMember('recruiter', $requester);
    $requisition = noticeRequisition($requester, RequisitionStatus::PendingApproval);
    $requisition->recruiters()->attach($recruiter->employee_id);

    $this->approvals->cancel($requisition, $chro->employee, 'No longer needed');

    expect(bellOf($requester))->toHaveKey('Requisition cancelled')
        ->and(bellOf($recruiter))->toBe([]);
});

test('a hiring manager who cannot open requisitions is told without a link', function (): void {
    $chro = staffMember('chro');
    $hiringManager = staffMember('employee');
    $requisition = noticeRequisition($chro, RequisitionStatus::Open, ['hiring_manager_id' => $hiringManager->employee_id]);

    $this->approvals->close($requisition, $chro->employee, 'Filled');

    expect(bellOf($hiringManager))->toHaveKey('Requisition closed')
        ->and(bellLinkOf($hiringManager, 'Requisition closed'))->toBeNull();
});

test('changing the recruiters of an open requisition tells who was added and who was taken off', function (): void {
    $chro = staffMember('chro');
    $staying = staffMember('recruiter');
    $leaving = staffMember('recruiter');
    $joining = staffMember('recruiter');
    $requisition = noticeRequisition($chro, RequisitionStatus::Open, ['hiring_manager_id' => $chro->employee_id]);
    $requisition->recruiters()->attach([$staying->employee_id, $leaving->employee_id]);
    CandidateApplication::factory()->create(['requisition_id' => $requisition->id, 'recruiter_id' => $leaving->employee_id]);
    actingAs($chro);

    Livewire::test(EditRecruitmentRequisition::class, ['record' => $requisition->getRouteKey()])
        ->fillForm(['recruiters' => [$staying->employee_id, $joining->employee_id]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(array_keys(bellOf($joining)))->toBe(['New requisition for you'])
        ->and(bellOf($leaving))->toBe(['You were taken off a requisition' => 'REQ-1 (Sales Executive) is no longer assigned to you. 1 active candidate on it is still yours.'])
        ->and(bellOf($staying))->toBe([]);
});
