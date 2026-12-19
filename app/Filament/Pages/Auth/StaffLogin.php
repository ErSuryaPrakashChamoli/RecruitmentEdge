<?php

namespace App\Filament\Pages\Auth;

use App\Filament\Pages\Auth\Concerns\UsesSignInLayout;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Website\WebsiteService;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Phase 8.4: Filament's sign-in page (per-IP throttling, timing-safe failures, MFA challenge,
 * access-state check through canAccessPanel) plus a per-account lockout: after too many failed
 * password or MFA attempts against one address from any number of IPs, that account is locked for
 * a while. The lockout and failed MFA challenges are audited.
 */
class StaffLogin extends Login
{
    use UsesSignInLayout;

    public const int MAX_FAILURES = 10;

    public const int LOCKOUT_SECONDS = 900;

    /**
     * The website team's notice and help link (Website → Sign-in page), shown until the MFA step.
     */
    public function getSubheading(): string|Htmlable|null
    {
        if (filled($this->userUndertakingMultiFactorAuthentication)) {
            return parent::getSubheading();
        }

        return app(WebsiteService::class)->signInNotice() ?? parent::getSubheading();
    }

    public function authenticate(): ?LoginResponse
    {
        $email = strtolower(trim((string) ($this->data['email'] ?? '')));
        $key = 'staff-login:'.sha1($email);

        if (RateLimiter::tooManyAttempts($key, self::MAX_FAILURES)) {
            event(new Lockout(request()));

            if ($user = User::query()->where('email', $email)->first()) {
                AuditLog::record($user, 'login_locked_out', null, ['retry_after_seconds' => RateLimiter::availableIn($key)]);
            }

            throw ValidationException::withMessages([
                'data.email' => __('Too many failed sign-in attempts for this account. Try again in :minutes minutes.', ['minutes' => (int) ceil(RateLimiter::availableIn($key) / 60)]),
            ]);
        }

        $challengedUser = $this->challengedUser();

        try {
            $response = parent::authenticate();
        } catch (ValidationException $e) {
            RateLimiter::hit($key, self::LOCKOUT_SECONDS);

            // A wrong MFA code fails the challenge form rather than firing Laravel's Failed event.
            if ($challengedUser !== null) {
                AuditLog::record($challengedUser, 'mfa_challenge_failed', null, null);
            }

            throw $e;
        }

        if ($response !== null) {
            RateLimiter::clear($key);
        }

        return $response;
    }

    /**
     * The person whose MFA challenge is open, through Filament's own check of the sealed challenge (since 5.12 it
     * seals the identifier with keys of the user and the password, not the bare identifier).
     */
    private function challengedUser(): ?User
    {
        try {
            $user = $this->getUserUndertakingMultiFactorAuthentication();
        } catch (DecryptException) {
            return null;
        }

        return $user instanceof User ? $user : null;
    }
}
