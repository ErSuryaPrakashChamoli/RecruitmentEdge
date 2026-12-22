<?php

use App\Models\AuditLog;
use App\Models\Tenant;
use App\Services\Tenancy\TenantContext;
use Tests\Feature\IdentityAccess\IdentityWorld;

/*
 * identity:reset-mfa: a lost authenticator cleared from the server, for when nobody who could
 * reset it on screen can sign in. personA is a manager in acme (MFA required) and a recruiter in beta.
 */
beforeEach(function (): void {
    config(['identity.mfa.enforce' => true]);
    $this->world = IdentityWorld::build($this->tenant);
});

/**
 * @return list<string|null>
 */
function resetMfaAuditReasonsIn(Tenant $tenant, int $userId): array
{
    return TenantContext::current()->run($tenant, fn (): array => AuditLog::query()
        ->where('action', 'mfa_reset_from_server')
        ->where('auditable_id', $userId)
        ->pluck('reason')
        ->all());
}

test('a required authenticator is cleared, every session ends and the reason is audited in each of the person\'s tenants', function (): void {
    $person = $this->world->personA;
    $person->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
    $person->saveAppAuthenticationRecoveryCodes(['code-one-1111', 'code-two-2222']);
    $epoch = $person->fresh()->session_epoch;

    $this->artisan('identity:reset-mfa asha@example.test --reason="Lost phone"')
        ->expectsOutputToContain('authenticator cleared and every session ended')
        ->assertSuccessful();

    $person = $person->fresh();
    expect($person->app_authentication_secret)->toBeNull()
        ->and($person->app_authentication_recovery_codes)->toBeNull()
        ->and($person->mfa_enabled_at)->toBeNull()
        ->and($person->session_epoch)->toBe($epoch + 1);
    expect(resetMfaAuditReasonsIn($this->world->acme, $person->id))->toBe(['Lost phone'])
        ->and(resetMfaAuditReasonsIn($this->world->beta, $person->id))->toBe(['Lost phone']);
});

test('without a reason nothing changes', function (string $command): void {
    $person = $this->world->personA;
    $person->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
    $epoch = $person->fresh()->session_epoch;

    $this->artisan($command)
        ->expectsOutputToContain('A reason is required.')
        ->assertFailed();

    expect($person->fresh()->app_authentication_secret)->toBe('JBSWY3DPEHPK3PXP')
        ->and($person->fresh()->session_epoch)->toBe($epoch);
    expect(AuditLog::query()->withoutGlobalScopes()->where('action', 'mfa_reset_from_server')->exists())->toBeFalse();
})->with([
    'no reason' => 'identity:reset-mfa asha@example.test',
    'a blank reason' => 'identity:reset-mfa asha@example.test --reason="   "',
]);

test('an address no identity uses is refused', function (): void {
    $this->artisan('identity:reset-mfa nobody@example.test --reason="Lost phone"')
        ->expectsOutputToContain('No identity uses that address.')
        ->assertFailed();
});

test('a person without an authenticator stays signed in and nothing is audited', function (): void {
    $person = $this->world->personB;
    $epoch = $person->fresh()->session_epoch;

    $this->artisan('identity:reset-mfa bala@example.test --reason="Lost phone"')
        ->expectsOutputToContain('has no authenticator; nothing changed')
        ->assertSuccessful();

    expect($person->fresh()->session_epoch)->toBe($epoch);
    expect(AuditLog::query()->withoutGlobalScopes()->where('action', 'mfa_reset_from_server')->exists())->toBeFalse();
});
