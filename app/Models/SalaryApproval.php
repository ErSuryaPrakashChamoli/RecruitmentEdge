<?php

namespace App\Models;

use App\Enums\SalaryApprovalStatus;
use App\Enums\SalaryApprovalStepStatus;
use App\Models\Casts\StoredJson;
use App\Models\Concerns\BelongsToTenant;
use App\Services\SalaryApprovals\OfferedSalary;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One request to approve the salary of an offer, or of a revision of a released one: the salary as it was sent, as it
 * stands after the levels so far, and those levels in their order. The record of who agreed to what; written only by
 * SalaryApprovals and SalaryApprovalService.
 */
#[Fillable(['offer_id', 'offer_revision_id', 'status', 'note', 'sent_salary', 'salary', 'requested_by', 'closed_by', 'closed_at', 'close_reason'])]
class SalaryApproval extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return [
            'status' => SalaryApprovalStatus::class,
            'sent_salary' => StoredJson::class,
            'salary' => StoredJson::class,
            'closed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Offer, $this>
     */
    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }

    /**
     * The revision this is about, or none for the salary the offer first goes out with.
     *
     * @return BelongsTo<OfferRevision, $this>
     */
    public function revision(): BelongsTo
    {
        return $this->belongsTo(OfferRevision::class, 'offer_revision_id');
    }

    /**
     * @return HasMany<SalaryApprovalStep, $this>
     */
    public function steps(): HasMany
    {
        return $this->hasMany(SalaryApprovalStep::class)->orderBy('position');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    /**
     * The level it is waiting at now.
     */
    public function currentStep(): ?SalaryApprovalStep
    {
        return $this->steps->firstWhere('status', SalaryApprovalStepStatus::Pending);
    }

    /**
     * The salary as it stands now: as it was sent, with what the approvers changed.
     */
    public function current(): OfferedSalary
    {
        return OfferedSalary::fromArray($this->salary);
    }

    public function sent(): OfferedSalary
    {
        return OfferedSalary::fromArray($this->sent_salary);
    }

    /**
     * Whether an approver changed the salary on the way.
     */
    public function isRevised(): bool
    {
        return $this->steps->contains(fn (SalaryApprovalStep $step): bool => $step->changed_salary !== null);
    }
}
