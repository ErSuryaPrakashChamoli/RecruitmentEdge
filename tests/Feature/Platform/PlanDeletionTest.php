<?php

use App\Enums\AgreementRenewal;
use App\Enums\PlanStatus;
use App\Enums\PlatformRole;
use App\Enums\SubscriptionSource;
use App\Enums\TenantStatus;
use App\Filament\Platform\Pages\Plans;
use App\Models\AuditLog;
use App\Models\Plan;
use App\Models\PlanEntitlement;
use App\Models\PlanVersion;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Billing\SubscriptionService;
use App\Services\Platform\Commercial\PlanCatalog;
use App\Services\Platform\Commercial\PlanCatalogService;
use App\Services\Platform\TenantCommercialService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Billing\BillingWorld;
use Tests\Feature\Platform\PlatformWorld;

/*
 * Plan catalog fix: a plan nothing has ever used can be deleted — with its versions and what they
 * grant — and everything else is refused with the reason, keeping retirement as the way out. "Never
 * used" is read from the data: tenant assignments (now or before), prices, subscriptions, invoices
 * (with their payments and refunds), agreements, provisioning, and the code catalog.
 */
beforeEach(function (): void {
    $this->platform = PlatformWorld::build($this->tenant);
    $this->billing = BillingWorld::build();
    Filament::setCurrentPanel('platform');
    $this->actingAs($this->platform->administrator);
});

function planDeletionCreate(User $operator, string $code, PlanStatus $status = PlanStatus::Active): PlanVersion
{
    return app(TenantCommercialService::class)->createPlan($code, ucfirst($code).' package', null, $status, PlanCatalog::definitions()['starter']['versions'][1], null, $operator);
}

function planDeletionRows(): array
{
    return [Plan::query()->count(), PlanVersion::query()->count(), PlanEntitlement::query()->count(), AuditLog::query()->withoutTenancy()->count()];
}

function planDeletionBlockers(string $code): array
{
    return app(TenantCommercialService::class)->planDeletionBlockers(Plan::query()->where('code', $code)->sole());
}

test('a plan nobody ever used is deleted from the catalog with every version, after typing its code; the audit keeps what it was', function (): void {
    $v1 = planDeletionCreate($this->platform->administrator, 'pilot');
    app(TenantCommercialService::class)->publishPlanVersion('pilot', [...PlanCatalog::definitions()['starter']['versions'][1], 'members.active.max' => 9], null, $this->platform->administrator);
    $planId = $v1->plan_id;

    Livewire::test(Plans::class)
        ->assertActionEnabled(TestAction::make('deletePlan')->table($v1))
        ->callAction(TestAction::make('deletePlan')->table($v1), data: ['confirmation' => 'pilot', 'reason' => 'Created by mistake'])
        ->assertNotified('Plan deleted');

    $entry = AuditLog::query()->withoutTenancy()->where('action', 'plan_deleted')->sole();

    expect(Plan::query()->whereKey($planId)->exists())->toBeFalse()
        ->and(PlanVersion::query()->where('plan_id', $planId)->exists())->toBeFalse()
        ->and(PlanEntitlement::query()->whereIn('plan_version_id', PlanVersion::query()->where('plan_id', $planId)->pluck('id'))->exists())->toBeFalse()
        ->and($entry)->actor_kind->toBe('platform')->user_id->toBe($this->platform->administrator->id)->tenant_id->toBeNull()->reason->toBe('Created by mistake')
        ->and($entry->old_values['plan'])->toBe('pilot')
        ->and(array_keys($entry->old_values['versions']))->toBe(['v1', 'v2'])
        ->and($entry->old_values['versions']['v2']['entitlements']['members.active.max']['limit_value'])->toBe(9);
});

test('the typed code must match and a reason is needed; nothing changes otherwise', function (): void {
    planDeletionCreate($this->platform->administrator, 'pilot');
    $before = planDeletionRows();

    expect(fn () => app(TenantCommercialService::class)->deletePlan('pilot', 'Pilot', 'Mistake', $this->platform->administrator))->toThrow(DomainException::class, 'Type the plan')
        ->and(fn () => app(TenantCommercialService::class)->deletePlan('pilot', 'pilot', ' ', $this->platform->administrator))->toThrow(DomainException::class, 'reason')
        ->and(planDeletionRows())->toBe($before);
});

test('a plan of the code catalog, assigned to tenants and priced, is never deleted; retirement stays available', function (): void {
    $starter = PlanVersion::query()->whereHas('plan', fn ($plan) => $plan->where('code', 'starter'))->sole();
    $before = planDeletionRows();

    expect(planDeletionBlockers('starter'))->toContain('it is part of the code catalog, and plans:sync would publish it again', 'assigned to 1 tenant(s), now or in the past', 'it has 1 price(s) in its price history, which is never deleted')
        ->and(fn () => app(TenantCommercialService::class)->deletePlan('starter', 'starter', 'Clean up', $this->platform->administrator))->toThrow(DomainException::class, 'Retire it instead')
        ->and(planDeletionRows())->toBe($before);

    Livewire::test(Plans::class)
        ->assertActionDisabled(TestAction::make('deletePlan')->table($starter))
        ->assertActionEnabled(TestAction::make('retireVersion')->table($starter))
        ->assertActionVisible(TestAction::make('editPlan')->table($starter));
});

test('a plan once assigned to a tenant stays, even after the tenant moved on', function (): void {
    planDeletionCreate($this->platform->administrator, 'pilot', PlanStatus::Internal);
    $tenant = $this->billing->tenant('other');
    $commercial = app(TenantCommercialService::class);
    $commercial->assignPlan($tenant, 'pilot', 'Trying the pilot', $this->platform->administrator, allowInternal: true);

    expect(planDeletionBlockers('pilot'))->toBe(['assigned to 1 tenant(s), now or in the past']);

    $commercial->assignPlan($tenant->fresh(), 'growth', 'Back to Growth', $this->platform->administrator);

    expect(planDeletionBlockers('pilot'))->toBe(['assigned to 1 tenant(s), now or in the past'])
        ->and(fn () => $commercial->deletePlan('pilot', 'pilot', 'Unused now', $this->platform->administrator))->toThrow(DomainException::class, 'assigned to 1 tenant(s)');
});

test('a priced plan that was subscribed and invoiced stays — while active and after the subscription ended', function (): void {
    planDeletionCreate($this->platform->administrator, 'pilot');
    $commercial = app(TenantCommercialService::class);
    $price = $commercial->publishPrice(PlanVersion::query()->whereHas('plan', fn ($plan) => $plan->where('code', 'pilot'))->sole(), '999.00', 'INR', 'month', $this->platform->administrator);

    expect(planDeletionBlockers('pilot'))->toBe(['it has 1 price(s) in its price history, which is never deleted']);

    $subscription = app(SubscriptionService::class)->subscribe($this->billing->tenant('other'), SubscriptionSource::Manual, 'Signed up', price: $price);

    expect(planDeletionBlockers('pilot'))->toContain('subscribed by 1 tenant(s), now or in the past', 'invoiced to 1 tenant(s) (with any payments and refunds on those invoices)');

    app(SubscriptionService::class)->cancelForPlatform($subscription, 'Ended', $this->platform->administrator, immediately: true);
    $before = planDeletionRows();

    expect(planDeletionBlockers('pilot'))->toContain('subscribed by 1 tenant(s), now or in the past')
        ->and(fn () => $commercial->deletePlan('pilot', 'pilot', 'Ended', $this->platform->administrator))->toThrow(DomainException::class, 'cannot be deleted')
        ->and(planDeletionRows())->toBe($before);
});

test('a plan named in a customer agreement — even one never approved — stays', function (): void {
    $version = planDeletionCreate($this->platform->administrator, 'acme-custom', PlanStatus::Internal);
    app(TenantCommercialService::class)->proposeAgreement($this->billing->tenant('paying'), [
        'reference' => 'MSA-1', 'plan_version_id' => $version->id, 'currency' => 'INR', 'interval' => 'month', 'amount' => '7000.00',
        'starts_on' => today()->addWeek()->toDateString(), 'renewal' => AgreementRenewal::AutoRenew->value,
    ], 'Draft deal', $this->platform->administrator);

    expect(planDeletionBlockers('acme-custom'))->toBe(['named in the agreements of 1 tenant(s)']);
});

test('a plan waiting in a tenant\'s provisioning stays', function (): void {
    planDeletionCreate($this->platform->administrator, 'pilot');
    Tenant::factory()->create(['slug' => 'half-made', 'status' => TenantStatus::Provisioning, 'provisioning_state' => ['request' => ['name' => 'Half Made', 'owner' => 'owner@half.test', 'plan' => 'pilot']]]);

    expect(planDeletionBlockers('pilot'))->toBe(['named by 1 tenant(s) still being provisioned']);
});

test('only owners and administrators delete plans — the service refuses everyone else, and the page hides it from them', function (): void {
    $version = planDeletionCreate($this->platform->administrator, 'pilot');
    $operators = array_map(fn (PlatformRole $role): User => PlatformWorld::operator("{$role->value}.delete@platform.test", $role), [PlatformRole::Sales, PlatformRole::Finance, PlatformRole::Support, PlatformRole::Compliance]);
    $before = planDeletionRows();

    foreach ($operators as $operator) {
        expect(fn () => app(TenantCommercialService::class)->deletePlan('pilot', 'pilot', 'No', $operator))->toThrow(DomainException::class)
            ->and(fn () => app(PlanCatalogService::class)->delete('pilot', 'No', $operator))->toThrow(DomainException::class, 'platform administrator');
    }

    expect(fn () => app(PlanCatalogService::class)->delete('pilot', 'No', $this->billing->admins['paying']->fresh()))->toThrow(DomainException::class)
        ->and(planDeletionRows())->toBe($before);

    $this->actingAs(PlatformWorld::operator('finance.page@platform.test', PlatformRole::Finance));
    Livewire::test(Plans::class)->assertActionHidden(TestAction::make('deletePlan')->table($version));
});
