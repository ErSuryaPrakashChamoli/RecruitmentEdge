<?php

namespace App\Services\Platform\Commercial;

use App\Enums\TenantStatus;
use App\Models\Plan;
use App\Models\PlanVersion;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What ties a plan to customers, money or the code catalog — every reason it must not be deleted
 * (PlanCatalogService::delete). A plan is deletable only when this is empty: never priced, never
 * assigned to a tenant (now or before), never subscribed, invoiced or named in an agreement, not
 * waiting in a tenant's provisioning, and not part of the code catalog (plans:sync would publish it
 * again). Payments and refunds hang off invoices, so an invoice check covers them; audit rows are
 * history and stay (they are no reference).
 *
 * Reads across tenants return counts of distinct tenants or records only. With $lock (inside the
 * deleting transaction) the reads lock the rows and index gaps they look at, so nothing can start
 * using the plan until the transaction ends; the RESTRICT foreign keys on every plan_version_id
 * refuse an orphan whatever happens.
 */
final class PlanUsage
{
    /**
     * @return list<string>
     */
    public static function blockers(Plan $plan, bool $lock = false): array
    {
        $versions = PlanVersion::query()->where('plan_id', $plan->getKey())->pluck('id')->all() ?: [0];
        $locking = fn (Builder $query): Builder => $lock ? $query->whereIn('plan_version_id', $versions)->lockForUpdate() : $query->whereIn('plan_version_id', $versions);
        $blockers = [];

        if (array_key_exists($plan->code, PlanCatalog::definitions())) {
            $blockers[] = 'it is part of the code catalog, and plans:sync would publish it again';
        }

        $counts = [
            'assigned to :n tenant(s), now or in the past' => $locking(DB::table('tenant_plan_assignments'))->distinct()->count('tenant_id'),
            'subscribed by :n tenant(s), now or in the past' => $locking(DB::table('billing_subscriptions'))->distinct()->count('tenant_id'),
            'invoiced to :n tenant(s) (with any payments and refunds on those invoices)' => $locking(DB::table('billing_invoices'))->distinct()->count('tenant_id'),
            'named in the agreements of :n tenant(s)' => $locking(DB::table('billing_agreements'))->distinct()->count('tenant_id'),
            'it has :n price(s) in its price history, which is never deleted' => $locking(DB::table('billing_prices'))->count(),
        ];

        foreach ($counts as $reason => $n) {
            if ($n > 0) {
                $blockers[] = str_replace(':n', (string) $n, $reason);
            }
        }

        $provisioning = DB::table('tenants')->where('status', TenantStatus::Provisioning->value)->whereNotNull('provisioning_state')->get(['provisioning_state'])
            ->filter(fn (object $tenant): bool => (json_decode((string) $tenant->provisioning_state, true)['request']['plan'] ?? null) === $plan->code)
            ->count();

        if ($provisioning > 0) {
            $blockers[] = "named by {$provisioning} tenant(s) still being provisioned";
        }

        return $blockers;
    }
}
