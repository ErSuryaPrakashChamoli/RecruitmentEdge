<?php

use App\Enums\CandidateStage;
use App\Enums\ReferralRelationship;
use App\Enums\RequisitionStatus;
use App\Filament\Resources\JobPostings\JobPostingResource;
use App\Models\Candidate;
use App\Models\CandidateSource;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\RecruitmentRejectionReason;
use App\Models\RecruitmentRequisition;
use App\Models\Role;
use App\Services\Distribution\JobDistributionService;
use App\Services\Identity\TenantInvitationService;
use App\Services\ReferralService;
use App\Services\StageTransitionService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Mail;

/*
 * Notices for colleagues outside the hiring team of a candidate: whoever referred somebody, invited somebody or
 * published a job.
 */
beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    Mail::fake();
    $this->chro = staffMember('chro');
    $this->recruiter = staffMember('recruiter', $this->chro);
});

test('an employee follows the person they referred, without the reason of a rejection', function (): void {
    CandidateSource::factory()->create(['name' => 'Employee Referral', 'code' => CandidateSource::CODE_EMPLOYEE_REFERRAL]);
    $referrer = staffMember('employee');
    $requisition = RecruitmentRequisition::factory()->create(['code' => 'REQ-1', 'designation_id' => Designation::factory()->create(['name' => 'Sales Executive'])->id, 'status' => RequisitionStatus::Open, 'openings' => 3]);
    $referrals = app(ReferralService::class);
    $stages = app(StageTransitionService::class);
    $referral = $referrals->submit($referrer->employee, ['full_name' => 'Anita Rao', 'mobile' => '9811122233', 'email' => 'anita@example.test'], ['relationship' => ReferralRelationship::Friend->value], $requisition);

    $application = $referrals->accept($referral, $this->recruiter->employee, $this->chro->employee)->candidateApplication;
    $stages->transitionTo($application, CandidateStage::Shortlisted, $this->recruiter->employee);
    $stages->transitionTo($application, CandidateStage::Selected, $this->recruiter->employee);
    $stages->reject($application, RecruitmentRejectionReason::factory()->create(['name' => 'Asked for too much']), $this->recruiter->employee);

    expect(bellOf($referrer))->toEqual([
        'Your referral is being considered' => 'Anita Rao, whom you referred for REQ-1 (Sales Executive), is now in the hiring process.',
        'Your referral was selected' => 'Anita Rao, whom you referred for REQ-1 (Sales Executive), was selected. Thank you.',
        'Your referral was not selected' => 'Anita Rao, whom you referred for REQ-1 (Sales Executive), was not selected this time. Thank you for the referral.',
    ])->and(bellOf($this->recruiter))->toHaveKey('New candidate for you');
});

test('whoever invited a colleague hears that they joined, or that the invitation ran out', function (): void {
    $invitations = app(TenantInvitationService::class);
    $invite = fn (string $email, string $name) => $invitations->invite(['email' => $email, 'name' => $name, 'roles' => [Role::byKeyOrFail('recruiter')->id], 'employee_id' => Employee::factory()->reportingTo($this->chro->employee)->create()->id], $this->chro);
    $accepted = $invite('meera@example.test', 'Meera Iyer');
    $invite('kabir@example.test', 'Kabir Shah');

    $invitations->acceptAsNewIdentity($accepted, 'Meera Iyer', 'Tr1cky-Ledger-Horse');
    $this->travel(60)->days();
    $invitations->expireDue();

    expect(bellOf($this->chro))->toBe([
        'Invitation accepted' => 'Meera Iyer accepted your invitation and can now sign in.',
        'Invitation expired' => 'Kabir Shah did not use your invitation in time. Send it again if they still need access.',
    ]);
});

test('an administrator who sets the password themselves is not told that the colleague joined', function (): void {
    app(TenantInvitationService::class)->inviteWithPassword(
        ['email' => 'meera@example.test', 'name' => 'Meera Iyer', 'roles' => [Role::byKeyOrFail('recruiter')->id], 'employee_id' => Employee::factory()->reportingTo($this->chro->employee)->create()->id],
        'Tr1cky-Ledger-Horse',
        $this->chro,
    );

    expect(bellOf($this->chro))->toBe([]);
});

test('whoever made a job posting hears once a day that a board did not take it', function (): void {
    $requisition = RecruitmentRequisition::factory()->create(['status' => RequisitionStatus::Open, 'manager_id' => $this->chro->employee_id]);
    $distribution = app(JobDistributionService::class);
    $posting = $distribution->savePosting($requisition, ['title' => 'Sales Executive', 'description' => str_repeat('Sell our tours across the region. ', 4)], $this->chro->employee);

    $distribution->publish($posting, ['linkedin']);
    $distribution->publish($posting->fresh(), ['linkedin']);

    expect($this->chro->notifications()->count())->toBe(1)
        ->and(bellOf($this->chro))->toBe(['Job posting did not reach a board' => '"Sales Executive" could not be updated on Linkedin. Open the posting to see why and try again.'])
        ->and(bellLinkOf($this->chro, 'Job posting did not reach a board'))->toBe(JobPostingResource::getUrl('view', ['record' => $posting]));
});
