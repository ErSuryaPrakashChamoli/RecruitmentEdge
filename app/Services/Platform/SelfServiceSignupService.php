<?php

namespace App\Services\Platform;

use App\Enums\PlatformEventSeverity;
use App\Enums\TenantStatus;
use App\Models\AuditLog;
use App\Models\Tenant;
use App\Services\ClientRegion;
use App\Services\Platform\Commercial\ProvisioningRequest;
use App\Services\Platform\Commercial\TenantProvisioningService;
use DomainException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Self-service sign-up: a visitor starts a trial workspace without a platform operator.
 *
 * It is the same provisioning as tenants:provision and the Create tenant page — defaults, the
 * configured plan, the owner's invitation (CHRO + ownership), then a trial — so nobody can sign in
 * until the owner accepts the emailed invitation, which proves the address. The plan and the trial
 * length come from config (platform.signup), never from the visitor. Off unless
 * PLATFORM_SIGNUP_ENABLED is true; a platform-wide daily ceiling bounds abuse beyond the per-IP
 * route throttle. Audit rows carry actor kind `self_service`; each sign-up is also an Info platform
 * event, so operators see new workspaces under Operations → Events.
 *
 * The answer never says whether the owner's address already has an identity (S1-01): an existing
 * identity is invited like a new one.
 */
class SelfServiceSignupService
{
    public const string DAILY_LIMIT_KEY = 'platform-signup:daily';

    public function __construct(
        private readonly TenantProvisioningService $provisioning,
        private readonly PlatformEvents $events,
    ) {}

    public static function isEnabled(): bool
    {
        return (bool) config('platform.signup.enabled');
    }

    /**
     * The countries a visitor may choose: those whose currency and time zone are known without asking.
     *
     * @return array<string, string>
     */
    public static function countries(): array
    {
        return array_filter(ClientRegion::countries(), fn (string $code): bool => ClientRegion::currencyOf($code) !== null && ClientRegion::timezoneOf($code) !== null, ARRAY_FILTER_USE_KEY);
    }

    /**
     * Provisions the trial workspace and invites its owner.
     *
     * @param  array{company: string, slug: string, name: string, email: string, country?: ?string}  $input
     *
     * @throws SignupRefused with a message the visitor may see
     */
    public function signUp(array $input): Tenant
    {
        if (! self::isEnabled()) {
            throw new SignupRefused('Sign-up is not available. Contact us to open a workspace.');
        }

        try {
            $request = new ProvisioningRequest(
                slug: $input['slug'],
                name: $input['company'],
                ownerEmail: $input['email'],
                planCode: (string) config('platform.signup.plan'),
                trialDays: (int) config('platform.signup.trial_days'),
                ownerName: $input['name'],
                country: $input['country'] ?? null,
            );
        } catch (DomainException $e) {
            throw new SignupRefused($e->getMessage());
        }

        $existing = Tenant::query()->where('slug', $request->slug)->first();

        // Only an unfinished provisioning of the same request is resumed; anything else owns the slug.
        if ($existing !== null && ($existing->provisioned_at !== null || $existing->status !== TenantStatus::Provisioning)) {
            throw SignupRefused::slugTaken();
        }

        $this->countAgainstDailyLimit();

        try {
            $tenant = AuditLog::asActor('self_service', null, fn (): Tenant => $this->provisioning->provision($request));
        } catch (DomainException $e) {
            if (Tenant::query()->where('slug', $request->slug)->exists()) {
                throw SignupRefused::slugTaken();
            }

            // The configured plan is missing or no longer offered: the platform's mistake, not the visitor's.
            report($e);

            throw new SignupRefused('Sign-up is not available right now. Contact us to open a workspace.');
        } catch (Throwable) {
            // The provisioning service has recorded the failure and raised a critical platform event.
            throw new SignupRefused('We could not finish setting up your workspace. Our team has been notified; try again later with the same details.');
        }

        rescue(fn () => $this->events->record('tenant.self_signup', PlatformEventSeverity::Info, "New self-service workspace: {$tenant->slug}", $tenant, ['plan' => $request->planCode, 'trial_days' => $request->trialDays]), report: true);
        Log::notice('platform.tenant_self_signup', ['tenant_id' => $tenant->getKey()]);

        return $tenant;
    }

    private function countAgainstDailyLimit(): void
    {
        $limit = max(0, (int) config('platform.signup.daily_limit'));

        if (RateLimiter::tooManyAttempts(self::DAILY_LIMIT_KEY, $limit)) {
            rescue(fn () => $this->events->record('tenant.self_signup_paused', PlatformEventSeverity::Warning, "Self-service sign-up reached its daily limit ({$limit})", null, [], 'self-signup-limit:'.now()->toDateString()), report: true);

            throw new SignupRefused('We have reached today\'s limit for new workspaces. Please try again tomorrow or contact us.');
        }

        RateLimiter::hit(self::DAILY_LIMIT_KEY, 86400);
    }
}
