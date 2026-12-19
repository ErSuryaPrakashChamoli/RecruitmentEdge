<?php

use App\Enums\InvoiceStatus;
use App\Enums\PlatformCapability;
use App\Enums\PlatformRole;
use App\Enums\SubscriptionSource;
use App\Enums\TenantStatus;
use App\Filament\Platform\Pages\CreateTenant;
use App\Filament\Platform\Pages\Invoices;
use App\Filament\Platform\Pages\Plans;
use App\Filament\Platform\Pages\PlatformTeam;
use App\Models\AuditLog;
use App\Models\BillingInvoice;
use App\Models\PlatformOperator;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Platform\PlatformAccess;
use App\Services\Platform\PlatformAuthorization;
use App\Services\Platform\PlatformTeamService;
use App\Services\Platform\TenantAdministrationService;
use App\Services\Platform\TenantCommercialService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Billing\BillingWorld;
use Tests\Feature\Platform\PlatformWorld;

/*
 * Programme Phase 2 (PB-004, PB-005): the business team's platform roles map onto capabilities —
 * sales and customer success onboard, finance handles money, the owner manages the team — and each
 * service refuses what a role does not hold, whatever the page shows.
 */
beforeEach(function (): void {
    $this->platform = PlatformWorld::build($this->tenant);
    $this->billing = BillingWorld::build();
    $this->owner = PlatformWorld::operator('owner@platform.test', PlatformRole::Owner);
    $this->sales = PlatformWorld::operator('sales@platform.test', PlatformRole::Sales);
    $this->success = PlatformWorld::operator('success@platform.test', PlatformRole::CustomerSuccess);
    $this->finance = PlatformWorld::operator('finance@platform.test', PlatformRole::Finance);
    Filament::setCurrentPanel('platform');
});

function platformRolesCapabilities(User $operator): array
{
    $authorization = app(PlatformAuthorization::class);

    return collect(PlatformCapability::cases())->filter(fn (PlatformCapability $capability): bool => $authorization->can($operator, $capability))->values()->all();
}

function platformRolesInvoice(Tenant $tenant): BillingInvoice
{
    return BillingInvoice::query()->withoutTenancy()->where('tenant_id', $tenant->id)->latest('id')->firstOrFail();
}

test('each business role holds exactly its capabilities, and none reaches a tenant', function (): void {
    expect(platformRolesCapabilities($this->owner))->toBe([
        PlatformCapability::TenantsView, PlatformCapability::TenantsManage, PlatformCapability::AuditView, PlatformCapability::OperationsView,
        PlatformCapability::DeletionManage, PlatformCapability::CommercialManage, PlatformCapability::TenantsOnboard, PlatformCapability::CommercialView,
        PlatformCapability::BillingManage, PlatformCapability::AgreementsPropose, PlatformCapability::AgreementsApprove, PlatformCapability::TeamManage,
        PlatformCapability::SupportCasesManage, PlatformCapability::WebsiteManage, PlatformCapability::WebsiteLeads,
    ])
        // The public website: owners and administrators run it; sales works the enquiries it brings in.
        ->and(platformRolesCapabilities($this->sales))->toBe([PlatformCapability::TenantsView, PlatformCapability::TenantsOnboard, PlatformCapability::CommercialView, PlatformCapability::AgreementsPropose, PlatformCapability::WebsiteLeads])
        ->and(platformRolesCapabilities($this->success))->toBe([PlatformCapability::TenantsView, PlatformCapability::OperationsView, PlatformCapability::TenantsOnboard, PlatformCapability::CommercialView, PlatformCapability::SupportCasesManage])
        ->and(platformRolesCapabilities($this->finance))->toBe([PlatformCapability::TenantsView, PlatformCapability::AuditView, PlatformCapability::CommercialView, PlatformCapability::BillingManage, PlatformCapability::AgreementsApprove]);

    foreach ([$this->owner, $this->sales, $this->success, $this->finance] as $operator) {
        expect($operator->memberships()->count())->toBe(0)
            ->and($operator->canAccessTenant($this->tenant))->toBeFalse()
            ->and($operator->canAccessPanel(Filament::getPanel('platform')))->toBeTrue();
    }
});

test('sales provisions a whole tenant — plan and trial included — but cannot suspend it or take money', function (): void {
    $tenant = app(TenantCommercialService::class)->provision(['slug' => 'nova-hiring', 'name' => 'Nova', 'owner_email' => 'owner@nova.test', 'plan' => 'growth', 'trial_days' => 14], $this->sales);

    expect($tenant->status)->toBe(TenantStatus::Trial)
        ->and(AuditLog::query()->withoutTenancy()->where('tenant_id', $tenant->id)->where('action', 'tenant_provisioned')->sole())
        ->actor_kind->toBe('platform')->user_id->toBe($this->sales->id)
        ->and(fn () => app(TenantAdministrationService::class)->suspend($tenant, 'No', $this->sales))->toThrow(DomainException::class, 'platform.tenants.manage');

    $this->billing->subscribe('paying', 'growth', SubscriptionSource::Manual);
    $invoice = platformRolesInvoice($this->billing->tenant('paying'));

    expect(fn () => app(TenantCommercialService::class)->recordFullPayment($this->billing->tenant('paying'), $invoice->id, 'UTR 1', 'Paid', $this->sales))->toThrow(DomainException::class, 'platform.billing.manage')
        ->and($invoice->fresh()->status)->toBe(InvoiceStatus::Open);
});

test('customer success extends a trial but cannot cancel the tenant', function (): void {
    $trialing = $this->billing->tenant('trialing');
    $before = $trialing->trial_ends_at;

    app(TenantAdministrationService::class)->extendTrial($trialing, 7, 'Pilot needs another week', $this->success);

    expect($trialing->fresh()->trial_ends_at->equalTo($before->copy()->addDays(7)))->toBeTrue()
        ->and(fn () => app(TenantAdministrationService::class)->cancel($trialing, 'No', $this->success))->toThrow(DomainException::class)
        ->and($trialing->fresh()->status)->toBe(TenantStatus::Trial);
});

test('finance records a payment and voids an invoice, but cannot provision or change a subscription', function (): void {
    $this->billing->subscribe('paying', 'growth', SubscriptionSource::Manual);
    $tenant = $this->billing->tenant('paying');

    app(TenantCommercialService::class)->recordFullPayment($tenant, platformRolesInvoice($tenant)->id, 'NEFT UTR 77', 'Bank transfer', $this->finance);

    expect(platformRolesInvoice($tenant)->status)->toBe(InvoiceStatus::Paid)
        ->and(AuditLog::query()->withoutTenancy()->where('tenant_id', $tenant->id)->where('action', 'payment_recorded_manually')->sole())
        ->actor_kind->toBe('platform')->user_id->toBe($this->finance->id)
        ->and(fn () => app(TenantCommercialService::class)->provision(['slug' => 'nova-hiring', 'name' => 'Nova', 'owner_email' => 'owner@nova.test', 'plan' => 'growth'], $this->finance))->toThrow(DomainException::class)
        ->and(fn () => app(TenantCommercialService::class)->cancelSubscription($tenant, false, 'No', $this->finance))->toThrow(DomainException::class, 'platform.commercial.manage')
        ->and(Tenant::query()->where('slug', 'nova-hiring')->exists())->toBeFalse();
});

test('pages show each role its own work: sales onboards and reads the catalog, finance takes payments, only the owner sees the team', function (): void {
    $this->billing->subscribe('paying', 'growth', SubscriptionSource::Manual);
    $invoice = platformRolesInvoice($this->billing->tenant('paying'));

    $this->actingAs($this->sales);
    $this->get(CreateTenant::getUrl(panel: 'platform'))->assertOk();
    $this->get(PlatformTeam::getUrl(panel: 'platform'))->assertForbidden();
    Livewire::test(Plans::class)->assertActionHidden(TestAction::make('createPlan')->table());
    Livewire::test(Invoices::class)->assertTableActionHidden('recordPayment', $invoice);

    $this->actingAs($this->finance);
    $this->get(CreateTenant::getUrl(panel: 'platform'))->assertForbidden();
    Livewire::test(Invoices::class)->assertTableActionVisible('recordPayment', $invoice);

    $this->actingAs($this->platform->administrator);
    $this->get(PlatformTeam::getUrl(panel: 'platform'))->assertForbidden();
    Livewire::test(Plans::class)->assertActionVisible(TestAction::make('createPlan')->table());

    $this->actingAs($this->owner);
    $this->get(PlatformTeam::getUrl(panel: 'platform'))->assertOk();
});

test('the owner adds a new person from the team page: identity without a known password, role granted, attributed', function (): void {
    $this->actingAs($this->owner);

    Livewire::test(PlatformTeam::class)
        ->callTableAction('grant', data: ['email' => 'New.Seller@Platform.test', 'name' => 'New Seller', 'role' => PlatformRole::Sales->value, 'reason' => 'Joined the sales team'])
        ->assertNotified('Role granted');

    $member = User::query()->whereEmailIs('new.seller@platform.test')->sole();

    expect(app(PlatformAccess::class)->holds($member, PlatformRole::Sales))->toBeTrue()
        ->and($member->memberships()->count())->toBe(0)
        ->and(AuditLog::query()->withoutTenancy()->whereNull('tenant_id')->where('action', 'platform_role_granted')->where('auditable_id', PlatformOperator::query()->where('user_id', $member->id)->value('id'))->sole())
        ->actor_kind->toBe('platform')->user_id->toBe($this->owner->id);
});

test('nobody but an owner manages the team, and nobody changes their own roles', function (): void {
    expect(fn () => app(PlatformTeamService::class)->grant($this->sales, PlatformRole::Finance, 'Promotion', $this->platform->administrator))->toThrow(DomainException::class, 'platform.team.manage')
        ->and(fn () => app(PlatformTeamService::class)->grant($this->owner, PlatformRole::Support, 'Myself', $this->owner))->toThrow(DomainException::class, 'own platform roles')
        ->and(fn () => app(PlatformTeamService::class)->revoke($this->owner, PlatformRole::Owner, 'Leaving', $this->owner))->toThrow(DomainException::class, 'own platform roles')
        ->and(app(PlatformAccess::class)->holds($this->sales, PlatformRole::Finance))->toBeFalse();

    app(PlatformTeamService::class)->grant($this->sales, PlatformRole::Finance, 'Covers finance in December', $this->owner);
    app(PlatformTeamService::class)->revoke($this->sales, PlatformRole::Finance, 'Back to sales only', $this->owner);

    expect(app(PlatformAccess::class)->holds($this->sales, PlatformRole::Finance))->toBeFalse()
        ->and(app(PlatformAccess::class)->holds($this->sales, PlatformRole::Sales))->toBeTrue();
});

test('an owner removed by another owner can no longer remove anyone, so an owner always remains', function (): void {
    $second = PlatformWorld::operator('owner2@platform.test', PlatformRole::Owner);

    app(PlatformTeamService::class)->revoke($second, PlatformRole::Owner, 'Left the company', $this->owner);

    // The removed owner's stale screen: refused, on the capability and again under the owners' lock.
    expect(fn () => app(PlatformTeamService::class)->revoke($this->owner, PlatformRole::Owner, 'Revenge', $second))->toThrow(DomainException::class)
        ->and(app(PlatformAccess::class)->holds($this->owner, PlatformRole::Owner))->toBeTrue()
        ->and(PlatformOperator::query()->where('role', PlatformRole::Owner->value)->whereNull('revoked_at')->count())->toBe(1);
});
