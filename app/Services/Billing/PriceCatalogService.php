<?php

namespace App\Services\Billing;

use App\Enums\BillingInterval;
use App\Enums\PlanStatus;
use App\Enums\PlanVersionStatus;
use App\Models\AuditLog;
use App\Models\BillingPrice;
use App\Models\PlanVersion;
use App\Models\User;
use App\Services\Platform\Commercial\PlatformOperatorGate;
use App\Services\Tenancy\TenantContext;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * SaaS-4: publishes what a SaaS-3 plan version costs. A price is never edited: publishing a new
 * amount retires the current price (kept, with its end) and starts the new one — subscriptions keep
 * the snapshot they bought, and an invoice never uses a later price. Platform only; audited in the
 * platform stream. Production prices are an owner decision: nothing here seeds any.
 *
 * Which versions take a catalog price is decided once, by ineligibility(): a published version of an
 * offered plan. Internal plans are sold only through a customer's agreement (its negotiated amount);
 * retired plans and retired versions are no longer sold. The panel asks the same method, so the
 * "Set price" action and the service never disagree. A missing price stays missing until someone
 * publishes one: nothing creates prices on its own.
 */
class PriceCatalogService
{
    public function publish(PlanVersion $version, Money $amount, BillingInterval $interval, ?User $operator = null): BillingPrice
    {
        PlatformOperatorGate::assertCommercial($operator);

        if (($reason = $this->ineligibility($version)) !== null) {
            throw new DomainException($reason);
        }

        return TenantContext::current()->runWithoutTenant(fn (): BillingPrice => DB::transaction(function () use ($version, $amount, $interval, $operator): BillingPrice {
            /** @var BillingPrice|null $current */
            $current = BillingPrice::query()->where('plan_version_id', $version->id)->where('currency', $amount->currency)->where('interval', $interval->value)->where('is_current', true)->lockForUpdate()->first();

            if ($current !== null && $current->money()->equals($amount)) {
                return $current;
            }

            $current?->forceFill(['is_current' => null, 'status' => 'retired', 'effective_until' => now()])->save();

            $price = BillingPrice::query()->create([
                'plan_version_id' => $version->id,
                'currency' => $amount->currency,
                'interval' => $interval,
                'amount_minor' => $amount->minor,
                'status' => 'active',
                'is_current' => true,
                'effective_from' => now(),
                'created_by' => $operator?->getKey(),
            ]);

            AuditLog::record($price, 'billing_price_published', $current === null ? null : ['amount' => $current->money()->decimal()], ['plan' => $version->plan->code, 'version' => $version->version, 'currency' => $amount->currency, 'interval' => $interval->value, 'amount' => $amount->decimal(), 'by_user_id' => $operator?->getKey()]);
            Log::notice('platform.billing_price_published', ['plan_version_id' => $version->id, 'currency' => $amount->currency, 'interval' => $interval->value]);

            return $price;
        }));
    }

    /**
     * Why $version cannot take a new catalog price, or null when it can.
     */
    public function ineligibility(PlanVersion $version): ?string
    {
        $version->loadMissing('plan');

        return match (true) {
            $version->status !== PlanVersionStatus::Published => "Version {$version->version} of {$version->plan->name} is retired and not offered for sale: a retired version takes no new price. Publish a new version to sell the plan again.",
            $version->plan->status === PlanStatus::Retired => "{$version->plan->name} is retired and not offered for sale: offer it again (Edit plan) before pricing it.",
            $version->plan->status === PlanStatus::Internal => "{$version->plan->name} is internal and not offered for sale at a list price: each customer's price is set in their agreement. To give it a list price, offer it (Edit plan → Offered).",
            default => null,
        };
    }

    public function current(PlanVersion $version, string $currency, BillingInterval $interval): ?BillingPrice
    {
        return BillingPrice::query()->where('plan_version_id', $version->id)->where('currency', strtoupper($currency))->where('interval', $interval->value)->where('is_current', true)->first();
    }
}
