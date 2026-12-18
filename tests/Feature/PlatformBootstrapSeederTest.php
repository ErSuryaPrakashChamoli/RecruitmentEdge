<?php

use App\Enums\AccessState;
use App\Enums\InvitationStatus;
use App\Enums\PlatformRole;
use App\Enums\TenantStatus;
use App\Models\PlatformOperator;
use App\Models\Tenant;
use App\Models\TenantInvitation;
use App\Models\User;
use App\Services\Platform\PlatformAccess;
use App\Services\Tenancy\TenantContext;
use Database\Seeders\PlatformBootstrapSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

/*
 * The first sign-ins of a new install: the platform administrator and, optionally, the first
 * tenant with its owner — created once from configuration, never with a default password, and
 * never changing an identity or tenant that already exists.
 */

/**
 * @param  array<string, mixed>  $tenant
 * @param  array<string, array{name: ?string, email: ?string, password: ?string}>  $team
 */
function bootstrapConfiguration(array $tenant = [], array $team = []): void
{
    config([
        'platform.bootstrap.administrator' => ['name' => 'Ops Admin', 'email' => 'Ops@Platform.test', 'password' => 'Platform-Admin-42!'],
        'platform.bootstrap.team' => $team,
        'platform.bootstrap.tenant' => [...['slug' => '', 'name' => 'Nova Hiring', 'plan' => 'enterprise', 'owner_name' => 'Nova Owner', 'owner_email' => 'owner@nova.test', 'owner_password' => 'Nova-Owner-Pass-42!'], ...$tenant],
    ]);
}

/**
 * The configured mailer, recording in memory. Mail::fake() would record every message whichever
 * mailer is configured, so it could not tell a mailed invitation from a suppressed one.
 *
 * @return Collection<int, mixed>
 */
function bootstrapOutbox(): Collection
{
    return Mail::mailer('outbox')->getSymfonyTransport()->messages();
}

beforeEach(function (): void {
    config(['mail.mailers.outbox' => ['transport' => 'array'], 'mail.default' => 'outbox']);
});

test('the platform administrator is created with the configured password and opens only the platform panel', function (): void {
    bootstrapConfiguration();

    $this->seed(PlatformBootstrapSeeder::class);

    $administrator = User::query()->whereEmailIs('ops@platform.test')->sole();
    expect($administrator->name)->toBe('Ops Admin')
        ->and(Hash::check('Platform-Admin-42!', $administrator->password))->toBeTrue()
        ->and(app(PlatformAccess::class)->holds($administrator, PlatformRole::Administrator))->toBeTrue()
        ->and(app(PlatformAccess::class)->holds($administrator, PlatformRole::Owner))->toBeTrue()
        ->and($administrator->canAccessPanel(Filament::getPanel('platform')))->toBeTrue()
        ->and($administrator->canAccessPanel(Filament::getPanel('admin')))->toBeFalse();
    expect(Tenant::query()->where('slug', '!=', 'acme')->exists())->toBeFalse();
});

test('an existing identity keeps its own password and is granted the platform role', function (): void {
    $existing = TenantContext::current()->runWithoutTenant(fn () => User::factory()->create(['email' => 'ops@platform.test', 'password' => 'Own-Chosen-Pass-42!']));
    bootstrapConfiguration();

    $this->seed(PlatformBootstrapSeeder::class);
    $this->seed(PlatformBootstrapSeeder::class);

    expect(User::query()->whereEmailIs('ops@platform.test')->count())->toBe(1)
        ->and(Hash::check('Own-Chosen-Pass-42!', $existing->fresh()->password))->toBeTrue()
        ->and(app(PlatformAccess::class)->holds($existing, PlatformRole::Administrator))->toBeTrue();
});

test('a password that fails the staff policy is refused and nothing is created', function (): void {
    bootstrapConfiguration(['slug' => 'nova-hiring']);
    config(['platform.bootstrap.administrator.password' => 'password']);

    expect(fn () => $this->seed(PlatformBootstrapSeeder::class))->toThrow(DomainException::class, 'PLATFORM_ADMIN_PASSWORD');

    expect(User::query()->whereEmailIs('ops@platform.test')->exists())->toBeFalse()
        ->and(Tenant::query()->where('slug', 'nova-hiring')->exists())->toBeFalse();
});

test('nothing is seeded while no administrator email is configured', function (): void {
    bootstrapConfiguration();
    config(['platform.bootstrap.administrator.email' => null]);

    $this->seed(PlatformBootstrapSeeder::class);

    expect(User::query()->whereEmailIs('ops@platform.test')->exists())->toBeFalse();
});

test('each configured platform team member is created with their password and holds only their role', function (): void {
    bootstrapConfiguration(team: [
        'sales' => ['name' => 'Sam Sales', 'email' => 'Sam@Platform.test', 'password' => 'Sales-Team-Pass-42!'],
        'finance' => ['name' => null, 'email' => 'finance@platform.test', 'password' => 'Finance-Team-Pass-42!'],
        'support' => ['name' => 'Nobody', 'email' => null, 'password' => null],
    ]);

    $this->seed(PlatformBootstrapSeeder::class);

    $sales = User::query()->whereEmailIs('sam@platform.test')->sole();
    expect($sales->name)->toBe('Sam Sales')
        ->and(Hash::check('Sales-Team-Pass-42!', $sales->password))->toBeTrue()
        ->and(app(PlatformAccess::class)->rolesOf($sales)->all())->toBe([PlatformRole::Sales])
        ->and($sales->canAccessPanel(Filament::getPanel('platform')))->toBeTrue()
        ->and($sales->canAccessPanel(Filament::getPanel('admin')))->toBeFalse();
    expect(User::query()->whereEmailIs('finance@platform.test')->sole()->name)->toBe('Finance');
    expect(PlatformOperator::query()->where('role', PlatformRole::Support->value)->exists())->toBeFalse();
});

test('an existing identity named for a team role keeps its own password and is granted the role', function (): void {
    $existing = TenantContext::current()->runWithoutTenant(fn () => User::factory()->create(['email' => 'support@platform.test', 'password' => 'Own-Chosen-Pass-42!']));
    bootstrapConfiguration(team: ['support' => ['name' => 'Sunil Support', 'email' => 'support@platform.test', 'password' => 'Configured-Pass-42!']]);

    $this->seed(PlatformBootstrapSeeder::class);

    expect(Hash::check('Own-Chosen-Pass-42!', $existing->fresh()->password))->toBeTrue()
        ->and(app(PlatformAccess::class)->holds($existing, PlatformRole::Support))->toBeTrue();
});

test('a team password that fails the staff policy is refused before any team member is created', function (): void {
    bootstrapConfiguration(['slug' => 'nova-hiring'], team: [
        'sales' => ['name' => 'Sam Sales', 'email' => 'sam@platform.test', 'password' => 'Sales-Team-Pass-42!'],
        'customer_success' => ['name' => 'Cara Success', 'email' => 'cara@platform.test', 'password' => 'password'],
    ]);

    expect(fn () => $this->seed(PlatformBootstrapSeeder::class))->toThrow(DomainException::class, 'PLATFORM_CUSTOMER_SUCCESS_PASSWORD');

    expect(User::query()->whereEmailIs('sam@platform.test')->exists())->toBeFalse()
        ->and(User::query()->whereEmailIs('cara@platform.test')->exists())->toBeFalse()
        ->and(Tenant::query()->where('slug', 'nova-hiring')->exists())->toBeFalse();
});

test('a team role revoked since the first run is not granted again', function (): void {
    bootstrapConfiguration(team: ['compliance' => ['name' => 'Chen Compliance', 'email' => 'chen@platform.test', 'password' => 'Compliance-Pass-42!']]);
    $this->seed(PlatformBootstrapSeeder::class);
    $compliance = User::query()->whereEmailIs('chen@platform.test')->sole();
    app(PlatformAccess::class)->revoke($compliance, PlatformRole::Compliance, 'Moved to another team');

    $this->seed(PlatformBootstrapSeeder::class);

    expect(app(PlatformAccess::class)->holds($compliance, PlatformRole::Compliance))->toBeFalse();
});

test('the first tenant is provisioned and its owner signs in with the configured password, without a mailed link', function (): void {
    bootstrapConfiguration(['slug' => 'nova-hiring']);

    $this->seed(PlatformBootstrapSeeder::class);

    $tenant = Tenant::query()->where('slug', 'nova-hiring')->sole();
    $owner = User::query()->whereEmailIs('owner@nova.test')->sole();
    expect($tenant)
        ->name->toBe('Nova Hiring')
        ->status->toBe(TenantStatus::Active)
        ->and($tenant->planAssignments()->withoutTenancy()->where('is_current', true)->sole()->planVersion->plan->code)->toBe('enterprise');
    expect($owner->memberships()->where('tenant_id', $tenant->id)->sole())
        ->status->toBe(AccessState::Active)
        ->is_owner->toBeTrue();
    expect(Hash::check('Nova-Owner-Pass-42!', $owner->password))->toBeTrue()
        ->and(TenantContext::current()->run($tenant, fn (): bool => $owner->fresh()->hasRole('chro')))->toBeTrue()
        ->and($owner->canAccessPanel(Filament::getPanel('platform')))->toBeFalse();
    expect(bootstrapOutbox())->toBeEmpty();
    expect(config('mail.default'))->toBe('outbox');
});

test('without an owner password the owner is invited by email and no identity is created for them', function (): void {
    bootstrapConfiguration(['slug' => 'nova-hiring', 'owner_password' => null]);

    $this->seed(PlatformBootstrapSeeder::class);

    $tenant = Tenant::query()->where('slug', 'nova-hiring')->sole();
    expect(User::query()->whereEmailIs('owner@nova.test')->exists())->toBeFalse()
        ->and(TenantContext::current()->run($tenant, fn () => TenantInvitation::query()->where('email', 'owner@nova.test')->sole()->status))->toBe(InvitationStatus::Pending);
    expect(bootstrapOutbox()->sole()->getEnvelope()->getRecipients()[0]->getAddress())->toBe('owner@nova.test');
});

test('an owner who already has an identity joins with their own password', function (): void {
    bootstrapConfiguration(['slug' => 'nova-hiring', 'owner_email' => 'ops@platform.test', 'owner_password' => null]);

    $this->seed(PlatformBootstrapSeeder::class);

    $tenant = Tenant::query()->where('slug', 'nova-hiring')->sole();
    $identity = User::query()->whereEmailIs('ops@platform.test')->sole();
    expect($identity->memberships()->where('tenant_id', $tenant->id)->sole()->is_owner)->toBeTrue()
        ->and(Hash::check('Platform-Admin-42!', $identity->password))->toBeTrue();
    expect(bootstrapOutbox())->toBeEmpty();
});

test('an existing tenant is not provisioned again', function (): void {
    bootstrapConfiguration(['slug' => 'acme', 'name' => 'Renamed', 'owner_email' => 'someone@acme.test']);

    $this->seed(PlatformBootstrapSeeder::class);

    expect($this->tenant->fresh()->name)->toBe('Acme Hiring')
        ->and(User::query()->whereEmailIs('someone@acme.test')->exists())->toBeFalse();
});

test('an owner password that fails the staff policy leaves no tenant behind', function (): void {
    bootstrapConfiguration(['slug' => 'nova-hiring', 'owner_password' => 'short']);

    expect(fn () => $this->seed(PlatformBootstrapSeeder::class))->toThrow(DomainException::class, 'BOOTSTRAP_OWNER_PASSWORD');

    expect(Tenant::query()->where('slug', 'nova-hiring')->exists())->toBeFalse();
});
