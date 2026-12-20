<?php

use App\Enums\IncentiveCalculationStatus;
use App\Enums\OfferStatus;
use App\Enums\RequisitionStatus;
use App\Filament\Pages\NotificationCenter;
use App\Models\CandidateApplication;
use App\Models\Offer;
use App\Models\RecruiterIncentiveCalculation;
use App\Models\RecruitmentRequisition;
use App\Models\User;
use App\Services\NotificationDispatchService;
use App\Services\RecruitmentActionCenterService;
use Database\Seeders\RolePermissionSeeder;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
});

/**
 * @return array<string, int>
 */
function decisionsWaitingFor(User $user): array
{
    return app(RecruitmentActionCenterService::class)->pendingWork($user)
        ->whereIn('key', RecruitmentActionCenterService::DECISIONS)
        ->pluck('count', 'key')
        ->all();
}

test('the pending work of each person counts only what they may decide themselves', function (): void {
    $chro = staffMember('chro');
    $head = staffMember('vp_hr', $chro);
    $manager = staffMember('manager', $head);
    $recruiter = staffMember('recruiter', $manager);
    $outsider = staffMember('recruiter');
    $offerOf = fn (User $owner) => Offer::factory()->create(['candidate_application_id' => CandidateApplication::factory()->create(['recruiter_id' => $owner->employee_id])->id, 'status' => OfferStatus::Initiated]);
    $incentive = fn (User $owner, IncentiveCalculationStatus $status) => RecruiterIncentiveCalculation::factory()->create(['employee_id' => $owner->employee_id, 'status' => $status]);

    RecruitmentRequisition::factory()->create(['status' => RequisitionStatus::PendingApproval, 'created_by' => $chro->employee_id]);
    $offerOf($recruiter);
    $offerOf($outsider);
    $incentive($recruiter, IncentiveCalculationStatus::PendingVerification);
    $incentive($head, IncentiveCalculationStatus::PendingVerification);
    $incentive($recruiter, IncentiveCalculationStatus::Payable);

    expect(decisionsWaitingFor($chro))->toBe(['offers_to_release' => 2, 'incentives_to_approve' => 2, 'incentives_to_pay' => 1])
        ->and(decisionsWaitingFor($manager))->toBe(['offers_to_release' => 1])
        ->and(decisionsWaitingFor($recruiter))->toBe([])
        ->and(decisionsWaitingFor($head))->toMatchArray(['offers_to_release' => 1, 'incentives_to_approve' => 1]);
});

test('the notification center can be narrowed to one of the person\'s own categories', function (): void {
    $recruiter = staffMember('recruiter');
    $other = staffMember('recruiter');
    $notifications = app(NotificationDispatchService::class);
    $notifications->alert($recruiter, 'Offers', 'Offer accepted', 'Asha Verma has accepted the offer.');
    $notifications->alert($recruiter, 'Interviews', 'Interview tomorrow', 'At 3 PM.');
    $notifications->alert($other, 'Targets', 'Your targets were updated', 'Today.');
    actingAs($recruiter);
    $noticeOf = fn (string $category) => $recruiter->notifications()->where('data->title', 'like', "[{$category}]%")->sole();

    $page = Livewire::test(NotificationCenter::class)
        ->filterTable('category', 'Offers')
        ->assertCanSeeTableRecords([$noticeOf('Offers')])
        ->assertCanNotSeeTableRecords([$noticeOf('Interviews')]);

    expect($page->instance()->getTable()->getFilter('category')->getFormField()->getOptions())->toBe(['Interviews' => 'Interviews', 'Offers' => 'Offers']);
});
