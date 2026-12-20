<?php

namespace App\Services\Platform;

use App\Enums\BillingInterval;
use App\Enums\Entitlement;
use App\Enums\PlanStatus;
use App\Enums\PlatformCapability;
use App\Enums\SubscriptionSource;
use App\Models\AuditLog;
use App\Models\BillingAgreement;
use App\Models\BillingInvoice;
use App\Models\BillingPayment;
use App\Models\BillingPrice;
use App\Models\BillingSubscription;
use App\Models\Plan;
use App\Models\PlanVersion;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Billing\AgreementService;
use App\Services\Billing\InvoiceService;
use App\Services\Billing\Money;
use App\Services\Billing\PaymentService;
use App\Services\Billing\PriceCatalogService;
use App\Services\Billing\SubscriptionService;
use App\Services\Platform\Commercial\EntitlementOverrideService;
use App\Services\Platform\Commercial\PlanAssignmentService;
use App\Services\Platform\Commercial\PlanCatalog;
use App\Services\Platform\Commercial\PlanCatalogService;
use App\Services\Platform\Commercial\PlanUsage;
use App\Services\Platform\Commercial\ProvisioningRequest;
use App\Services\Platform\Commercial\TenantProvisioningService;
use App\Services\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use DomainException;
use InvalidArgumentException;
use Throwable;

/**
 * Platform commercial UI: the platform panel's thin adapter onto the SaaS-3 commercial control
 * plane and the SaaS-4 billing services — the same services the tenants:* and billing:* commands
 * call. It authorises the operator's platform capability, attributes the audit to them and turns
 * UI input into the services' arguments; every rule (state machines, locks, idempotency, audit)
 * stays in the service it calls. Billing records are only ever found inside the tenant the
 * operator is acting on, so an id from another tenant resolves to nothing.
 */
class TenantCommercialService
{
    /**
     * A limit with no ceiling, as the entitlement services take it.
     */
    public const string UNLIMITED = PlanCatalog::UNLIMITED;

    /**
     * The largest number a limit can hold.
     */
    public const int MAX_LIMIT = PlanCatalog::MAX_LIMIT;

    public function __construct(
        private readonly PlatformAuthorization $authorization,
        private readonly TenantProvisioningService $provisioning,
        private readonly PlanAssignmentService $plans,
        private readonly EntitlementOverrideService $overrides,
        private readonly PlanCatalogService $catalog,
        private readonly SubscriptionService $subscriptions,
        private readonly PaymentService $payments,
        private readonly InvoiceService $invoices,
        private readonly PriceCatalogService $prices,
        private readonly AgreementService $agreements,
        private readonly PlatformDirectory $directory,
    ) {}

    /**
     * Provisions a tenant (tenants:provision). Region fields left empty are not passed, so the
     * country's own currency and time zone apply (ProvisioningRequest).
     *
     * @param  array{slug: string, name: string, owner_email: string, owner_name?: ?string, plan: string, trial_days?: ?int, legal_name?: ?string, timezone?: ?string, locale?: ?string, currency?: ?string, country?: ?string}  $input
     */
    public function provision(array $input, User $operator): Tenant
    {
        $this->authorization->authorize($operator, PlatformCapability::TenantsOnboard);

        $arguments = [
            'slug' => trim($input['slug']),
            'name' => trim($input['name']),
            'ownerEmail' => trim($input['owner_email']),
            'planCode' => $input['plan'],
            'trialDays' => $input['trial_days'] ?? null,
            'ownerName' => filled($input['owner_name'] ?? null) ? trim((string) $input['owner_name']) : null,
            'legalName' => filled($input['legal_name'] ?? null) ? trim((string) $input['legal_name']) : null,
        ];

        foreach (['timezone', 'locale', 'currency', 'country'] as $field) {
            if (filled($input[$field] ?? null)) {
                $arguments[$field] = trim((string) $input[$field]);
            }
        }

        $request = new ProvisioningRequest(...$arguments);

        try {
            return AuditLog::asPlatformOperator($operator, fn (): Tenant => $this->provisioning->provision($request, $operator));
        } catch (DomainException $e) {
            throw $e;
        } catch (Throwable) {
            // The service has recorded the failure on the tenant and raised a critical platform event.
            throw new DomainException('Provisioning did not finish. It can be retried with the same details; the failure is under Operations → Events.');
        }
    }

    /**
     * Moves the tenant to the latest published version of a plan (tenants:plan) — an offered plan,
     * or an internal one when the operator chose it as such (tenants:plan --internal).
     */
    public function assignPlan(Tenant $tenant, string $planCode, string $reason, User $operator, bool $allowInternal = false): void
    {
        $this->authorization->authorize($operator, PlatformCapability::TenantsManage);

        AuditLog::asPlatformOperator($operator, fn () => $this->plans->assign($tenant, $this->plans->latestVersion($planCode), 'platform', $reason, $operator, allowInternal: $allowInternal));
    }

    /**
     * Sets every entitlement of the tenant at once: a value equal to the plan's follows the plan, any
     * other value becomes an override (EntitlementOverrideService::apply).
     *
     * @param  array<string, bool|int|string>  $values  registry key => true/false for a feature; an integer or self::UNLIMITED for a limit
     * @return array{set: list<Entitlement>, removed: list<Entitlement>}
     */
    public function customiseEntitlements(Tenant $tenant, array $values, string $reason, ?CarbonInterface $endsAt, User $operator): array
    {
        $this->authorization->authorize($operator, PlatformCapability::TenantsManage);

        return AuditLog::asPlatformOperator($operator, fn (): array => $this->overrides->apply($tenant, $values, $reason, $endsAt, $operator));
    }

    /**
     * Creates a plan with its v1 (Plan catalog → Create plan).
     *
     * @param  array<string, bool|int|string>  $values  registry key => true/false for a feature; an integer or self::UNLIMITED for a limit
     */
    public function createPlan(string $code, string $name, ?string $description, PlanStatus $status, array $values, ?string $notes, User $operator): PlanVersion
    {
        $this->authorization->authorize($operator, PlatformCapability::CommercialManage);

        return AuditLog::asPlatformOperator($operator, fn (): PlanVersion => $this->catalog->create($code, $name, $description, $status, $values, $notes, $operator));
    }

    /**
     * Publishes a plan's next version (Plan catalog → Publish new version). Nobody moves to it.
     *
     * @param  array<string, bool|int|string>  $values  registry key => true/false for a feature; an integer or self::UNLIMITED for a limit
     */
    public function publishPlanVersion(string $code, array $values, ?string $notes, User $operator): PlanVersion
    {
        $this->authorization->authorize($operator, PlatformCapability::CommercialManage);

        return AuditLog::asPlatformOperator($operator, fn (): PlanVersion => $this->catalog->publish($code, $values, $notes, $operator));
    }

    public function updatePlan(string $code, string $name, ?string $description, PlanStatus $status, User $operator): void
    {
        $this->authorization->authorize($operator, PlatformCapability::CommercialManage);

        AuditLog::asPlatformOperator($operator, fn () => $this->catalog->update($code, $name, $description, $status, $operator));
    }

    /**
     * Why a plan cannot be deleted (empty: it can) — the deletion's own checks, read without locks,
     * for the catalog page. PlanCatalogService::delete checks again, under its locks.
     *
     * @return list<string>
     */
    public function planDeletionBlockers(Plan $plan): array
    {
        return PlanUsage::blockers($plan);
    }

    /**
     * Deletes a plan nothing has ever used (PlanCatalogService::delete decides). The operator types
     * the plan's code to confirm.
     */
    public function deletePlan(string $code, string $confirmation, string $reason, User $operator): void
    {
        $this->authorization->authorize($operator, PlatformCapability::CommercialManage);

        if (trim($confirmation) !== $code) {
            throw new DomainException("Type the plan's code ({$code}) to confirm the deletion.");
        }

        AuditLog::asPlatformOperator($operator, fn () => $this->catalog->delete($code, $reason, $operator));
    }

    public function retirePlanVersion(int $versionId, User $operator): void
    {
        $this->authorization->authorize($operator, PlatformCapability::CommercialManage);

        AuditLog::asPlatformOperator($operator, fn () => $this->catalog->retire($versionId, $operator));
    }

    /**
     * Publishes what a plan version costs in one currency and interval (billing:price). A new amount
     * replaces the current price for new subscriptions; subscriptions keep the price they bought,
     * and the same amount again returns the current price unchanged.
     */
    public function publishPrice(PlanVersion $version, string $amount, string $currency, string $interval, User $operator): BillingPrice
    {
        $this->authorization->authorize($operator, PlatformCapability::CommercialManage);

        $billingInterval = BillingInterval::tryFrom($interval) ?? throw new DomainException('The interval is month or year.');

        return AuditLog::asPlatformOperator($operator, fn (): BillingPrice => $this->prices->publish($version, $this->money($amount, $currency), $billingInterval, $operator));
    }

    /**
     * Sets a per-tenant entitlement override (tenants:entitlement): true/false for a feature, an
     * integer or self::UNLIMITED for a limit.
     */
    public function setOverride(Tenant $tenant, Entitlement $entitlement, bool|int|string $value, string $reason, ?CarbonInterface $endsAt, User $operator): void
    {
        $this->authorization->authorize($operator, PlatformCapability::TenantsManage);

        AuditLog::asPlatformOperator($operator, fn () => $this->overrides->set($tenant, $entitlement, $value, $reason, $endsAt, $operator));
    }

    public function removeOverride(Tenant $tenant, Entitlement $entitlement, string $reason, User $operator): void
    {
        $this->authorization->authorize($operator, PlatformCapability::TenantsManage);
        $this->requireReason($reason);

        AuditLog::asPlatformOperator($operator, fn () => $this->overrides->remove($tenant, $entitlement, $reason, $operator));
    }

    /**
     * Subscribes the tenant (billing:subscription subscribe), billed manually at a current price or
     * under a contract. Provider billing starts with the payment provider, not here.
     *
     * @param  array{price_id?: ?int, plan?: ?string, amount?: ?string, currency?: ?string, interval?: ?string, contract_reference?: ?string}  $terms
     */
    public function subscribe(Tenant $tenant, SubscriptionSource $source, array $terms, string $reason, User $operator): BillingSubscription
    {
        $this->authorization->authorize($operator, PlatformCapability::CommercialManage);

        if ($source === SubscriptionSource::Provider) {
            throw new DomainException('Provider billing is started through the payment provider, not from the platform panel.');
        }

        if ($source === SubscriptionSource::Manual) {
            return AuditLog::asPlatformOperator($operator, fn (): BillingSubscription => $this->subscriptions->subscribe($tenant, $source, $reason, $operator, price: $this->currentPrice((int) ($terms['price_id'] ?? 0))));
        }

        $interval = BillingInterval::tryFrom((string) ($terms['interval'] ?? '')) ?? throw new DomainException('A contract needs a billing interval.');
        $amount = $this->money((string) ($terms['amount'] ?? ''), (string) ($terms['currency'] ?? ''));
        $plan = $this->plans->latestVersion((string) ($terms['plan'] ?? ''));

        return AuditLog::asPlatformOperator($operator, fn (): BillingSubscription => $this->subscriptions->subscribe(
            $tenant,
            $source,
            $reason,
            $operator,
            contractPlan: $plan,
            contractAmount: $amount,
            contractInterval: $interval,
            contractReference: $terms['contract_reference'] ?? null,
        ));
    }

    /**
     * Moves the live subscription to another current price (billing:subscription change-plan).
     */
    public function changeSubscriptionPlan(Tenant $tenant, int $priceId, string $reason, User $operator): BillingSubscription
    {
        $this->authorization->authorize($operator, PlatformCapability::CommercialManage);
        $subscription = $this->liveSubscription($tenant);

        return AuditLog::asPlatformOperator($operator, fn (): BillingSubscription => $this->subscriptions->changePlan($subscription, $this->currentPrice($priceId), $reason, $operator));
    }

    /**
     * Ends the live subscription at the end of its period, or now (billing:subscription cancel / cancel-now).
     */
    public function cancelSubscription(Tenant $tenant, bool $immediately, string $reason, User $operator): BillingSubscription
    {
        $this->authorization->authorize($operator, PlatformCapability::CommercialManage);
        $subscription = $this->liveSubscription($tenant);

        return AuditLog::asPlatformOperator($operator, fn (): BillingSubscription => $this->subscriptions->cancelForPlatform($subscription, $reason, $operator, $immediately));
    }

    /**
     * Records an offline payment of the whole amount still due on the invoice (billing:payment
     * record without an amount). PaymentService reads the amount under the invoice's lock — never
     * from the form or from an earlier read — so a payment recorded at the same moment is counted,
     * and once the invoice is paid the same submission is refused.
     */
    public function recordFullPayment(Tenant $tenant, int $invoiceId, string $externalReference, string $reason, User $operator): BillingPayment
    {
        $this->authorization->authorize($operator, PlatformCapability::BillingManage);
        $invoice = $this->invoice($tenant, $invoiceId);

        return AuditLog::asPlatformOperator($operator, fn (): BillingPayment => $this->payments->recordManualPaymentOfBalance($invoice, $externalReference, $reason, $operator));
    }

    /**
     * Refunds whatever of the payment is still refundable (billing:payment refund without an
     * amount). PaymentService decides the remainder under the payment's lock; a submission that
     * would refund nothing is refused, never reported as done.
     */
    public function refundRemaining(Tenant $tenant, int $paymentId, string $reason, User $operator): BillingPayment
    {
        $this->authorization->authorize($operator, PlatformCapability::BillingManage);
        $payment = $this->payment($tenant, $paymentId);

        return AuditLog::asPlatformOperator($operator, fn (): BillingPayment => $this->payments->refundRemainder($payment, $reason, $operator));
    }

    /**
     * Voids an open invoice with no payment towards it (billing:payment void).
     */
    public function voidInvoice(Tenant $tenant, int $invoiceId, string $reason, User $operator): BillingInvoice
    {
        $this->authorization->authorize($operator, PlatformCapability::BillingManage);
        $invoice = $this->invoice($tenant, $invoiceId);

        return AuditLog::asPlatformOperator($operator, fn (): BillingInvoice => $this->invoices->void($invoice, $reason, $operator));
    }

    /**
     * Programme PB-006: proposes the tenant's commercial agreement (sales). Its terms are checked by
     * AgreementService; nothing bills until someone else approves it.
     *
     * @param  array{reference: string, plan_version_id: int, currency: string, interval: string, amount?: ?string, discount_percent?: ?string, payment_terms_days?: ?int, starts_on: string, ends_on?: ?string, renewal: string, notice_days?: ?int, notes?: ?string}  $terms
     */
    public function proposeAgreement(Tenant $tenant, array $terms, string $reason, User $operator): BillingAgreement
    {
        $this->authorization->authorize($operator, PlatformCapability::AgreementsPropose);
        $version = $this->directory->planVersion((int) ($terms['plan_version_id'] ?? 0)) ?? throw new DomainException('Choose the package the agreement sells.');

        try {
            return AuditLog::asPlatformOperator($operator, fn (): BillingAgreement => $this->agreements->propose($tenant, $version, $terms, $reason, $operator));
        } catch (InvalidArgumentException $e) {
            throw new DomainException($e->getMessage(), previous: $e);
        }
    }

    public function approveAgreement(Tenant $tenant, int $agreementId, string $reason, User $operator): BillingAgreement
    {
        $this->authorization->authorize($operator, PlatformCapability::AgreementsApprove);
        $agreement = $this->agreement($tenant, $agreementId);

        return AuditLog::asPlatformOperator($operator, fn (): BillingAgreement => $this->agreements->approve($agreement, $reason, $operator));
    }

    public function rejectAgreement(Tenant $tenant, int $agreementId, string $reason, User $operator): BillingAgreement
    {
        $this->authorization->authorize($operator, PlatformCapability::AgreementsApprove);
        $agreement = $this->agreement($tenant, $agreementId);

        return AuditLog::asPlatformOperator($operator, fn (): BillingAgreement => $this->agreements->reject($agreement, $reason, $operator));
    }

    public function withdrawAgreement(Tenant $tenant, int $agreementId, string $reason, User $operator): BillingAgreement
    {
        $this->authorization->authorize($operator, PlatformCapability::AgreementsPropose);
        $agreement = $this->agreement($tenant, $agreementId);

        return AuditLog::asPlatformOperator($operator, fn (): BillingAgreement => $this->agreements->withdraw($agreement, $reason, $operator));
    }

    private function agreement(Tenant $tenant, int $agreementId): BillingAgreement
    {
        return TenantContext::current()->run($tenant, fn (): ?BillingAgreement => BillingAgreement::query()->find($agreementId))
            ?? throw new DomainException("That agreement is not one of {$tenant->name}'s.");
    }

    private function liveSubscription(Tenant $tenant): BillingSubscription
    {
        return TenantContext::current()->run($tenant, fn (): ?BillingSubscription => BillingSubscription::query()->where('is_live', true)->first())
            ?? throw new DomainException("{$tenant->name} has no live subscription.");
    }

    private function invoice(Tenant $tenant, int $invoiceId): BillingInvoice
    {
        return TenantContext::current()->run($tenant, fn (): ?BillingInvoice => BillingInvoice::query()->find($invoiceId))
            ?? throw new DomainException("That invoice is not one of {$tenant->name}'s.");
    }

    private function payment(Tenant $tenant, int $paymentId): BillingPayment
    {
        return TenantContext::current()->run($tenant, fn (): ?BillingPayment => BillingPayment::query()->find($paymentId))
            ?? throw new DomainException("That payment is not one of {$tenant->name}'s.");
    }

    private function currentPrice(int $priceId): BillingPrice
    {
        return BillingPrice::query()->whereKey($priceId)->where('is_current', true)->first()
            ?? throw new DomainException('Choose a current price.');
    }

    private function money(string $amount, string $currency): Money
    {
        try {
            return Money::parse($amount, $currency);
        } catch (InvalidArgumentException $e) {
            throw new DomainException($e->getMessage());
        }
    }

    private function requireReason(string $reason): void
    {
        if (trim($reason) === '') {
            throw new DomainException('A reason is required.');
        }
    }
}
