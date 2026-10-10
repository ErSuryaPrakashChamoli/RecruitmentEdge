<?php

namespace App\Services\Platform\Commercial;

use App\Enums\Entitlement;
use App\Enums\PlanStatus;
use App\Enums\PlanVersionStatus;
use App\Enums\PlatformCapability;
use App\Models\AuditLog;
use App\Models\Plan;
use App\Models\PlanEntitlement;
use App\Models\PlanVersion;
use App\Models\User;
use App\Services\Tenancy\TenantContext;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * SaaS-3: publishes the code-defined catalog (PlanCatalog) — idempotent and version-safe. A version
 * that exists is compared with its definition and never changed: a difference is refused ("publish
 * a new version"), so no tenant's behaviour changes because a definition was edited.
 *
 * Platform commercial UI (A1): a platform administrator also authors the catalog — creates a plan,
 * publishes its next version from the values they chose, edits its name, description and
 * availability, retires a version. The same rules hold: every version is complete, published once
 * and never edited; tenants stay on the version they are pinned to until they are moved. sync()
 * only creates what is missing, so it never undoes a change made in the panel. A version number
 * published in the panel and later defined in PlanCatalog with other values makes sync() refuse.
 */
class PlanCatalogService
{
    /**
     * @return array{published: list<string>, unchanged: list<string>}
     */
    public function sync(?User $operator = null): array
    {
        PlatformOperatorGate::assert($operator, PlatformCapability::CommercialManage);
        $result = ['published' => [], 'unchanged' => []];

        TenantContext::current()->runWithoutTenant(function () use ($operator, &$result): void {
            foreach (PlanCatalog::definitions() as $code => $definition) {
                DB::transaction(function () use ($code, $definition, $operator, &$result): void {
                    // A plan that exists keeps its name, description and availability: after the first
                    // publish they are the platform's to change (Plan catalog page).
                    $plan = Plan::query()->lockForUpdate()->firstOrCreate(['code' => $code], ['name' => $definition['name'], 'description' => $definition['description'], 'status' => $definition['status']]);

                    foreach ($definition['versions'] as $number => $values) {
                        $this->assertComplete($code, $number, $values);
                        $existing = PlanVersion::query()->where('plan_id', $plan->id)->where('version', $number)->with('entitlements')->first();

                        if ($existing !== null) {
                            $this->assertUnchanged($code, $existing, $values);
                            $result['unchanged'][] = "{$code} v{$number}";

                            continue;
                        }

                        $this->publishVersion($plan, $number, $values, null, $operator);
                        $result['published'][] = "{$code} v{$number}";
                    }
                });
            }
        });

        return $result;
    }

    /**
     * Creates a plan and publishes its v1 with the values the operator chose. Offered: any tenant can
     * be provisioned on it or moved to it. Internal: only assigned deliberately by a platform
     * administrator — for example one client's own package.
     *
     * @param  array<string, bool|int|string>  $values  registry key => true/false for a feature; an integer or PlanCatalog::UNLIMITED for a limit
     */
    public function create(string $code, string $name, ?string $description, PlanStatus $status, array $values, ?string $notes = null, ?User $operator = null): PlanVersion
    {
        PlatformOperatorGate::assert($operator, PlatformCapability::CommercialManage);
        $code = trim($code);
        $name = trim($name);

        if (preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $code) !== 1 || strlen($code) > 64) {
            throw new DomainException('A plan code is lowercase letters and digits, joined by single hyphens (at most 64 characters).');
        }

        if ($name === '') {
            throw new DomainException('A plan needs a name.');
        }

        if ($status === PlanStatus::Retired) {
            throw new DomainException('A new plan is offered or internal, never retired.');
        }

        $this->assertComplete($code, 1, $values);

        try {
            return TenantContext::current()->runWithoutTenant(fn (): PlanVersion => DB::transaction(function () use ($code, $name, $description, $status, $values, $notes, $operator): PlanVersion {
                if (Plan::query()->where('code', $code)->exists()) {
                    throw new DomainException("A plan with the code \"{$code}\" already exists: publish a new version of it instead.");
                }

                $plan = Plan::query()->create(['code' => $code, 'name' => $name, 'description' => self::clean($description), 'status' => $status]);
                AuditLog::record($plan, 'plan_created', null, ['plan' => $code, 'name' => $name, 'status' => $status->value, 'by_user_id' => $operator?->getKey()]);

                return $this->publishVersion($plan, 1, $values, $notes, $operator);
            }));
        } catch (UniqueConstraintViolationException) {
            throw new DomainException("A plan with the code \"{$code}\" already exists: publish a new version of it instead.");
        }
    }

    /**
     * Publishes the plan's next version with the values the operator chose. Nobody moves: tenants on
     * an earlier version keep it until they are assigned the plan again. Refused when it would grant
     * exactly what the latest published version grants.
     *
     * @param  array<string, bool|int|string>  $values  registry key => true/false for a feature; an integer or PlanCatalog::UNLIMITED for a limit
     */
    public function publish(string $code, array $values, ?string $notes = null, ?User $operator = null): PlanVersion
    {
        PlatformOperatorGate::assert($operator, PlatformCapability::CommercialManage);

        return TenantContext::current()->runWithoutTenant(fn (): PlanVersion => DB::transaction(function () use ($code, $values, $notes, $operator): PlanVersion {
            $plan = Plan::query()->where('code', $code)->lockForUpdate()->first() ?? throw new DomainException("There is no plan \"{$code}\".");

            if ($plan->status === PlanStatus::Retired) {
                throw new DomainException("{$plan->name} is retired: offer it again before publishing a version of it.");
            }

            $number = (int) PlanVersion::query()->where('plan_id', $plan->id)->max('version') + 1;
            $this->assertComplete($code, $number, $values);
            $latest = PlanVersion::query()->where('plan_id', $plan->id)->where('status', PlanVersionStatus::Published->value)->orderByDesc('version')->with('entitlements')->first();

            if ($latest !== null && $this->grantsExactly($latest, $values)) {
                throw new DomainException("{$plan->name} v{$latest->version} already grants exactly this: change at least one value.");
            }

            return $this->publishVersion($plan, $number, $values, $notes, $operator);
        }));
    }

    /**
     * Changes a plan's name, description or availability. Retiring a plan stops new assignments
     * only: tenants on it keep it, and keep what it grants.
     */
    public function update(string $code, string $name, ?string $description, PlanStatus $status, ?User $operator = null): Plan
    {
        PlatformOperatorGate::assert($operator, PlatformCapability::CommercialManage);
        $name = trim($name);

        if ($name === '') {
            throw new DomainException('A plan needs a name.');
        }

        return TenantContext::current()->runWithoutTenant(fn (): Plan => DB::transaction(function () use ($code, $name, $description, $status, $operator): Plan {
            $plan = Plan::query()->where('code', $code)->lockForUpdate()->first() ?? throw new DomainException("There is no plan \"{$code}\".");
            $old = ['name' => $plan->name, 'description' => $plan->description, 'status' => $plan->status->value];
            $plan->forceFill(['name' => $name, 'description' => self::clean($description), 'status' => $status])->save();
            $new = ['name' => $plan->name, 'description' => $plan->description, 'status' => $plan->status->value];

            if ($old !== $new) {
                AuditLog::record($plan, 'plan_updated', $old, [...$new, 'by_user_id' => $operator?->getKey()]);
            }

            return $plan;
        }));
    }

    /**
     * Deletes a plan nothing has ever used (PlanUsage), with its versions and what they grant — the
     * one way a plan leaves the catalog for good; anything ever used is retired instead. Decided
     * inside one transaction: the plan and its versions are locked, the usage is read again with
     * locking reads, and the RESTRICT foreign keys on every plan_version_id refuse a reference that
     * appears at the same moment (the transaction then rolls back and nothing is deleted). The
     * platform audit keeps what was deleted: code, name, availability and each version's grants.
     *
     * Published versions and their entitlements refuse a model delete (they are immutable while
     * anything may use them); here, with no use possible, they are removed by query.
     */
    public function delete(string $code, string $reason, ?User $operator = null): void
    {
        PlatformOperatorGate::assert($operator, PlatformCapability::CommercialManage);
        $reason = trim($reason);

        if ($reason === '') {
            throw new DomainException('A reason is required to delete a plan.');
        }

        try {
            TenantContext::current()->runWithoutTenant(fn () => DB::transaction(function () use ($code, $reason, $operator): void {
                $plan = Plan::query()->where('code', $code)->lockForUpdate()->first() ?? throw new DomainException("There is no plan \"{$code}\".");
                $versions = PlanVersion::query()->where('plan_id', $plan->id)->orderBy('version')->with('entitlements')->lockForUpdate()->get();
                $blockers = PlanUsage::blockers($plan, lock: true);

                if ($blockers !== []) {
                    throw new DomainException("{$plan->name} cannot be deleted: ".implode('; ', $blockers).'. Retire it instead (Edit plan → Retired, or Retire version): everything that used it stays as it is.');
                }

                AuditLog::record($plan, 'plan_deleted', [
                    'plan' => $plan->code,
                    'name' => $plan->name,
                    'description' => $plan->description,
                    'status' => $plan->status->value,
                    'versions' => $versions->mapWithKeys(fn (PlanVersion $version): array => ["v{$version->version}" => [
                        'status' => $version->status->value,
                        'entitlements' => $version->entitlements->mapWithKeys(fn (PlanEntitlement $row): array => [$row->key => ['enabled' => (bool) $row->enabled, 'limit_value' => $row->limit_value, 'is_unlimited' => (bool) $row->is_unlimited]])->all(),
                    ]])->all(),
                ], ['by_user_id' => $operator?->getKey()], $reason);

                PlanEntitlement::query()->whereIn('plan_version_id', $versions->modelKeys())->delete();
                PlanVersion::query()->whereKey($versions->modelKeys())->delete();
                Plan::query()->whereKey($plan->id)->delete();
                Log::notice('platform.plan_deleted', ['plan' => $plan->code, 'versions' => $versions->count()]);
            }));
        } catch (QueryException $e) {
            // A foreign key refused: something started using the plan while it was being deleted.
            if ((string) $e->getCode() === '23000' || str_contains($e->getMessage(), 'FOREIGN KEY')) {
                throw new DomainException("The plan \"{$code}\" was used by something else while it was being deleted: nothing was deleted. Retire it instead.", previous: $e);
            }

            throw $e;
        }
    }

    /**
     * Retires one version: it can no longer be assigned. Tenants pinned to it keep it, and keep
     * what it grants, until they are moved.
     */
    public function retire(int $versionId, ?User $operator = null): PlanVersion
    {
        PlatformOperatorGate::assert($operator, PlatformCapability::CommercialManage);

        return TenantContext::current()->runWithoutTenant(fn (): PlanVersion => DB::transaction(function () use ($versionId, $operator): PlanVersion {
            $version = PlanVersion::query()->whereKey($versionId)->lockForUpdate()->with('plan')->first() ?? throw new DomainException('There is no such plan version.');

            if ($version->status === PlanVersionStatus::Retired) {
                throw new DomainException("{$version->label()} is already retired.");
            }

            $version->update(['status' => PlanVersionStatus::Retired]);
            AuditLog::record($version, 'plan_version_retired', ['status' => PlanVersionStatus::Published->value], ['plan' => $version->plan->code, 'version' => $version->version, 'status' => PlanVersionStatus::Retired->value, 'by_user_id' => $operator?->getKey()]);

            return $version;
        }));
    }

    /**
     * Inside the caller's transaction, with the plan row in hand.
     *
     * @param  array<string, bool|int|string>  $values
     */
    private function publishVersion(Plan $plan, int $number, array $values, ?string $notes, ?User $operator): PlanVersion
    {
        $version = PlanVersion::query()->create(['plan_id' => $plan->id, 'version' => $number, 'status' => PlanVersionStatus::Published, 'published_at' => now(), 'notes' => self::clean($notes)]);

        foreach ($values as $key => $value) {
            $version->entitlements()->create(['key' => $key, ...PlanCatalog::stored($value)]);
        }

        AuditLog::record($version, 'plan_version_published', null, ['plan' => $plan->code, 'version' => $number, 'entitlements' => $values, 'by_user_id' => $operator?->getKey()]);
        Log::notice('platform.plan_version_published', ['plan' => $plan->code, 'version' => $number]);

        return $version;
    }

    private static function clean(?string $text): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : mb_substr($text, 0, 255);
    }

    /**
     * Every registry key, with a value of its type — a version never leaves a key undefined, except
     * a key no plan grants yet (PlanCatalog::UNGRANTED), which stays denied while it is absent.
     *
     * @param  array<string, bool|int|string>  $values
     */
    private function assertComplete(string $code, int $number, array $values): void
    {
        foreach (Entitlement::cases() as $entitlement) {
            if (! array_key_exists($entitlement->value, $values) && in_array($entitlement, PlanCatalog::UNGRANTED, true)) {
                continue;
            }

            $value = $values[$entitlement->value] ?? null;
            if (! PlanCatalog::isValid($entitlement, $value)) {
                throw new DomainException("Plan {$code} v{$number}: {$entitlement->value} needs a ".$entitlement->type()->value.' value.');
            }
        }

        if (array_diff(array_keys($values), array_map(fn (Entitlement $e): string => $e->value, Entitlement::cases())) !== []) {
            throw new DomainException("Plan {$code} v{$number} names a key outside the entitlement registry.");
        }
    }

    /**
     * @param  array<string, bool|int|string>  $values
     */
    private function assertUnchanged(string $code, PlanVersion $version, array $values): void
    {
        if (! $this->grantsExactly($version, $values)) {
            throw new DomainException("Plan {$code} v{$version->version} is published and differs from its definition: publish v".($version->version + 1).' instead of editing it.');
        }
    }

    /**
     * @param  array<string, bool|int|string>  $values
     */
    private function grantsExactly(PlanVersion $version, array $values): bool
    {
        $stored = $version->entitlements->mapWithKeys(fn ($row): array => [$row->key => ['enabled' => (bool) $row->enabled, 'limit_value' => $row->limit_value, 'is_unlimited' => (bool) $row->is_unlimited]])->sortKeys()->all();
        $defined = collect($values)->map(fn (bool|int|string $value): array => PlanCatalog::stored($value))->sortKeys()->all();

        return $stored == $defined;
    }
}
