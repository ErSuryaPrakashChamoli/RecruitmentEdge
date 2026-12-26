<?php

namespace App\Policies;

use App\Enums\SalaryApprovalStatus;
use App\Models\SalaryApproval;
use App\Models\User;
use App\Policies\Concerns\ForbidsDeletion;
use App\Services\SalaryApprovals\SalaryApprovals;

/**
 * Requests to approve a salary. Who approves is the administrator's choice (SalaryApprovalLevels), not a permission, so
 * an approver needs none for the salaries that come to them.
 */
class SalaryApprovalPolicy
{
    use ForbidsDeletion;

    public function __construct(private readonly SalaryApprovals $approvals) {}

    public function viewAny(User $user): bool
    {
        return $this->approvals->concern($user);
    }

    public function view(User $user, SalaryApproval $approval): bool
    {
        return $this->approvals->visibleTo(SalaryApproval::query()->whereKey($approval->id), $user)->exists();
    }

    /**
     * Sent from the offer (OfferPolicy::sendForApproval).
     */
    public function create(User $user): bool
    {
        return false;
    }

    /**
     * Changed only by the levels as they decide.
     */
    public function update(User $user, SalaryApproval $approval): bool
    {
        return false;
    }

    public function decide(User $user, SalaryApproval $approval): bool
    {
        return $this->approvals->mayDecide($user, $approval);
    }

    /**
     * More supporting documents, by whoever manages the offer, while the approvers still read them.
     */
    public function addProofs(User $user, SalaryApproval $approval): bool
    {
        return $approval->status === SalaryApprovalStatus::Pending && $user->can('sendForApproval', $approval->offer);
    }

    /**
     * For whoever manages the offer, until it went out with this salary (SalaryApprovalService::takeBack).
     */
    public function takeBack(User $user, SalaryApproval $approval): bool
    {
        $isOpen = $approval->status === SalaryApprovalStatus::Pending
            || ($approval->status === SalaryApprovalStatus::Approved && $approval->offer_revision_id === null && $approval->offer->termsAreEditable());

        return $isOpen && $user->can('sendForApproval', $approval->offer);
    }
}
