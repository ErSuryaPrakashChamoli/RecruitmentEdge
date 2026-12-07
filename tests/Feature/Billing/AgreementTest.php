<?php

use App\Enums\AgreementRenewal;
use App\Enums\AgreementStatus;
use App\Enums\PlatformRole;
use App\Enums\SubscriptionSource;
use App\Enums\SubscriptionStatus;
use App\Filament\Platform\Pages\Agreements;
use App\Models\AuditLog;
use App\Models\BillingAgreement;
use App\Models\BillingInvoice;
use App\Models\BillingPrice;
use App\Models\BillingSubscription;
use App\Models\Tenant;
use App\Models\TenantPlanAssignment;
use App\Models\User;
use App\Services\Platform\Commercial\PlanAssignmentService;
use App\Services\Platform\PlatformDirectory;
use App\Services\Platform\TenantCommercialService;
use App\Services\Tenancy\TenantContext;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Billing\BillingWorld;
use Tests\Feature\Platform\PlatformWorld;

/*
 * Programme Phase 2 (PB-006 / PB-008, decision PD-03): a customer's negotiated deal is an agreement,
 * separate from the catalog — proposed by sales, approved by someone else, billed from its start
 * date, never rewriting an issued invoice or the list price, and only replaced by an amendment.
 */
beforeEach(function (): void {
    $this->platform = PlatformWorld::build($this->tenant);
    $this->billing = BillingWorld::build();
    $this->sales = PlatformWorld::operator('sales@platform.test', PlatformRole::Sales);
    $this->finance = PlatformWorld::operator('finance@platform.test', PlatformRole::Finance);
    $this->owner = PlatformWorld::operator('owner@platform.test', PlatformRole::Owner);
    Filament::setCurrentPanel('platform');
});

/**
 * @param  array<string, mixed>  $overrides
 */
function agreementTestTerms(array $overrides = []): array
{
    return [
        'reference' => 'MSA-2026-001',
        'plan_version_id' => app(PlanAssignmentService::class)->latestVersion('growth')->id,
        'currency' => 'INR',
        'interval' => 'month',
        'amount' => '3000.00',
        'starts_on' => today()->toDateString(),
        'ends_on' => today()->addYear()->toDateString(),
        'renewal' => AgreementRenewal::AutoRenew->value,
        'payment_terms_days' => 30,
        ...$overrides,
    ];
}

function agreementTestPropose(Tenant $tenant, User $operator, array $overrides = []): BillingAgreement
{
    return app(TenantCommercialService::class)->proposeAgreement($tenant, agreementTestTerms($overrides), 'Signed order form', $operator);
}

function agreementTestApprove(Tenant $tenant, BillingAgreement $agreement, User $approver): BillingAgreement
{
    return app(TenantCommercialService::class)->approveAgreement($tenant, $agreement->id, 'Checked against the signed contract', $approver);
}

function agreementTestSubscription(Tenant $tenant): ?BillingSubscription
{
    return BillingSubscription::query()->withoutTenancy()->where('tenant_id', $tenant->id)->latest('id')->first();
}

function agreementTestInvoices(Tenant $tenant): mixed
{
    return BillingInvoice::query()->withoutTenancy()->where('tenant_id', $tenant->id)->orderBy('id')->get();
}

test('sales proposes a discounted deal, finance approves it, and the tenant is billed the negotiated price on its payment terms', function (): void {
    $tenant = $this->billing->tenant('paying');
    $agreement = agreementTestPropose($tenant, $this->sales, ['amount' => null, 'discount_percent' => '20']);

    expect($agreement)->status->toBe(AgreementStatus::Proposed)
        ->list_amount_minor->toBe(499900)->discount_basis_points->toBe(2000)->amount_minor->toBe(399920)
        ->and(agreementTestSubscription($tenant))->toBeNull();

    $this->travelTo(now()->startOfDay()->addHours(10));
    agreementTestApprove($tenant, $agreement, $this->finance);

    $subscription = agreementTestSubscription($tenant);
    $invoice = agreementTestInvoices($tenant)->sole();

    expect($agreement->fresh())->status->toBe(AgreementStatus::Active)->is_current->toBeTrue()->decided_by->toBe($this->finance->id)
        ->and($subscription)->source->toBe(SubscriptionSource::Contract)->status->toBe(SubscriptionStatus::Active)
        ->amount_minor->toBe(399920)->billing_agreement_id->toBe($agreement->id)->contract_reference->toBe('MSA-2026-001')
        ->and($invoice->total_minor)->toBe(399920)
        ->and($invoice->due_at->equalTo($invoice->issued_at->copy()->addDays(30)))->toBeTrue()
        // The list price is untouched: other customers still buy growth at 4,999.00.
        ->and(BillingPrice::query()->where('is_current', true)->where('plan_version_id', $agreement->plan_version_id)->where('interval', 'month')->value('amount_minor'))->toBe(499900);

    $audit = AuditLog::query()->withoutTenancy()->where('tenant_id', $tenant->id)->whereIn('action', ['agreement_proposed', 'agreement_approved'])->orderBy('id')->get();
    expect($audit->pluck('user_id')->all())->toBe([$this->sales->id, $this->finance->id])
        ->and($audit->pluck('actor_kind')->unique()->all())->toBe(['platform'])
        ->and(app(PlatformDirectory::class)->recentAudit($tenant)->pluck('action')->all())->toContain('agreement_approved', 'agreement_activated');
});

test('the proposer never approves their own agreement, unless the second approver is switched off', function (): void {
    $tenant = $this->billing->tenant('paying');
    $agreement = agreementTestPropose($tenant, $this->owner);

    expect(fn () => agreementTestApprove($tenant, $agreement, $this->owner))->toThrow(DomainException::class, 'Someone other than the proposer')
        ->and(fn () => agreementTestApprove($tenant, $agreement, $this->sales))->toThrow(DomainException::class, 'platform.agreements.approve')
        ->and($agreement->fresh()->status)->toBe(AgreementStatus::Proposed);

    config(['billing.agreements.second_approver' => false]);
    agreementTestApprove($tenant, $agreement, $this->owner);

    expect($agreement->fresh()->status)->toBe(AgreementStatus::Active)
        ->and(AuditLog::query()->withoutTenancy()->where('tenant_id', $tenant->id)->where('action', 'agreement_approved')->sole()->changes['self_approved'])->toBeTrue();
});

test('a catalog plan change never replaces a negotiated price; an amendment supersedes it from the next period', function (): void {
    $tenant = $this->billing->tenant('paying');
    $first = agreementTestApprove($tenant, agreementTestPropose($tenant, $this->sales), $this->finance);

    expect(fn () => app(TenantCommercialService::class)->changeSubscriptionPlan($tenant, $this->billing->prices['starter']->id, 'Cheaper', $this->platform->administrator))
        ->toThrow(DomainException::class, 'propose an amended agreement')
        ->and(agreementTestSubscription($tenant)->amount_minor)->toBe(300000);

    $amendment = agreementTestApprove($tenant, agreementTestPropose($tenant, $this->sales, ['reference' => 'MSA-2026-001-A1', 'amount' => '3500.00', 'payment_terms_days' => 15]), $this->finance);

    expect($first->fresh())->status->toBe(AgreementStatus::Superseded)->is_current->toBeNull()
        ->and($amendment->fresh())->status->toBe(AgreementStatus::Active)->supersedes_id->toBe($first->id)
        ->and(agreementTestSubscription($tenant))->amount_minor->toBe(350000)->billing_agreement_id->toBe($amendment->id)
        // The invoice already issued under the first agreement is never rewritten.
        ->and(agreementTestInvoices($tenant)->sole()->total_minor)->toBe(300000)
        ->and(BillingSubscription::query()->withoutTenancy()->where('tenant_id', $tenant->id)->count())->toBe(1);
});

test('an agreement waits for its start date, and one that expires cancels the subscription at the end of its period', function (): void {
    $tenant = $this->billing->tenant('paying');
    // A 20-day term inside the first monthly period, so the period end is still ahead when it expires.
    $agreement = agreementTestPropose($tenant, $this->sales, ['starts_on' => today()->addDays(10)->toDateString(), 'ends_on' => today()->addDays(30)->toDateString(), 'renewal' => AgreementRenewal::Expire->value]);
    agreementTestApprove($tenant, $agreement, $this->finance);

    expect($agreement->fresh()->status)->toBe(AgreementStatus::Approved)
        ->and(agreementTestSubscription($tenant))->toBeNull();

    $this->travel(10)->days();
    $this->artisan('billing:sweep')->assertSuccessful();

    expect($agreement->fresh()->status)->toBe(AgreementStatus::Active)
        ->and(agreementTestSubscription($tenant)->billing_agreement_id)->toBe($agreement->id);

    $this->travel(21)->days();
    $this->artisan('billing:sweep')->assertSuccessful();

    expect($agreement->fresh())->status->toBe(AgreementStatus::Expired)->is_current->toBeNull()
        ->and(agreementTestSubscription($tenant)->status)->toBe(SubscriptionStatus::Cancelling);
});

test('a client-specific internal package is sold through an agreement, and only through one', function (): void {
    $tenant = $this->billing->tenant('paying');
    $internal = app(PlanAssignmentService::class)->latestVersion('legacy');

    expect(fn () => app(TenantCommercialService::class)->subscribe($tenant, SubscriptionSource::Contract, ['plan' => 'legacy', 'amount' => '100.00', 'currency' => 'INR', 'interval' => 'month', 'contract_reference' => 'X'], 'Direct', $this->platform->administrator))
        ->toThrow(DomainException::class, 'cannot be purchased');

    agreementTestApprove($tenant, agreementTestPropose($tenant, $this->sales, ['plan_version_id' => $internal->id, 'amount' => '8000.00']), $this->finance);

    expect(agreementTestSubscription($tenant)->plan_version_id)->toBe($internal->id)
        ->and(TenantContext::current()->run($tenant, fn () => TenantPlanAssignment::query()->where('is_current', true)->value('plan_version_id')))->toBe($internal->id);
});

test('terms are checked, an agreement belongs to its tenant, and its terms never change', function (): void {
    $tenant = $this->billing->tenant('paying');
    $propose = fn (array $overrides) => agreementTestPropose($tenant, $this->sales, $overrides);

    expect(fn () => $propose(['starts_on' => today()->subDay()->toDateString()]))->toThrow(DomainException::class, 'never starts in the past')
        ->and(fn () => $propose(['discount_percent' => '10']))->toThrow(DomainException::class, 'not both')
        ->and(fn () => $propose(['amount' => null, 'discount_percent' => '10', 'currency' => 'USD']))->toThrow(DomainException::class, 'no current list price')
        ->and(fn () => $propose(['ends_on' => today()->toDateString()]))->toThrow(DomainException::class, 'after its start')
        ->and(fn () => $propose(['amount' => 'lots']))->toThrow(DomainException::class)
        ->and(BillingAgreement::query()->withoutTenancy()->count())->toBe(0);

    // A tenant billed monthly in INR cannot take a yearly agreement until that subscription ends.
    $this->billing->subscribe('other', 'growth', SubscriptionSource::Manual);
    expect(fn () => agreementTestPropose($this->billing->tenant('other'), $this->sales, ['interval' => 'year']))->toThrow(DomainException::class, 'another currency or interval');

    $agreement = $propose([]);

    expect(fn () => agreementTestPropose($tenant, $this->sales, ['reference' => 'MSA-2']))->toThrow(DomainException::class, 'withdraw it before')
        ->and(fn () => agreementTestApprove($this->billing->tenant('other'), $agreement, $this->finance))->toThrow(DomainException::class, 'not one of')
        ->and(fn () => TenantContext::current()->run($tenant, fn () => $agreement->fresh()->forceFill(['amount_minor' => 1])->save()))->toThrow(LogicException::class)
        ->and(fn () => TenantContext::current()->run($tenant, fn () => $agreement->fresh()->delete()))->toThrow(LogicException::class);

    app(TenantCommercialService::class)->withdrawAgreement($tenant, $agreement->id, 'Customer asked for changes', $this->sales);
    expect($agreement->fresh()->status)->toBe(AgreementStatus::Withdrawn);
});

test('the agreements page: sales proposes, finance approves, neither sees the other\'s decision', function (): void {
    $tenant = $this->billing->tenant('paying');

    $this->actingAs($this->sales);
    Livewire::test(Agreements::class)
        ->callAction(TestAction::make('propose')->table(), data: [...agreementTestTerms(['amount' => '2500.00']), 'tenant_id' => $tenant->id, 'pricing' => 'amount', 'notice_days' => 60, 'reason' => 'Order form signed'])
        ->assertNotified('Agreement proposed for approval');

    $agreement = BillingAgreement::query()->withoutTenancy()->where('tenant_id', $tenant->id)->sole();
    Livewire::test(Agreements::class)->assertTableActionHidden('approve', $agreement)->assertTableActionVisible('withdraw', $agreement);

    $this->actingAs($this->finance);
    Livewire::test(Agreements::class)->assertActionHidden(TestAction::make('propose')->table())
        ->callTableAction('approve', $agreement, ['reason' => 'Matches the contract'])
        ->assertNotified('Agreement approved');

    expect($agreement->fresh())->status->toBe(AgreementStatus::Active)->notice_days->toBe(60)
        ->and(agreementTestSubscription($tenant)->amount_minor)->toBe(250000);

    $this->actingAs($this->platform->support);
    $this->get(Agreements::getUrl(panel: 'platform'))->assertForbidden();
});
