<?php

namespace Database\Seeders;

use App\Enums\InvitationStatus;
use App\Enums\PlatformRole;
use App\Enums\TenantStatus;
use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\TenantInvitation;
use App\Models\User;
use App\Services\Identity\CredentialService;
use App\Services\Identity\TenantInvitationService;
use App\Services\Platform\Commercial\PlanCatalogService;
use App\Services\Platform\Commercial\ProvisioningRequest;
use App\Services\Platform\Commercial\TenantProvisioningService;
use App\Services\Platform\PlatformAccess;
use App\Services\Tenancy\TenantContext;
use DomainException;
use Illuminate\Database\Seeder;

/**
 * The first sign-ins of a new install, production included, run once after the migrations:
 * `php artisan db:seed --class=PlatformBootstrapSeeder --force`, with the accounts in .env
 * (config/platform.php bootstrap).
 *
 * - Platform administrator: created with the configured password when the address has no identity
 *   (an existing identity keeps its own password), then granted the administrator platform role
 *   through PlatformAccess (audited). It opens the platform panel only, never a tenant.
 * - First tenant (optional): provisioned through TenantProvisioningService, as tenants:provision
 *   does. With an owner password, the owner's invitation is accepted here (identity, CHRO and
 *   ownership all come from TenantInvitationService) and its link is never mailed; without one,
 *   the owner is invited by email. An existing tenant is never provisioned again.
 *
 * Idempotent: a second run creates nothing that exists and changes no password. Not part of
 * ProductionBaselineSeeder, which runs on every deployment and never creates logins.
 */
class PlatformBootstrapSeeder extends Seeder
{
    public function run(): void
    {
        TenantContext::current()->runWithoutTenant(function (): void {
            $this->platformAdministrator();
            $this->firstTenant();
        });
    }

    private function platformAdministrator(): void
    {
        $config = (array) config('platform.bootstrap.administrator');
        $email = User::normaliseEmail((string) ($config['email'] ?? ''));

        if ($email === '') {
            $this->command?->warn('PLATFORM_ADMIN_EMAIL is not set: no platform administrator seeded.');

            return;
        }

        $administrator = User::query()->whereEmailIs($email)->first();

        if ($administrator === null) {
            $administrator = $this->newIdentity($email, (string) ($config['name'] ?? ''), (string) ($config['password'] ?? ''), 'PLATFORM_ADMIN_PASSWORD');
            $this->command?->info("Platform administrator created: {$email}");
        } else {
            $this->command?->info("{$email} already exists: its password is unchanged.");
        }

        app(PlatformAccess::class)->grant($administrator, PlatformRole::Administrator, 'Initial platform administrator (PlatformBootstrapSeeder)');
        // Programme PB-005: the first administrator also owns the platform team (Platform team page).
        app(PlatformAccess::class)->grant($administrator, PlatformRole::Owner, 'Initial platform owner (PlatformBootstrapSeeder)');
    }

    private function firstTenant(): void
    {
        $config = (array) config('platform.bootstrap.tenant');
        $slug = trim((string) ($config['slug'] ?? ''));

        if ($slug === '') {
            $this->command?->info('BOOTSTRAP_TENANT_SLUG is not set: no tenant provisioned.');

            return;
        }

        $ownerEmail = User::normaliseEmail((string) ($config['owner_email'] ?? ''));
        $ownerName = trim((string) ($config['owner_name'] ?? '')) ?: 'Administrator';
        $ownerPassword = (string) ($config['owner_password'] ?? '');
        $ownerHasIdentity = $ownerEmail !== '' && User::query()->whereEmailIs($ownerEmail)->exists();
        $acceptsHere = $ownerHasIdentity || $ownerPassword !== '';

        if (! $ownerHasIdentity && $ownerPassword !== '') {
            // Checked before anything is provisioned, so a rejected password leaves no half-made tenant.
            $this->assertAcceptablePassword($ownerPassword, 'BOOTSTRAP_OWNER_PASSWORD');
        }

        $tenant = Tenant::query()->where('slug', $slug)->first();

        if ($tenant === null || $tenant->status === TenantStatus::Provisioning) {
            app(PlanCatalogService::class)->sync();

            $request = new ProvisioningRequest(slug: $slug, name: (string) ($config['name'] ?? ''), ownerEmail: $ownerEmail, planCode: (string) ($config['plan'] ?? ''), ownerName: $ownerName);
            $provision = fn (): Tenant => app(TenantProvisioningService::class)->provision($request);
            $tenant = $acceptsHere ? $this->withoutMail($provision) : $provision();

            $this->command?->info("Tenant {$tenant->slug} provisioned ({$tenant->status->label()}).");
        } else {
            $this->command?->info("Tenant {$slug} already exists: not provisioned again.");
        }

        if (! $acceptsHere) {
            $this->command?->warn("BOOTSTRAP_OWNER_PASSWORD is not set: {$ownerEmail} is invited by email to choose a password.");

            return;
        }

        TenantContext::current()->run($tenant, fn () => $this->acceptOwnerInvitation($tenant, $ownerEmail, $ownerName, $ownerPassword));
    }

    /**
     * Accepts the configured owner's pending invitation, so the owner signs in without the emailed
     * link: a new identity with the configured password, or the existing identity with its own.
     */
    private function acceptOwnerInvitation(Tenant $tenant, string $email, string $name, string $password): void
    {
        $invitation = TenantInvitation::query()
            ->where('email', $email)
            ->where('grants_ownership', true)
            ->where('status', InvitationStatus::Pending->value)
            ->latest('id')
            ->first();

        if ($invitation === null) {
            return;
        }

        $owner = User::query()->whereEmailIs($email)->first();
        $invitations = app(TenantInvitationService::class);

        $owner === null
            ? $invitations->acceptAsNewIdentity($invitation, $name, $password)
            : $invitations->accept($invitation, $owner);

        $this->command?->info("Owner of {$tenant->slug} (CHRO): {$email}".($owner === null ? '' : ' — signs in with its existing password'));
    }

    private function newIdentity(string $email, string $name, string $password, string $variable): User
    {
        $this->assertAcceptablePassword($password, $variable);

        $user = User::query()->forceCreate([
            'name' => mb_substr(trim($name) ?: 'Platform Administrator', 0, 255),
            'email' => $email,
            'password' => $password,
            'email_verified_at' => now(),
        ]);

        AuditLog::record($user, 'identity_created', null, ['source' => 'bootstrap']);

        return $user;
    }

    private function assertAcceptablePassword(string $password, string $variable): void
    {
        try {
            CredentialService::assertAcceptablePassword($password);
        } catch (DomainException $e) {
            throw new DomainException("{$variable}: {$e->getMessage()}", previous: $e);
        }
    }

    /**
     * The owner's password is set here, so the invitation link would be dead on arrival: its mail
     * goes to the in-memory mailer instead of the configured one (which may not be set up yet).
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withoutMail(callable $callback): mixed
    {
        $mailer = config('mail.default');
        config(['mail.default' => 'array']);

        try {
            return $callback();
        } finally {
            config(['mail.default' => $mailer]);
        }
    }
}
