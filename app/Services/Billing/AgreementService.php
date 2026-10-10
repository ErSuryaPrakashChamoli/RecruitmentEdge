<?php

namespace App\Services\Billing;

use App\Enums\AgreementRenewal;
use App\Enums\AgreementStatus;
use App\Enums\BillingInterval;
use App\Enums\PlanStatus;
use App\Enums\PlanVersionStatus;
use App\Enums\PlatformCapability;
use App\Enums\SubscriptionStatus;
use App\Enums\TenantStatus;
use App\Models\AuditLog;
use App\Models\BillingAgreement;
use App\Models\BillingPrice;
use App\Models\BillingSubscription;
use App\Models\PlanVersion;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Platform\Commercial\PlatformOperatorGate;
use App\Services\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Programme Phase 2 (PB-006, decision PD-03): a customer's negotiated deal, kept apart from the
 * catalog. Sales proposes (agreements.propose); someone else approves (agreements.approve — the
 * proposer never approves their own unless billing.agreements.second_approver is off); from its start
 * date it is in force and SubscriptionService bills its terms. The catalog price is never changed and
 * no issued invoice is rewritten: a new amount bills from the next period.
 *
 * Rules:
 * - one agreement awaiting a decision or its start per tenant; one in force (is_current);
 * - terms are fixed once proposed — an amendment is a new agreement that supersedes the one in force;
 * - a start date is today or later (UTC dates); an end date, if any, is after it;
 * - the live subscription must be offline-billed and in the same currency and interval;
 * - at the end of the term: AutoRenew keeps billing the same terms; Expire ends the agreement and
 *   cancels the subscription at the end of its paid period.
 *
 * Lock order: tenant (BillingLock) → agreements → subscription. Audited in the tenant's stream.
 */
class AgreementService
{
    public function __construct(private readonly SubscriptionService $subscriptions) {}

    /**
     * @param  array{reference: string, currency: string, interval: string, amount?: ?string, discount_percent?: ?string, payment_terms_days?: ?int, starts_on: string, ends_on?: ?string, renewal: string, notice_days?: ?int, notes?: ?string}  $terms
     */
    public function propose(Tenant $tenant, PlanVersion $version, array $terms, string $reason, ?User $operator = null): BillingAgreement
    {
        PlatformOperatorGate::assert($operator, PlatformCapability::AgreementsPropose);
        $reason = self::reason($reason);
        $values = $this->validated($version, $terms);

        try {
            return TenantContext::current()->run($tenant, fn (): BillingAgreement => DB::transaction(function () use ($tenant, $values, $reason, $operator): BillingAgreement {
                $locked = BillingLock::tenant((int) $tenant->getKey());

                if (in_array($locked->status, [TenantStatus::Provisioning, TenantStatus::Cancelled, TenantStatus::DeletionPending, TenantStatus::Deleted], true)) {
                    throw new DomainException("A {$locked->status->label()} tenant cannot take an agreement.");
                }

                $pending = BillingAgreement::query()->whereIn('status', [AgreementStatus::Proposed->value, AgreementStatus::Approved->value])->lockForUpdate()->first();

                if ($pending !== null) {
                    throw new DomainException("Agreement {$pending->reference} is still {$pending->status->label()}: withdraw it before proposing another.");
                }

                $agreement = new BillingAgreement([...$values, 'status' => AgreementStatus::Proposed, 'proposal_reason' => $reason, 'proposed_by' => $operator?->getKey(), 'proposed_at' => now()]);
                SubscriptionService::assertCanTake(BillingSubscription::query()->where('is_live', true)->first(), $agreement);
                $agreement->save();

                AuditLog::record($agreement, 'agreement_proposed', null, self::describe($agreement) + ['by_user_id' => $operator?->getKey()], $reason);
                Log::notice('platform.agreement_proposed', ['tenant_id' => $tenant->getKey(), 'agreement_id' => $agreement->id]);

                return $agreement;
            }));
        } catch (UniqueConstraintViolationException) {
            throw new DomainException("This tenant already has an agreement with the reference \"{$values['reference']}\".");
        }
    }

    /**
     * A second person approves: the agreement is in force at once when it starts today or earlier,
     * otherwise from its start date (billing:sweep).
     */
    public function approve(BillingAgreement $agreement, string $reason, ?User $approver = null): BillingAgreement
    {
        PlatformOperatorGate::assert($approver, PlatformCapability::AgreementsApprove);
        $reason = self::reason($reason);

        return $this->decide($agreement, function (BillingAgreement $locked, Tenant $tenant) use ($reason, $approver): BillingAgreement {
            if ($locked->status !== AgreementStatus::Proposed) {
                throw new DomainException("Agreement {$locked->reference} is {$locked->status->label()}: only a proposal can be approved.");
            }

            if ($approver !== null && (int) $locked->proposed_by === (int) $approver->getKey() && (bool) config('billing.agreements.second_approver', true)) {
                throw new DomainException('Someone other than the proposer must approve an agreement.');
            }

            SubscriptionService::assertCanTake(BillingSubscription::query()->where('is_live', true)->lockForUpdate()->first(), $locked);
            $locked->forceFill(['status' => AgreementStatus::Approved, 'decided_by' => $approver?->getKey(), 'decided_at' => now(), 'decision_reason' => $reason])->save();
            AuditLog::record($locked, 'agreement_approved', ['status' => AgreementStatus::Proposed->value], ['status' => AgreementStatus::Approved->value, 'self_approved' => $approver !== null && (int) $locked->proposed_by === (int) $approver->getKey(), 'by_user_id' => $approver?->getKey()], $reason);

            return $locked->starts_on->lte(today()) ? $this->activate($tenant, $locked) : $locked;
        });
    }

    public function reject(BillingAgreement $agreement, string $reason, ?User $approver = null): BillingAgreement
    {
        PlatformOperatorGate::assert($approver, PlatformCapability::AgreementsApprove);
        $reason = self::reason($reason);

        return $this->decide($agreement, function (BillingAgreement $locked) use ($reason, $approver): BillingAgreement {
            if ($locked->status !== AgreementStatus::Proposed) {
                throw new DomainException("Agreement {$locked->reference} is {$locked->status->label()}: only a proposal can be rejected.");
            }

            $locked->forceFill(['status' => AgreementStatus::Rejected, 'decided_by' => $approver?->getKey(), 'decided_at' => now(), 'decision_reason' => $reason, 'ended_at' => now()])->save();
            AuditLog::record($locked, 'agreement_rejected', ['status' => AgreementStatus::Proposed->value], ['status' => AgreementStatus::Rejected->value, 'by_user_id' => $approver?->getKey()], $reason);

            return $locked;
        });
    }

    /**
     * Withdraws a proposal, or an approved agreement that has not started.
     */
    public function withdraw(BillingAgreement $agreement, string $reason, ?User $operator = null): BillingAgreement
    {
        PlatformOperatorGate::assert($operator, PlatformCapability::AgreementsPropose);
        $reason = self::reason($reason);

        return $this->decide($agreement, function (BillingAgreement $locked) use ($reason, $operator): BillingAgreement {
            if (! $locked->status->isPending()) {
                throw new DomainException("Agreement {$locked->reference} is {$locked->status->label()}: only one that has not started can be withdrawn.");
            }

            $from = $locked->status->value;
            $locked->forceFill(['status' => AgreementStatus::Withdrawn, 'ended_at' => now()])->save();
            AuditLog::record($locked, 'agreement_withdrawn', ['status' => $from], ['status' => AgreementStatus::Withdrawn->value, 'by_user_id' => $operator?->getKey()], $reason);

            return $locked;
        });
    }

    /**
     * The passage of time for the current tenant (billing:sweep): approved agreements whose start
     * date has come are put in force; agreements set to expire whose term has ended are ended and the
     * subscription is cancelled at the end of its paid period.
     *
     * @return list<string>
     */
    public function advance(): array
    {
        $tenantId = TenantContext::current()->requireId();
        $changed = [];

        foreach (BillingAgreement::query()->where('status', AgreementStatus::Approved->value)->whereDate('starts_on', '<=', today())->orderBy('id')->pluck('id') as $id) {
            $changed[] = DB::transaction(function () use ($tenantId, $id): string {
                $tenant = BillingLock::tenant($tenantId);
                $locked = BillingAgreement::query()->whereKey($id)->lockForUpdate()->firstOrFail();

                return $locked->status === AgreementStatus::Approved ? "agreement {$this->activate($tenant, $locked)->reference} in force" : "agreement {$locked->reference} unchanged";
            });
        }

        $ending = BillingAgreement::query()->where('is_current', true)->where('renewal', AgreementRenewal::Expire->value)->whereNotNull('ends_on')->whereDate('ends_on', '<', today())->value('id');

        if ($ending !== null) {
            $changed[] = DB::transaction(function () use ($tenantId, $ending): string {
                BillingLock::tenant($tenantId);
                $locked = BillingAgreement::query()->whereKey($ending)->lockForUpdate()->firstOrFail();

                return $locked->status === AgreementStatus::Active ? $this->expire($locked) : "agreement {$locked->reference} unchanged";
            });
        }

        return $changed;
    }

    /**
     * Inside a transaction with the tenant locked: supersedes the agreement in force, if any, and
     * bills this one.
     */
    private function activate(Tenant $tenant, BillingAgreement $agreement): BillingAgreement
    {
        $current = BillingAgreement::query()->where('is_current', true)->lockForUpdate()->first();

        if ($current !== null) {
            $current->forceFill(['status' => AgreementStatus::Superseded, 'is_current' => null, 'ended_at' => now()])->save();
            AuditLog::record($current, 'agreement_superseded', ['status' => AgreementStatus::Active->value], ['status' => AgreementStatus::Superseded->value, 'superseded_by' => $agreement->id]);
        }

        $agreement->forceFill(['status' => AgreementStatus::Active, 'is_current' => true, 'activated_at' => now(), 'supersedes_id' => $current?->id])->save();
        $subscription = $this->subscriptions->applyAgreement($tenant, $agreement);
        AuditLog::record($agreement, 'agreement_activated', ['status' => AgreementStatus::Approved->value], ['status' => AgreementStatus::Active->value, 'supersedes_id' => $current?->id, 'subscription_id' => $subscription->id]);
        Log::notice('platform.agreement_activated', ['tenant_id' => $tenant->getKey(), 'agreement_id' => $agreement->id, 'subscription_id' => $subscription->id]);

        return $agreement;
    }

    private function expire(BillingAgreement $agreement): string
    {
        $agreement->forceFill(['status' => AgreementStatus::Expired, 'is_current' => null, 'ended_at' => now()])->save();
        AuditLog::record($agreement, 'agreement_expired', ['status' => AgreementStatus::Active->value], ['status' => AgreementStatus::Expired->value, 'ends_on' => $agreement->ends_on->toDateString()]);

        $live = BillingSubscription::query()->where('is_live', true)->where('billing_agreement_id', $agreement->id)->first();

        if ($live !== null && in_array($live->status, [SubscriptionStatus::Active, SubscriptionStatus::Trialing], true)) {
            $this->subscriptions->cancelForPlatform($live, "Agreement {$agreement->reference} ended on {$agreement->ends_on->toDateString()} and does not renew");
        }

        return "agreement {$agreement->reference} expired";
    }

    /**
     * @param  callable(BillingAgreement, Tenant): BillingAgreement  $decision
     */
    private function decide(BillingAgreement $agreement, callable $decision): BillingAgreement
    {
        return TenantContext::current()->run((int) $agreement->tenant_id, fn (): BillingAgreement => DB::transaction(function () use ($agreement, $decision): BillingAgreement {
            $tenant = BillingLock::tenant((int) $agreement->tenant_id);
            $locked = BillingAgreement::query()->whereKey($agreement->getKey())->lockForUpdate()->firstOrFail();

            return $decision($locked, $tenant);
        }));
    }

    /**
     * The proposal's terms, checked and in stored form. Exactly one of amount (the negotiated amount
     * per interval) or discount_percent (off the current catalog price, up to two decimals) is given.
     *
     * @param  array<string, mixed>  $terms
     * @return array<string, mixed>
     */
    private function validated(PlanVersion $version, array $terms): array
    {
        $reference = trim((string) ($terms['reference'] ?? ''));
        $version->loadMissing('plan');
        $currency = strtoupper(trim((string) ($terms['currency'] ?? '')));
        $interval = BillingInterval::tryFrom((string) ($terms['interval'] ?? ''));
        $renewal = AgreementRenewal::tryFrom((string) ($terms['renewal'] ?? ''));

        if ($reference === '' || mb_strlen($reference) > 120) {
            throw new DomainException('An agreement needs its contract reference (at most 120 characters).');
        }

        if ($version->status !== PlanVersionStatus::Published || $version->plan->status === PlanStatus::Retired) {
            throw new DomainException('An agreement needs a published version of a plan that is not retired.');
        }

        if (! array_key_exists($currency, (array) config('billing.currencies')) || $interval === null || $renewal === null) {
            throw new DomainException('An agreement needs a supported currency, a billing interval and a renewal rule.');
        }

        $listMinor = BillingPrice::query()->where('plan_version_id', $version->id)->where('currency', $currency)->where('interval', $interval->value)->where('is_current', true)->value('amount_minor');
        [$amount, $basisPoints] = $this->amount($terms, $currency, $listMinor === null ? null : (int) $listMinor);

        try {
            $startsOn = CarbonImmutable::parse((string) ($terms['starts_on'] ?? ''))->startOfDay();
            $endsOn = filled($terms['ends_on'] ?? null) ? CarbonImmutable::parse((string) $terms['ends_on'])->startOfDay() : null;
        } catch (Throwable) {
            throw new DomainException('The start and end dates must be dates.');
        }

        if ($startsOn->lt(today())) {
            throw new DomainException('An agreement starts today or later: billing never starts in the past.');
        }

        if ($endsOn !== null && $endsOn->lte($startsOn)) {
            throw new DomainException('The end of the term must be after its start.');
        }

        $terms = ['payment_terms_days' => (int) ($terms['payment_terms_days'] ?? 0), 'notice_days' => isset($terms['notice_days']) && $terms['notice_days'] !== '' ? (int) $terms['notice_days'] : null, 'notes' => $terms['notes'] ?? null];

        if ($terms['payment_terms_days'] < 0 || $terms['payment_terms_days'] > 365 || ($terms['notice_days'] !== null && ($terms['notice_days'] < 0 || $terms['notice_days'] > 365))) {
            throw new DomainException('Payment terms and notice are between 0 and 365 days.');
        }

        return [
            'reference' => $reference,
            'plan_version_id' => $version->id,
            'currency' => $currency,
            'interval' => $interval,
            'list_amount_minor' => $listMinor === null ? null : (int) $listMinor,
            'discount_basis_points' => $basisPoints,
            'amount_minor' => $amount->minor,
            'payment_terms_days' => $terms['payment_terms_days'],
            'starts_on' => $startsOn->toDateString(),
            'ends_on' => $endsOn?->toDateString(),
            'renewal' => $renewal,
            'notice_days' => $terms['notice_days'],
            'notes' => filled($terms['notes']) ? mb_substr(trim((string) $terms['notes']), 0, 5000) : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $terms
     * @return array{0: Money, 1: ?int}
     */
    private function amount(array $terms, string $currency, ?int $listMinor): array
    {
        $amount = filled($terms['amount'] ?? null) ? (string) $terms['amount'] : null;
        $percent = filled($terms['discount_percent'] ?? null) ? trim((string) $terms['discount_percent']) : null;

        if (($amount === null) === ($percent === null)) {
            throw new DomainException('Give either the negotiated amount or a discount off the list price, not both.');
        }

        if ($amount !== null) {
            return [Money::parse($amount, $currency), null];
        }

        if ($listMinor === null) {
            throw new DomainException('There is no current list price in this currency and interval to discount: give the negotiated amount instead.');
        }

        if (preg_match('/^(\d{1,3})(?:\.(\d{1,2}))?$/', $percent, $match) !== 1) {
            throw new DomainException('A discount is a percentage with at most two decimals, for example 12.5.');
        }

        $basisPoints = (int) $match[1] * 100 + (int) str_pad($match[2] ?? '0', 2, '0');

        if ($basisPoints < 1 || $basisPoints > 10000) {
            throw new DomainException('A discount is more than 0 % and at most 100 %.');
        }

        // Exact integer arithmetic, rounded half up: list × bp / 10 000 without overflow.
        $discount = intdiv($listMinor, 10000) * $basisPoints + intdiv(($listMinor % 10000) * $basisPoints + 5000, 10000);

        return [Money::of($listMinor - $discount, $currency), $basisPoints];
    }

    /**
     * @return array<string, mixed>
     */
    private static function describe(BillingAgreement $agreement): array
    {
        return [
            'reference' => $agreement->reference,
            'plan_version_id' => $agreement->plan_version_id,
            'amount' => $agreement->money()->decimal(),
            'list_amount' => $agreement->listMoney()?->decimal(),
            'discount_percent' => $agreement->discountPercent(),
            'currency' => $agreement->currency,
            'interval' => $agreement->interval->value,
            'payment_terms_days' => $agreement->payment_terms_days,
            'starts_on' => $agreement->starts_on->toDateString(),
            'ends_on' => $agreement->ends_on?->toDateString(),
            'renewal' => $agreement->renewal->value,
            'notice_days' => $agreement->notice_days,
        ];
    }

    private static function reason(string $reason): string
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new DomainException('A reason is required.');
        }

        return mb_substr($reason, 0, 255);
    }
}
