<?php

namespace App\Models;

use App\Enums\AgreementRenewal;
use App\Enums\AgreementStatus;
use App\Enums\BillingInterval;
use App\Models\Concerns\BelongsToTenant;
use App\Services\Billing\Money;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Programme PB-006 (PD-03): one customer's negotiated deal — what they pay (amount, currency,
 * interval; the list price and discount it came from), for which package (a plan version, internal
 * client-specific ones included), from when to when, how it renews and how long they have to pay.
 * Created and moved on only by AgreementService. Its terms never change after it is proposed: only
 * its status, the decision, its dates and the agreement it superseded (known at activation) do.
 * Never deleted.
 */
#[Fillable(['reference', 'plan_version_id', 'currency', 'interval', 'list_amount_minor', 'discount_basis_points', 'amount_minor', 'payment_terms_days', 'starts_on', 'ends_on', 'renewal', 'notice_days', 'status', 'notes', 'proposal_reason', 'proposed_by', 'proposed_at'])]
class BillingAgreement extends Model
{
    use BelongsToTenant;

    private const MUTABLE = ['status', 'is_current', 'supersedes_id', 'decided_by', 'decided_at', 'decision_reason', 'activated_at', 'ended_at', 'updated_at'];

    protected static function booted(): void
    {
        static::updating(function (self $agreement): void {
            if (array_diff(array_keys($agreement->getDirty()), self::MUTABLE) !== []) {
                throw new LogicException('An agreement\'s terms never change: propose an amendment instead.');
            }
        });

        static::deleting(fn () => throw new LogicException('An agreement is never deleted: it is commercial evidence.'));
    }

    protected function casts(): array
    {
        return [
            'interval' => BillingInterval::class,
            'renewal' => AgreementRenewal::class,
            'status' => AgreementStatus::class,
            'list_amount_minor' => 'integer',
            'discount_basis_points' => 'integer',
            'amount_minor' => 'integer',
            'payment_terms_days' => 'integer',
            'notice_days' => 'integer',
            'is_current' => 'boolean',
            'starts_on' => 'date',
            'ends_on' => 'date',
            'proposed_at' => 'datetime',
            'decided_at' => 'datetime',
            'activated_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<PlanVersion, $this>
     */
    public function planVersion(): BelongsTo
    {
        return $this->belongsTo(PlanVersion::class);
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function supersedes(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function proposer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'proposed_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function money(): Money
    {
        return Money::of((int) $this->amount_minor, $this->currency);
    }

    public function listMoney(): ?Money
    {
        return $this->list_amount_minor === null ? null : Money::of((int) $this->list_amount_minor, $this->currency);
    }

    /**
     * The discount as a percentage with two decimals ("12.50"), when the agreement records one.
     */
    public function discountPercent(): ?string
    {
        return $this->discount_basis_points === null ? null : sprintf('%d.%02d', intdiv($this->discount_basis_points, 100), $this->discount_basis_points % 100);
    }
}
