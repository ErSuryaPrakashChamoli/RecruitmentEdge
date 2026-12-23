<?php

namespace App\Services;

use App\Enums\IncentiveAdjustmentType;
use App\Enums\IncentiveCalculationStatus;
use App\Filament\Resources\RecruiterIncentiveCalculations\RecruiterIncentiveCalculationResource;
use App\Models\Employee;
use App\Models\HireSeparation;
use App\Models\RecruiterIncentiveAdjustment;
use App\Models\RecruiterIncentiveCalculation;
use App\Models\User;
use App\Services\Lifecycle\RowLock;
use App\Services\Metrics\MetricPeriod;
use App\Services\Notices\StaffAudience;
use App\Services\Notices\StaffNotices;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The only code path allowed to change an incentive calculation's status, record a payment, or
 * adjust/reverse an amount. Every status change is written atomically with a permanent
 * `recruiter_incentive_approvals` row (Section 27/28) — incentive calculations are financially
 * sensitive and must never be silently overwritten.
 *
 * Paid is reachable only through pay() (which records a RecruiterIncentivePayment) and Reversed
 * only through reverse() (which records the zeroing Reversal adjustment); moveTo() refuses both.
 *
 * Phase 8.9 (P89-DQ-001): every write locks the calculation row and decides on the locked, latest
 * committed status (RowLock), so a double click, two approvers or the matured-release command racing
 * a manual decision can never record two payments, two reversals or a transition from a status the
 * calculation has already left. Staff alerts are sent only after the transaction commits.
 *
 * Retention and attrition (owner, 2026-12-22): what a rule takes back because the hire left is written here too
 * (applySeparationRecoveries()). An incentive whose hire's separation HumIQ has still to approve is not approved or
 * paid until HumIQ decides, and one the rule took back in full is not sent for verification, approved or paid.
 */
class IncentiveApprovalService
{
    private const string CATEGORY = 'Incentives';

    /**
     * @var array<string, array<int, string>>
     */
    private const array ALLOWED_TRANSITIONS = [
        'calculated' => ['pending_verification', 'rejected'],
        'pending_verification' => ['approved', 'rejected'],
        'approved' => ['payable', 'reversed'],
        'payable' => ['paid', 'reversed'],
        'paid' => ['reversed'],
        'rejected' => [],
        'reversed' => [],
    ];

    public function __construct(
        private readonly StaffNotices $notices,
        private readonly StaffAudience $audience,
    ) {}

    /**
     * The plain status transition. Paid and Reversed carry their own financial records and are
     * refused here — use pay() or reverse().
     */
    public function moveTo(
        RecruiterIncentiveCalculation $calculation,
        IncentiveCalculationStatus $to,
        ?Employee $actor = null,
        ?string $remarks = null,
    ): RecruiterIncentiveCalculation {
        if ($to === IncentiveCalculationStatus::Paid) {
            throw new DomainException('An incentive can only be marked Paid by recording a payment.');
        }

        if ($to === IncentiveCalculationStatus::Reversed) {
            throw new DomainException('An incentive can only be reversed through the Reverse action, which records the reversal.');
        }

        return $this->transition($calculation, $to, $actor, $remarks);
    }

    public function submitForVerification(RecruiterIncentiveCalculation $calculation, ?Employee $actor = null, ?string $remarks = null): RecruiterIncentiveCalculation
    {
        return $this->moveTo($calculation, IncentiveCalculationStatus::PendingVerification, $actor, $remarks);
    }

    public function approve(RecruiterIncentiveCalculation $calculation, ?Employee $actor = null, ?string $remarks = null): RecruiterIncentiveCalculation
    {
        $this->guardNotBeneficiary($calculation, $actor, 'approve');

        return $this->moveTo($calculation, IncentiveCalculationStatus::Approved, $actor, $remarks);
    }

    public function markPayable(RecruiterIncentiveCalculation $calculation, ?Employee $actor = null, ?string $remarks = null): RecruiterIncentiveCalculation
    {
        $this->guardNotBeneficiary($calculation, $actor, 'mark payable');

        return $this->moveTo($calculation, IncentiveCalculationStatus::Payable, $actor, $remarks);
    }

    public function reject(RecruiterIncentiveCalculation $calculation, string $remarks, ?Employee $actor = null): RecruiterIncentiveCalculation
    {
        if (blank($remarks)) {
            throw new DomainException('Remarks are required to reject an incentive.');
        }

        return $this->moveTo($calculation, IncentiveCalculationStatus::Rejected, $actor, $remarks);
    }

    /**
     * Phase 8.10 (P810-SEC-008): separation of duties. Whoever earns an incentive (the recruiter or
     * the referring employee) never approves, marks payable, adjusts or pays it. Rejecting or
     * reversing one's own incentive only lowers it and stays allowed. System runs (no actor) are
     * unaffected. RecruiterIncentiveCalculationPolicy hides the same actions.
     */
    private function guardNotBeneficiary(RecruiterIncentiveCalculation $calculation, ?Employee $actor, string $action): void
    {
        if ($actor !== null && (int) $actor->id === (int) $calculation->employee_id) {
            throw new DomainException("You cannot {$action} your own incentive; another approver must.");
        }
    }

    /**
     * Writes the first trail row for a freshly created calculation (no previous status). Called by
     * RecruiterIncentiveCalculator inside the same transaction that creates the row.
     */
    public function recordCalculated(RecruiterIncentiveCalculation $calculation, ?Employee $actor = null, string $remarks = 'Incentive calculated'): RecruiterIncentiveCalculation
    {
        $calculation->approvals()->create([
            'from_status' => null,
            'to_status' => $calculation->status,
            'changed_by' => $actor?->id,
            'remarks' => $remarks,
        ]);

        return $calculation;
    }

    /**
     * A recalculation may only move a calculation between Calculated and Pending Verification
     * (e.g. a retention hold that now applies, or no longer does). Unlike moveTo() this permits
     * Pending Verification -> Calculated, because it is a system re-derivation rather than a user
     * decision — but it is still written to the trail. A no-op when the status is unchanged.
     */
    public function applyRecalculatedStatus(
        RecruiterIncentiveCalculation $calculation,
        IncentiveCalculationStatus $to,
        ?Employee $actor = null,
    ): RecruiterIncentiveCalculation {
        $recalculable = [IncentiveCalculationStatus::Calculated, IncentiveCalculationStatus::PendingVerification];

        return DB::transaction(function () use ($calculation, $to, $actor, $recalculable): RecruiterIncentiveCalculation {
            RowLock::fresh($calculation);
            $from = $calculation->status;

            if (! in_array($from, $recalculable, true) || ! in_array($to, $recalculable, true)) {
                throw new DomainException("A recalculation cannot move an incentive from {$from->label()} to {$to->label()}.");
            }

            if ($from === $to) {
                return $calculation;
            }

            $calculation->forceFill(['status' => $to])->save();

            $calculation->approvals()->create([
                'from_status' => $from,
                'to_status' => $to,
                'changed_by' => $actor?->id,
                'remarks' => $to === IncentiveCalculationStatus::Calculated
                    ? 'Recalculated: retention hold applies'
                    : 'Recalculated: retention hold no longer applies',
            ]);

            DB::afterCommit(fn () => $this->notifyStatusChange($calculation, $to, $actor));

            return $calculation;
        });
    }

    private function transition(
        RecruiterIncentiveCalculation $calculation,
        IncentiveCalculationStatus $to,
        ?Employee $actor,
        ?string $remarks,
    ): RecruiterIncentiveCalculation {
        return DB::transaction(function () use ($calculation, $to, $actor, $remarks): RecruiterIncentiveCalculation {
            RowLock::fresh($calculation);
            $from = $calculation->status;

            if (! in_array($to->value, self::ALLOWED_TRANSITIONS[$from->value], true)) {
                throw new DomainException("Cannot move an incentive calculation from {$from->label()} to {$to->label()}.");
            }

            if ($to === IncentiveCalculationStatus::PendingVerification && $calculation->retention_due_at?->toDateString() > MetricPeriod::now()->toDateString()) {
                throw new DomainException("This incentive is on a retention hold until {$calculation->retention_due_at->format('d M Y')}.");
            }

            $this->guardHireStillCounts($calculation, $to);

            $calculation->forceFill(['status' => $to])->save();

            $calculation->approvals()->create([
                'from_status' => $from,
                'to_status' => $to,
                'changed_by' => $actor?->id,
                'remarks' => $remarks,
            ]);

            DB::afterCommit(fn () => $this->notifyStatusChange($calculation, $to, $actor, $remarks));

            return $calculation;
        });
    }

    /**
     * The hire left: an incentive the rule took back in full has nothing to pay, and one whose separation HumIQ has
     * still to approve waits for HumIQ's decision before it is approved or paid.
     */
    private function guardHireStillCounts(RecruiterIncentiveCalculation $calculation, IncentiveCalculationStatus $to): void
    {
        $paying = [IncentiveCalculationStatus::Approved, IncentiveCalculationStatus::Payable, IncentiveCalculationStatus::Paid];

        if ($calculation->isForfeited() && ($to === IncentiveCalculationStatus::PendingVerification || in_array($to, $paying, true))) {
            throw new DomainException('Nothing is left to pay on this incentive: '.rtrim((string) $calculation->recovery_note, '.').'. Reject it, or reverse it if it was approved.');
        }

        if (in_array($to, $paying, true) && ($waiting = $calculation->waitingSeparation()) !== null) {
            throw new DomainException("This incentive waits for HumIQ: separation {$waiting->reference} says the hire left after {$waiting->days_served} days. It can be approved or paid once HumIQ's HR has decided.");
        }
    }

    /**
     * Owner, 2026-12-22: what the rule's retention or attrition clause takes back because the hire left, one entry per
     * separation of the hire. Each separation's recoveries are brought to `percent` % of what the incentive is worth
     * without them (0 gives back what it took: the separation was withdrawn or turned down, or the last working day
     * moved past the clause), as Recovery adjustments naming the separation, so the figure always follows the
     * separation as it stands. A Rejected or Reversed incentive pays nothing and is left alone. The earner is told;
     * whoever pays is told when a paid incentive is lowered, as the money is then to be recovered.
     *
     * @param  list<array{separation: HireSeparation, percent: float, reason: string, note: ?string}>  $recoveries
     */
    public function applySeparationRecoveries(RecruiterIncentiveCalculation $calculation, array $recoveries): RecruiterIncentiveCalculation
    {
        return DB::transaction(function () use ($calculation, $recoveries): RecruiterIncentiveCalculation {
            RowLock::fresh($calculation);

            if (in_array($calculation->status, [IncentiveCalculationStatus::Rejected, IncentiveCalculationStatus::Reversed], true)) {
                return $calculation;
            }

            $share = null;
            $note = null;

            foreach ($recoveries as $recovery) {
                $separationId = (int) $recovery['separation']->id;
                $percent = (float) $recovery['percent'];

                // Locking reads: the latest committed adjustments, whatever snapshot an outer transaction holds.
                $taken = (float) $calculation->adjustments()->where('hire_separation_id', $separationId)->sharedLock()->sum('amount_delta');
                $worth = (float) $calculation->amount + (float) $calculation->adjustments()
                    ->where(fn ($query) => $query->whereNull('hire_separation_id')->orWhere('hire_separation_id', '!=', $separationId))
                    ->sharedLock()
                    ->sum('amount_delta');
                $target = -round(max(0.0, $worth) * $percent / 100, 2);
                $delta = round($target - $taken, 2);

                if ($percent > 0 && $percent >= (float) ($share ?? 0)) {
                    $share = $percent;
                    $note = $recovery['note'];
                }

                if (abs($delta) < 0.01) {
                    continue;
                }

                $adjustment = $calculation->adjustments()->create([
                    'hire_separation_id' => $separationId,
                    'adjustment_type' => IncentiveAdjustmentType::Recovery,
                    'amount_delta' => $delta,
                    'reason' => ($taken !== 0.0 && $target !== 0.0 ? 'Corrected: ' : '').$recovery['reason'],
                    'created_by' => null,
                ]);

                DB::afterCommit(fn () => $this->notifyRecovery($calculation, $adjustment));
            }

            $calculation->forceFill([
                'recovery_percent' => $share,
                'recovery_note' => $note !== null ? mb_substr($note, 0, 255) : null,
            ])->save();

            return $calculation;
        });
    }

    private function notifyRecovery(RecruiterIncentiveCalculation $calculation, RecruiterIncentiveAdjustment $adjustment): void
    {
        $delta = (float) $adjustment->amount_delta;
        $amount = ClientCurrency::format(abs($delta));
        $candidate = $calculation->candidate?->full_name;

        $this->notices->tell(
            [$calculation->employee?->user],
            self::CATEGORY,
            $delta < 0 ? 'Incentive taken back' : 'Incentive given back',
            "{$amount} of your incentive for {$candidate} is ".($delta < 0 ? 'taken back' : 'given back').". {$adjustment->reason}",
            $delta < 0 ? 'danger' : 'success',
            $calculation,
            "incentive-recovery-{$adjustment->id}",
        );

        if ($delta < 0 && $calculation->status === IncentiveCalculationStatus::Paid) {
            $this->notices->tell(
                $this->audience->withPermission('incentives.pay')->filter(fn (User $user): bool => $user->can('pay', $calculation)),
                self::CATEGORY,
                'Paid incentive to recover',
                "{$calculation->employee?->fullName()} was paid an incentive for {$candidate}, who has left: {$amount} is to be recovered. {$adjustment->reason}",
                'warning',
                $calculation,
                "incentive-recover-{$adjustment->id}",
                alsoByEmail: true,
            );
        }
    }

    /**
     * The earner hears of each decision on their incentive. Whoever approves or pays hears once a day that something is
     * waiting, however many incentives there are.
     */
    private function notifyStatusChange(RecruiterIncentiveCalculation $calculation, IncentiveCalculationStatus $to, ?Employee $actor, ?string $remarks = null): void
    {
        $incentive = "Your incentive for {$calculation->candidate?->full_name}";

        $news = match ($to) {
            IncentiveCalculationStatus::PendingVerification => ['Incentive pending verification', "{$incentive} is ready for verification.", 'info'],
            IncentiveCalculationStatus::Approved => ['Incentive approved', "{$incentive} has been approved.", 'success'],
            IncentiveCalculationStatus::Rejected => ['Incentive rejected', "{$incentive} was rejected.".StaffNotices::reason($remarks), 'danger'],
            IncentiveCalculationStatus::Paid => ['Incentive paid', "{$incentive} has been paid.", 'success'],
            IncentiveCalculationStatus::Reversed => ['Incentive reversed', "{$incentive} was reversed.".StaffNotices::reason($remarks), 'danger'],
            default => null,
        };

        if ($news !== null) {
            [$title, $body, $color] = $news;
            $change = (int) $calculation->approvals()->reorder()->max('id');
            $this->notices->tell([$calculation->employee?->user], self::CATEGORY, $title, $body, $color, $calculation, "incentive-{$calculation->id}-{$change}", $actor?->user?->id);
        }

        match ($to) {
            IncentiveCalculationStatus::PendingVerification => $this->askToDecide($calculation, $to, 'incentives.approve', 'approve', 'Incentives waiting for your approval', 'Incentives became ready for approval today. Open the list to approve or reject them.', $actor),
            IncentiveCalculationStatus::Payable => $this->askToDecide($calculation, $to, 'incentives.pay', 'pay', 'Incentives ready to be paid', 'Incentives became payable today. Open the list to record the payments.', $actor),
            default => null,
        };
    }

    private function askToDecide(RecruiterIncentiveCalculation $calculation, IncentiveCalculationStatus $status, string $permission, string $ability, string $title, string $body, ?Employee $actor): void
    {
        $this->notices->tell(
            $this->audience->withPermission($permission)->filter(fn (User $user): bool => $user->can($ability, $calculation)),
            self::CATEGORY,
            $title,
            $body,
            'warning',
            RecruiterIncentiveCalculationResource::getUrl('index', ['filters' => ['status' => ['value' => $status->value]]]),
            "incentives-{$status->value}-".MetricPeriod::now()->toDateString(),
            $actor?->user?->id,
            alsoByEmail: true,
        );
    }

    /**
     * @return array<int, IncentiveCalculationStatus>
     */
    public function allowedNextStatuses(RecruiterIncentiveCalculation $calculation): array
    {
        return array_map(IncentiveCalculationStatus::from(...), self::ALLOWED_TRANSITIONS[$calculation->status->value]);
    }

    /**
     * The only way to reach Paid: records the payment (amount, date, reference) and the Paid trail
     * row in one transaction.
     */
    public function pay(
        RecruiterIncentiveCalculation $calculation,
        float $amount,
        CarbonInterface $paymentDate,
        ?string $reference = null,
        ?Employee $actor = null,
        ?string $remarks = null,
    ): RecruiterIncentiveCalculation {
        if ($amount <= 0) {
            throw new DomainException('The payment amount must be greater than zero.');
        }

        if (blank($reference)) {
            throw new DomainException('A payment reference is required to record a payment.');
        }

        $this->guardNotBeneficiary($calculation, $actor, 'pay');

        return DB::transaction(function () use ($calculation, $amount, $paymentDate, $reference, $actor, $remarks): RecruiterIncentiveCalculation {
            // A second "Record payment" (double click, two payers) waits here and then finds Paid.
            RowLock::fresh($calculation);

            if ($calculation->status !== IncentiveCalculationStatus::Payable) {
                throw new DomainException('Only a Payable incentive can be paid.');
            }

            $calculation->payments()->create([
                'amount' => $amount,
                'payment_date' => $paymentDate->toDateString(),
                'payment_reference' => $reference,
                'paid_by' => $actor?->id,
                'remarks' => $remarks,
            ]);

            return $this->transition($calculation, IncentiveCalculationStatus::Paid, $actor, $remarks ?? "Payment recorded (ref. {$reference})");
        });
    }

    /**
     * Adds a correction that changes the effective amount without touching the original
     * calculation (Section 28) — usable at any point in the lifecycle.
     */
    public function adjust(RecruiterIncentiveCalculation $calculation, float $amountDelta, string $reason, ?Employee $actor = null): RecruiterIncentiveCalculation
    {
        $this->guardNotBeneficiary($calculation, $actor, 'adjust');

        return DB::transaction(function () use ($calculation, $amountDelta, $reason, $actor): RecruiterIncentiveCalculation {
            // Serialised with reverse(): a reversal always zeroes every adjustment committed before it.
            RowLock::fresh($calculation);

            $adjustment = $calculation->adjustments()->create([
                'adjustment_type' => IncentiveAdjustmentType::Correction,
                'amount_delta' => $amountDelta,
                'reason' => $reason,
                'created_by' => $actor?->id,
            ]);

            DB::afterCommit(fn () => $this->notices->tell(
                [$calculation->employee?->user],
                self::CATEGORY,
                'Incentive adjusted',
                "Your incentive for {$calculation->candidate?->full_name} was ".($amountDelta < 0 ? 'lowered' : 'raised').'.'.StaffNotices::reason($reason),
                $amountDelta < 0 ? 'warning' : 'info',
                $calculation,
                "incentive-adjusted-{$adjustment->id}",
                $actor?->user?->id,
            ));

            return $calculation;
        });
    }

    /**
     * Fully reverses a calculation (e.g. the candidate later became invalid for incentive
     * purposes) by zeroing out its net effective amount via an attributed Reversal adjustment and
     * moving it to Reversed — the original calculation and approval/payment history are never
     * deleted.
     */
    public function reverse(RecruiterIncentiveCalculation $calculation, string $reason, ?Employee $actor = null): RecruiterIncentiveCalculation
    {
        if (blank($reason)) {
            throw new DomainException('Remarks are required to reverse an incentive.');
        }

        return DB::transaction(function () use ($calculation, $reason, $actor): RecruiterIncentiveCalculation {
            // A second reversal waits here and then finds Reversed, so it never writes a second
            // zeroing adjustment.
            RowLock::fresh($calculation);

            if (! in_array(IncentiveCalculationStatus::Reversed->value, self::ALLOWED_TRANSITIONS[$calculation->status->value], true)) {
                throw new DomainException("Cannot reverse an incentive that is {$calculation->status->label()}.");
            }

            // Locking read: the latest committed adjustments, whatever snapshot an outer
            // transaction holds (the same figure as effectiveAmount()).
            $effective = (float) $calculation->amount + (float) $calculation->adjustments()->sharedLock()->sum('amount_delta');

            $calculation->adjustments()->create([
                'adjustment_type' => IncentiveAdjustmentType::Reversal,
                'amount_delta' => -$effective,
                'reason' => $reason,
                'created_by' => $actor?->id,
            ]);

            return $this->transition($calculation, IncentiveCalculationStatus::Reversed, $actor, $reason);
        });
    }

    /**
     * Moves every Calculated incentive whose retention period has now elapsed into
     * PendingVerification (Section 26/36 — "retention period completed and incentive now
     * payable"). Intended to run on a schedule; see the `incentives:release-matured` command.
     */
    public function releaseMatured(): int
    {
        // A hire who left inside the retention period earned nothing: theirs stays out (reject it).
        $due = RecruiterIncentiveCalculation::query()
            ->where('status', IncentiveCalculationStatus::Calculated)
            ->notForfeited()
            ->whereNotNull('retention_due_at')
            ->whereDate('retention_due_at', '<=', MetricPeriod::now()->toDateString())
            ->get();

        // Phase 8.7 (D8.7-011): one calculation that cannot move never stops the others.
        $released = 0;

        foreach ($due as $calculation) {
            try {
                $this->moveTo($calculation, IncentiveCalculationStatus::PendingVerification, remarks: 'Retention period completed');
                $released++;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $released;
    }
}
