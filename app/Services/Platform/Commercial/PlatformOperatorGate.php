<?php

namespace App\Services\Platform\Commercial;

use App\Enums\PlatformCapability;
use App\Models\User;
use App\Services\Platform\PlatformAuthorization;
use Closure;
use DomainException;

/**
 * SaaS-3: who may change the commercial control plane (plans, assignments, overrides, lifecycle,
 * provisioning). A platform operator holding the capability the operation needs (by default
 * tenants.manage: owners and administrators), or the platform's own console commands and internal
 * services, which pass no operator. Tenant administrators never can: no tenant route, page or
 * action calls these services (architecture test).
 *
 * Programme Phase 2 (PD-02): the check is a PlatformCapability, so sales and finance staff can do
 * their part (onboard a tenant, record a payment) without holding every administrator power. An
 * operation authorised as a whole — provisioning, which assigns a plan and starts a trial on the
 * way — runs inside within(): the steps it takes for the same operator are covered by that one
 * decision, never by a wider capability.
 */
final class PlatformOperatorGate
{
    /**
     * Operator id => how many authorised operations are running for them in this process.
     *
     * @var array<int|string, int>
     */
    private static array $authorised = [];

    public static function assert(?User $operator, PlatformCapability $capability = PlatformCapability::TenantsManage): void
    {
        if ($operator === null || (self::$authorised[$operator->getKey()] ?? 0) > 0) {
            return;
        }

        if (! app(PlatformAuthorization::class)->can($operator, $capability)) {
            throw new DomainException("This needs a platform administrator, or a platform operator with the capability {$capability->value}.");
        }
    }

    /**
     * The plan catalog, prices and subscriptions (platform.commercial.manage). Billing services ask
     * by intention, so the tenant plane never names a platform capability (IdentityPlaneArchitectureTest).
     */
    public static function assertCommercial(?User $operator): void
    {
        self::assert($operator, PlatformCapability::CommercialManage);
    }

    /**
     * Money on existing invoices: payments, refunds, voids, reconciliation (platform.billing.manage).
     */
    public static function assertBilling(?User $operator): void
    {
        self::assert($operator, PlatformCapability::BillingManage);
    }

    /**
     * Proposing or withdrawing a commercial agreement (platform.agreements.propose).
     */
    public static function assertProposal(?User $operator): void
    {
        self::assert($operator, PlatformCapability::AgreementsPropose);
    }

    /**
     * Approving or rejecting a commercial agreement (platform.agreements.approve).
     */
    public static function assertApproval(?User $operator): void
    {
        self::assert($operator, PlatformCapability::AgreementsApprove);
    }

    /**
     * Authorises $operator for $capability once, then runs the whole operation: the services it calls
     * for the same operator do not ask again.
     *
     * @template T
     *
     * @param  Closure(): T  $operation
     * @return T
     */
    public static function within(?User $operator, PlatformCapability $capability, Closure $operation): mixed
    {
        self::assert($operator, $capability);

        if ($operator === null) {
            return $operation();
        }

        $id = $operator->getKey();
        self::$authorised[$id] = (self::$authorised[$id] ?? 0) + 1;

        try {
            return $operation();
        } finally {
            if (--self::$authorised[$id] === 0) {
                unset(self::$authorised[$id]);
            }
        }
    }
}
