<?php

namespace App\Services\Platform\Commercial;

use App\Enums\Entitlement;
use App\Enums\EntitlementType;
use App\Models\PlanEntitlement;
use App\Models\Tenant;
use App\Models\TenantEntitlementOverride;
use App\Models\TenantPlanAssignment;
use App\Models\User;
use App\Services\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * SaaS-3: a deliberate exception to a tenant's plan for ONE registry key — "+5 seats for this
 * customer", "AI for a pilot", "a temporary quota during migration". It replaces the plan's value
 * while in force (starts now, optionally ends), and is never hidden: one current override per key,
 * explicit value of the key's type, a reason, an actor, an audit row for creating, changing and
 * removing it. Platform only.
 *
 * Precedence: plan version → override in force → effective entitlement (EntitlementService).
 */
class EntitlementOverrideService
{
    /**
     * @param  bool|int|string  $value  true/false for a feature; an integer or PlanCatalog::UNLIMITED for a limit
     */
    public function set(Tenant $tenant, Entitlement $entitlement, bool|int|string $value, string $reason, ?CarbonInterface $endsAt = null, ?User $operator = null): TenantEntitlementOverride
    {
        PlatformOperatorGate::assert($operator);
        $reason = trim($reason);
        if (! PlanCatalog::isValid($entitlement, $value)) {
            throw new DomainException("{$entitlement->value} needs a ".$entitlement->type()->value.' value.');
        }

        if ($reason === '') {
            throw new DomainException('A reason is required for an entitlement override.');
        }

        if ($endsAt !== null && ! $endsAt->isFuture()) {
            throw new DomainException('An override must end in the future.');
        }

        return DB::transaction(function () use ($tenant, $entitlement, $value, $reason, $endsAt, $operator): TenantEntitlementOverride {
            $locked = Tenant::query()->whereKey($tenant->getKey())->lockForUpdate()->firstOrFail();

            return TenantContext::current()->run($locked, function () use ($locked, $entitlement, $value, $reason, $endsAt, $operator): TenantEntitlementOverride {
                $previous = TenantEntitlementOverride::query()->where('key', $entitlement->value)->where('is_current', true)->first();
                $previous?->forceFill(['is_current' => null, 'revoked_at' => now(), 'revoked_by' => $operator?->getKey()])->save();

                $override = TenantEntitlementOverride::query()->create([
                    'key' => $entitlement->value,
                    ...PlanCatalog::stored($value),
                    'is_current' => true,
                    'reason' => mb_substr($reason, 0, 255),
                    'starts_at' => now(),
                    'ends_at' => $endsAt,
                    'created_by' => $operator?->getKey(),
                ]);

                CommercialChange::record(
                    $locked,
                    $previous === null ? 'entitlement_override_created' : 'entitlement_override_changed',
                    $previous === null ? null : ['key' => $entitlement->value, 'value' => $this->describe($previous)],
                    ['key' => $entitlement->value, 'value' => $this->describe($override), 'ends_at' => $endsAt?->toIso8601String()],
                    $operator,
                    'platform',
                    $reason,
                );

                return $override;
            });
        });
    }

    /**
     * Platform commercial UI: a tenant's whole set in one decision — "this client gets AI, 12 seats
     * and 30 requisitions". A key set to what the plan grants follows the plan again (its override is
     * removed); a key set to something else gets an override; a key whose override already holds that
     * value and end is left alone. One transaction: all of it applies, or none.
     *
     * @param  array<string, bool|int|string>  $values  registry key => true/false for a feature; an integer or PlanCatalog::UNLIMITED for a limit
     * @return array{set: list<Entitlement>, removed: list<Entitlement>}
     */
    public function apply(Tenant $tenant, array $values, string $reason, ?CarbonInterface $endsAt = null, ?User $operator = null): array
    {
        PlatformOperatorGate::assert($operator);

        if (trim($reason) === '') {
            throw new DomainException('A reason is required for an entitlement override.');
        }

        foreach ($values as $key => $value) {
            $entitlement = Entitlement::tryFrom((string) $key) ?? throw new DomainException("{$key} is not in the entitlement registry.");

            if (! PlanCatalog::isValid($entitlement, $value)) {
                throw new DomainException("{$entitlement->value} needs a ".$entitlement->type()->value.' value.');
            }
        }

        return DB::transaction(function () use ($tenant, $values, $reason, $endsAt, $operator): array {
            $locked = Tenant::query()->whereKey($tenant->getKey())->lockForUpdate()->firstOrFail();
            [$plan, $overrides] = TenantContext::current()->run($locked, fn (): array => [
                TenantPlanAssignment::query()->where('is_current', true)->with('planVersion.entitlements')->first()?->planVersion?->entitlements->keyBy('key') ?? collect(),
                TenantEntitlementOverride::query()->where('is_current', true)->get()->keyBy('key'),
            ]);
            $changed = ['set' => [], 'removed' => []];

            foreach ($values as $key => $value) {
                $entitlement = Entitlement::from((string) $key);
                $override = $overrides->get($entitlement->value);

                if (self::holds($entitlement, $plan->get($entitlement->value), $value)) {
                    if ($override !== null) {
                        $this->remove($locked, $entitlement, $reason, $operator);
                        $changed['removed'][] = $entitlement;
                    }

                    continue;
                }

                if ($override !== null && self::holds($entitlement, $override, $value) && $override->ends_at?->getTimestamp() === $endsAt?->getTimestamp()) {
                    continue;
                }

                $this->set($locked, $entitlement, $value, $reason, $endsAt, $operator);
                $changed['set'][] = $entitlement;
            }

            return $changed;
        });
    }

    public function remove(Tenant $tenant, Entitlement $entitlement, string $reason, ?User $operator = null): void
    {
        PlatformOperatorGate::assert($operator);

        DB::transaction(function () use ($tenant, $entitlement, $reason, $operator): void {
            $locked = Tenant::query()->whereKey($tenant->getKey())->lockForUpdate()->firstOrFail();

            TenantContext::current()->run($locked, function () use ($locked, $entitlement, $reason, $operator): void {
                $current = TenantEntitlementOverride::query()->where('key', $entitlement->value)->where('is_current', true)->first();

                if ($current === null) {
                    throw new DomainException("There is no override of {$entitlement->value} to remove.");
                }

                $current->forceFill(['is_current' => null, 'revoked_at' => now(), 'revoked_by' => $operator?->getKey()])->save();

                CommercialChange::record($locked, 'entitlement_override_removed', ['key' => $entitlement->value, 'value' => $this->describe($current)], ['key' => $entitlement->value], $operator, 'platform', trim($reason));
            });
        });
    }

    /**
     * Programme PB-009 (D-03): closes overrides whose end has passed (tenants:lifecycle-sweep,
     * hourly). The entitlement already follows the plan from that moment — EntitlementService ignores
     * an ended override, and its cached map lives at most ten minutes — so this records the fact: the
     * row stops being current, the tenant's audit says so (platform view included) and its cached
     * entitlements are renewed. A limit that falls below current usage removes nothing: only new
     * additions are refused.
     *
     * @return int how many overrides ended
     */
    public function expireDue(): int
    {
        $ended = 0;

        Tenant::query()->orderBy('id')->each(function (Tenant $tenant) use (&$ended): void {
            $due = fn () => TenantEntitlementOverride::query()->where('is_current', true)->whereNotNull('ends_at')->where('ends_at', '<=', now());

            if (TenantContext::current()->run($tenant, fn (): bool => $due()->doesntExist())) {
                return;
            }

            DB::transaction(function () use ($tenant, $due, &$ended): void {
                $locked = Tenant::query()->whereKey($tenant->getKey())->lockForUpdate()->firstOrFail();

                TenantContext::current()->run($locked, function () use ($locked, $due, &$ended): void {
                    foreach ($due()->orderBy('id')->lockForUpdate()->get() as $override) {
                        $override->forceFill(['is_current' => null])->save();
                        CommercialChange::record($locked, 'entitlement_override_expired', ['key' => $override->key, 'value' => $this->describe($override)], ['key' => $override->key, 'ended_at' => $override->ends_at->toIso8601String()], null, 'system');
                        $ended++;
                    }
                });
            });
        });

        return $ended;
    }

    /**
     * Whether a plan row or an override grants exactly $value (no row grants nothing).
     */
    private static function holds(Entitlement $entitlement, PlanEntitlement|TenantEntitlementOverride|null $row, bool|int|string $value): bool
    {
        $wanted = PlanCatalog::stored($value);
        $granted = ['enabled' => (bool) $row?->enabled, 'limit_value' => $row?->limit_value === null ? null : (int) $row->limit_value, 'is_unlimited' => (bool) $row?->is_unlimited];

        return $entitlement->type() === EntitlementType::Feature ? $granted['enabled'] === $wanted['enabled'] : $granted === $wanted;
    }

    private function describe(TenantEntitlementOverride $override): string
    {
        return match (true) {
            ! $override->enabled => 'off',
            $override->is_unlimited => 'unlimited',
            $override->limit_value !== null => (string) $override->limit_value,
            default => 'on',
        };
    }
}
