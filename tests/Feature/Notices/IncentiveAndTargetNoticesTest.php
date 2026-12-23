<?php

use App\Enums\IncentiveCalculationStatus;
use App\Filament\Resources\RecruiterIncentiveCalculations\RecruiterIncentiveCalculationResource;
use App\Models\Candidate;
use App\Models\RecruiterIncentiveCalculation;
use App\Models\RecruitmentDailyTarget;
use App\Services\IncentiveApprovalService;
use App\Services\RecruitmentTargetService;
use Database\Seeders\RolePermissionSeeder;

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    $this->incentives = app(IncentiveApprovalService::class);
    $this->chro = staffMember('chro');
    $this->head = staffMember('vp_hr', $this->chro);
    $this->manager = staffMember('manager', $this->head);
    $this->recruiter = staffMember('recruiter', $this->manager);
    $this->incentive = fn (IncentiveCalculationStatus $status): RecruiterIncentiveCalculation => RecruiterIncentiveCalculation::factory()->create([
        'employee_id' => $this->recruiter->employee_id,
        'candidate_id' => Candidate::factory()->create(['full_name' => 'Asha Verma'])->id,
        'status' => $status,
    ]);
});

test('several incentives that become ready on one day ask the approvers once', function (): void {
    $this->incentives->submitForVerification(($this->incentive)(IncentiveCalculationStatus::Calculated));
    $this->incentives->submitForVerification(($this->incentive)(IncentiveCalculationStatus::Calculated));

    expect($this->head->notifications()->count())->toBe(1)
        ->and(array_keys(bellOf($this->head)))->toBe(['Incentives waiting for your approval'])
        ->and(bellLinkOf($this->head, 'Incentives waiting for your approval'))->toBe(RecruiterIncentiveCalculationResource::getUrl('index', ['filters' => ['status' => ['value' => 'pending_verification']]]))
        ->and(array_keys(bellOf($this->chro)))->toBe(['Incentives waiting for your approval'])
        ->and(bellOf($this->manager))->toBe([]);

    $this->travel(1)->days();
    $this->incentives->submitForVerification(($this->incentive)(IncentiveCalculationStatus::Calculated));

    expect($this->head->notifications()->count())->toBe(2);
});

test('incentives that can be paid are brought to whoever pays them', function (): void {
    $this->incentives->markPayable(($this->incentive)(IncentiveCalculationStatus::Approved), $this->head->employee);

    expect(array_keys(bellOf($this->chro)))->toBe(['Incentives ready to be paid'])
        ->and(bellOf($this->head))->toBe([]);
});

test('the recruiter hears why an incentive was refused, reversed or adjusted', function (): void {
    $this->incentives->reject(($this->incentive)(IncentiveCalculationStatus::PendingVerification), 'Left within 30 days', $this->head->employee);
    $this->incentives->reverse(($this->incentive)(IncentiveCalculationStatus::Approved), 'Candidate resigned', $this->head->employee);
    $this->incentives->adjust(($this->incentive)(IncentiveCalculationStatus::Approved), -200, 'Shared with a colleague', $this->head->employee);

    expect(bellOf($this->recruiter))->toEqual([
        'Incentive rejected' => 'Your incentive for Asha Verma was rejected. Reason: Left within 30 days.',
        'Incentive reversed' => 'Your incentive for Asha Verma was reversed. Reason: Candidate resigned.',
        'Incentive adjusted' => 'Your incentive for Asha Verma was lowered. Reason: Shared with a colleague.',
    ]);
});

test('a recruiter hears once a day that their targets were set or changed, and not when nothing changed', function (): void {
    $targets = app(RecruitmentTargetService::class);
    $target = RecruitmentDailyTarget::factory()->create(['employee_id' => $this->recruiter->employee_id, 'target_value' => 5]);

    $targets->update($this->manager, $target, ['target_value' => 5]);

    expect(bellOf($this->recruiter))->toBe([]);

    $targets->update($this->manager, $target, ['target_value' => 8]);
    $targets->update($this->manager, $target, ['target_value' => 9]);

    expect(bellOf($this->recruiter))->toBe(['Your targets were updated' => "{$this->manager->name} set or changed your recruitment targets today."])
        ->and($this->recruiter->notifications()->count())->toBe(1)
        ->and(bellOf($this->manager))->toBe([]);
});
