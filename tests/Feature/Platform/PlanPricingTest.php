<?php

use App\Enums\BillingInterval;
use App\Enums\PlanStatus;
use App\Enums\PlatformRole;
use App\Enums\SubscriptionSource;
use App\Filament\Platform\Pages\Plans;
use App\Models\AuditLog;
use App\Models\BillingInvoice;
use App\Models\BillingPrice;
use App\Models\BillingSubscription;
use App\Models\Plan;
use App\Models\PlanVersion;
use App\Services\Billing\Money;
use App\Services\Billing\PriceCatalogService;
use App\Services\Platform\Commercial\PlanCatalog;
use App\Services\Platform\Commercial\PlanCatalogService;
use App\Services\Platform\PlatformDirectory;
use App\Services\Platform\TenantCommercialService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Billing\BillingWorld;
use Tests\Feature\Platform\PlatformWorld;

/*
 * Plan catalog fix: "Set price" appeared on some rows and not others. Root cause — not a UI bug: the
 * pricing rule (a published version of an offered plan) hid the action without a word for internal
 * plans, retired plans and retired versions, and "Current prices" showed a count (0). The rule now
 * lives in PriceCatalogService::ineligibility, the page shows the action disabled with that reason,
 * and the Prices column lists current prices by currency and interval — or says why there are none.
 */
beforeEach(function (): void {
    $this->platform = PlatformWorld::build($this->tenant);
    $this->billing = BillingWorld::build();
    Filament::setCurrentPanel('platform');
    $this->actingAs($this->platform->administrator);
});

function planPricingVersion(string $code, int $version = 1): PlanVersion
{
    return PlanVersion::query()->whereHas('plan', fn ($plan) => $plan->where('code', $code))->where('version', $version)->sole();
}

function planPricingCreate(string $code, PlanStatus $status, mixed $operator): PlanVersion
{
    return app(TenantCommercialService::class)->createPlan($code, ucfirst($code), null, $status, PlanCatalog::definitions()['starter']['versions'][1], null, $operator);
}

test('reproduces the screenshots: Set price is enabled for offered published versions, and disabled with the reason everywhere else', function (): void {
    $pilot = planPricingCreate('pilot', PlanStatus::Active, $this->platform->administrator);
    app(TenantCommercialService::class)->updatePlan('growth', 'Growth', null, PlanStatus::Internal, $this->platform->administrator);
    $retired = app(TenantCommercialService::class)->publishPlanVersion('starter', [...PlanCatalog::definitions()['starter']['versions'][1], 'members.active.max' => 7], null, $this->platform->administrator);
    app(TenantCommercialService::class)->retirePlanVersion($retired->id, $this->platform->administrator);
    $page = Livewire::test(Plans::class);

    foreach ([planPricingVersion('starter'), planPricingVersion('enterprise'), $pilot] as $eligible) {
        $page->assertActionVisible(TestAction::make('setPrice')->table($eligible))->assertActionEnabled(TestAction::make('setPrice')->table($eligible));
    }

    foreach ([planPricingVersion('growth'), planPricingVersion('legacy'), $retired->fresh()] as $ineligible) {
        $page->assertActionVisible(TestAction::make('setPrice')->table($ineligible))->assertActionDisabled(TestAction::make('setPrice')->table($ineligible));
    }

    expect(app(PriceCatalogService::class)->ineligibility(planPricingVersion('growth')))->toContain('internal')
        ->and(app(PriceCatalogService::class)->ineligibility($retired->fresh()))->toContain('retired')
        ->and(app(PriceCatalogService::class)->ineligibility($pilot))->toBeNull();

    // Never a misleading zero: what a version costs, or why it has no price.
    $page->assertTableColumnStateSet('pricing', ['No price — set one'], $pilot)
        ->assertTableColumnStateSet('pricing', ['INR 1,999.00 / Monthly'], planPricingVersion('starter'))
        ->assertTableColumnStateSet('pricing', ['INR 4,999.00 / Monthly · not sold', 'INR 49,990.00 / Yearly · not sold', 'Priced per customer (agreement)'], planPricingVersion('growth'))
        ->assertTableColumnStateSet('pricing', ['Version retired — no new prices'], $retired->fresh());
});

test('current prices are listed by currency and interval, and a replaced price is history, not current', function (): void {
    $starter = planPricingVersion('starter');
    $commercial = app(TenantCommercialService::class);
    $commercial->publishPrice($starter, '59.00', 'USD', 'month', $this->platform->administrator);
    $commercial->publishPrice($starter, '19990.00', 'INR', 'year', $this->platform->administrator);
    $commercial->publishPrice($starter, '2499.00', 'INR', 'month', $this->platform->administrator);

    expect(BillingPrice::query()->where('plan_version_id', $starter->id)->where('is_current', true)->count())->toBe(3)
        ->and($this->billing->prices['starter']->fresh())->is_current->toBeNull()->status->toBe('retired')
        ->and($this->billing->prices['starter']->fresh()->effective_until)->not->toBeNull();

    Livewire::test(Plans::class)->assertTableColumnStateSet('pricing', ['INR 2,499.00 / Monthly', 'INR 19,990.00 / Yearly', 'USD 59.00 / Monthly'], $starter);
});

test('a price must be valid: supported currency, month or year, the currency\'s decimals, never negative; zero is a free plan', function (): void {
    $starter = planPricingVersion('starter');
    $publish = fn (string $amount, string $currency = 'INR', string $interval = 'month') => app(TenantCommercialService::class)->publishPrice($starter, $amount, $currency, $interval, $this->platform->administrator);
    $before = BillingPrice::query()->count();

    expect(fn () => $publish('10.00', 'EUR'))->toThrow(DomainException::class)
        ->and(fn () => $publish('10.00', 'INR', 'week'))->toThrow(DomainException::class, 'month or year')
        ->and(fn () => $publish('-1.00'))->toThrow(DomainException::class)
        ->and(fn () => $publish('10.001'))->toThrow(DomainException::class, 'decimal places')
        ->and(BillingPrice::query()->count())->toBe($before)
        ->and($publish('0')->amount_minor)->toBe(0);
});

test('only owners and administrators publish prices — the service refuses everyone else, whatever the page shows', function (): void {
    $starter = planPricingVersion('starter');
    $before = BillingPrice::query()->count();

    foreach ([PlatformRole::Sales, PlatformRole::Finance, PlatformRole::CustomerSuccess] as $role) {
        $operator = PlatformWorld::operator("{$role->value}@platform.test", $role);

        expect(fn () => app(TenantCommercialService::class)->publishPrice($starter, '1.00', 'INR', 'month', $operator))->toThrow(DomainException::class)
            ->and(fn () => app(PriceCatalogService::class)->publish($starter, Money::parse('1.00', 'INR'), BillingInterval::Month, $operator))->toThrow(DomainException::class, 'platform administrator');
    }

    expect(fn () => app(PriceCatalogService::class)->publish($starter, Money::parse('1.00', 'INR'), BillingInterval::Month, $this->billing->admins['paying']->fresh()))->toThrow(DomainException::class)
        ->and(BillingPrice::query()->count())->toBe($before);

    $this->actingAs(PlatformWorld::operator('finance2@platform.test', PlatformRole::Finance));
    Livewire::test(Plans::class)->assertActionHidden(TestAction::make('setPrice')->table($starter));
});

test('a new catalog price never reprices existing customers: subscriptions and issued invoices keep their amounts', function (): void {
    $subscription = $this->billing->subscribe('paying', 'growth', SubscriptionSource::Manual);
    $invoice = BillingInvoice::query()->withoutTenancy()->where('billing_subscription_id', $subscription->id)->sole();

    app(TenantCommercialService::class)->publishPrice(planPricingVersion('growth'), '5999.00', 'INR', 'month', $this->platform->administrator);

    expect(BillingSubscription::query()->withoutTenancy()->findOrFail($subscription->id)->amount_minor)->toBe(499900)
        ->and($invoice->fresh())->total_minor->toBe(499900)->billing_price_id->toBe($this->billing->prices['growth']->id);
});

test('publishing the amount already in force changes nothing; a price change is audited to its operator on the platform', function (): void {
    $starter = planPricingVersion('starter');
    $commercial = app(TenantCommercialService::class);
    $audits = fn (): int => AuditLog::query()->withoutTenancy()->where('action', 'billing_price_published')->count();
    $before = $audits();

    $same = $commercial->publishPrice($starter, '1999.00', 'INR', 'month', $this->platform->administrator);

    expect($same->id)->toBe($this->billing->prices['starter']->id)->and($audits())->toBe($before);

    $new = $commercial->publishPrice($starter, '2199.00', 'INR', 'month', $this->platform->administrator);
    $entry = AuditLog::query()->withoutTenancy()->where('action', 'billing_price_published')->where('auditable_id', $new->id)->sole();

    expect($entry)->actor_kind->toBe('platform')->user_id->toBe($this->platform->administrator->id)->tenant_id->toBeNull()
        ->and($entry->old_values['amount'])->toBe('1999.00')
        ->and(app(PlatformDirectory::class)->audit()->pluck('id')->all())->toContain($entry->id);
});

test('the code catalog sync never overwrites a plan an administrator has edited', function (): void {
    app(TenantCommercialService::class)->updatePlan('starter', 'Starter (2026)', 'For small teams', PlanStatus::Internal, $this->platform->administrator);

    app(PlanCatalogService::class)->sync();

    expect(Plan::query()->where('code', 'starter')->sole())
        ->name->toBe('Starter (2026)')->description->toBe('For small teams')->status->toBe(PlanStatus::Internal);
});
