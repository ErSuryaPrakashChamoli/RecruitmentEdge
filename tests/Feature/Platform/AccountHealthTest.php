<?php

use App\Enums\AgreementRenewal;
use App\Enums\Entitlement;
use App\Enums\PlatformRole;
use App\Enums\SubscriptionSource;
use App\Filament\Platform\Widgets\AccountHealth;
use App\Models\BillingInvoice;
use App\Models\Tenant;
use App\Services\Platform\Commercial\EntitlementOverrideService;
use App\Services\Platform\Commercial\PlanAssignmentService;
use App\Services\Platform\PlatformDirectory;
use App\Services\Platform\TenantCommercialService;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Billing\BillingWorld;
use Tests\Feature\Platform\PlatformWorld;

/*
 * Programme Phase 2 (PB-010): the accounts the business team acts on next, counted from stored
 * records — overdue money, trials and terms ending, renewals, deals awaiting approval, owners who
 * have not joined, tenants close to a limit.
 */
beforeEach(function (): void {
    $this->platform = PlatformWorld::build($this->tenant);
    $this->billing = BillingWorld::build();
    $this->sales = PlatformWorld::operator('sales@platform.test', PlatformRole::Sales);
    $this->finance = PlatformWorld::operator('finance@platform.test', PlatformRole::Finance);
    Filament::setCurrentPanel('platform');
});

function accountHealthNow(): array
{
    return app(PlatformDirectory::class)->accountHealth();
}

test('an invoice counts as overdue only after its due date, which follows the agreement\'s payment terms', function (): void {
    $this->billing->subscribe('paying', 'growth', SubscriptionSource::Manual);
    $commercial = app(TenantCommercialService::class);
    $agreement = $commercial->proposeAgreement($this->billing->tenant('trialing'), [
        'reference' => 'MSA-7', 'plan_version_id' => app(PlanAssignmentService::class)->latestVersion('starter')->id, 'currency' => 'INR', 'interval' => 'month',
        'amount' => '1500.00', 'starts_on' => today()->toDateString(), 'ends_on' => today()->addDays(45)->toDateString(), 'renewal' => AgreementRenewal::AutoRenew->value, 'payment_terms_days' => 30,
    ], 'Signed', $this->sales);

    expect(accountHealthNow())->overdue_invoices->toBe(0)->agreements_pending->toBe(1)->agreements_ending->toBe(0);

    $commercial->approveAgreement($this->billing->tenant('trialing'), $agreement->id, 'Checked', $this->finance);
    $this->travel(2)->days();

    // The manual invoice was due on issue; the agreement's (if issued) has 30 days.
    expect(accountHealthNow())->overdue_invoices->toBe(1)->agreements_pending->toBe(0)->agreements_ending->toBe(1);
});

test('trials ending within a week, annual renewals within 60 days and owners who have not joined are counted', function (): void {
    $before = accountHealthNow();
    Tenant::factory()->trial(3)->create(['slug' => 'ending-soon']);
    $this->billing->subscribe('other', 'growthYearly', SubscriptionSource::Manual);
    // A manual subscription is Active once its first invoice is paid.
    $invoice = BillingInvoice::query()->withoutTenancy()->where('tenant_id', $this->billing->tenant('other')->id)->sole();
    app(TenantCommercialService::class)->recordFullPayment($this->billing->tenant('other'), $invoice->id, 'UTR 55', 'Paid', $this->finance);

    $after = accountHealthNow();
    expect($after['trials_ending'])->toBe($before['trials_ending'] + 1)
        ->and($after['awaiting_owner'])->toBe($before['awaiting_owner'] + 1)
        ->and($after['annual_renewals'])->toBe(0);

    $this->travel(320)->days();
    expect(accountHealthNow()['annual_renewals'])->toBe(1);
});

test('a tenant at 80 % or more of a limit is flagged with its usage', function (): void {
    $tenant = $this->billing->tenant('paying');
    $flagged = fn (): array => collect(accountHealthNow()['usage_warnings'])->where('slug', 'paying-co')->values()->all();

    expect($flagged())->toBe([]);

    app(EntitlementOverrideService::class)->set($tenant, Entitlement::MembersActiveMax, 1, 'Single-seat pilot');

    expect($flagged())->toBe([['tenant' => 'Paying Co', 'slug' => 'paying-co', 'label' => Entitlement::MembersActiveMax->label(), 'used' => 1, 'limit' => 1]]);
});

test('the accounts widget is for those who see commercials', function (): void {
    $this->actingAs($this->finance);
    Livewire::test(AccountHealth::class)->assertSee('Overdue invoices')->assertSee('Awaiting owner sign-up');

    $this->actingAs($this->platform->support);
    expect(AccountHealth::canView())->toBeFalse();
});
