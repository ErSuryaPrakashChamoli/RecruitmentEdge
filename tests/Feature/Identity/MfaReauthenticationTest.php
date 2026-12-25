<?php

use App\Enums\PlatformRole;
use App\Filament\Auth\StaffAppAuthentication;
use App\Filament\Pages\Profile;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Auth\MultiFactor\Pages\SetUpRequiredMultiFactorAuthentication;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Platform\PlatformWorld;

use function Pest\Laravel\actingAs;

/*
 * GHSA-7m6h-rg42-m449 (Filament < 5.8.3): setting up app MFA, regenerating recovery codes and turning
 * MFA off did not ask for the current password, so anyone holding a signed-in session could take over
 * or remove a person's second factor. On 5.8.3 each of them asks for it, on the staff profile and on
 * the platform's required enrolment page. MFA stays enforced throughout (identity.mfa.enforce).
 */
beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    config(['identity.mfa.enforce' => true]);
    Filament::setCurrentPanel('admin');
    $this->recruiter = User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('recruiter');
    $this->manager = User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('manager');
});

function mfaReauthProvider(): StaffAppAuthentication
{
    return collect(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders())->first();
}

function mfaReauthEnrol(User $user): string
{
    $secret = mfaReauthProvider()->generateSecret();
    $user->saveAppAuthenticationSecret($secret);
    $user->saveAppAuthenticationRecoveryCodes(['code-one-1111', 'code-two-2222']);

    return $secret;
}

function mfaReauthAction(string $name): TestAction
{
    return TestAction::make($name)->schemaComponent('app', schema: 'content');
}

/**
 * @return array{0: Testable, 1: string}
 */
function mfaReauthStartSetUp(string $page): array
{
    $livewire = Livewire::test($page)->mountAction(mfaReauthAction('setUpAppAuthentication'));

    return [$livewire, decrypt($livewire->instance()->mountedActions[0]['arguments']['encrypted'])['secret']];
}

test('setting up app MFA asks for the current password: refused without it or with a wrong one, and nothing is saved', function (): void {
    actingAs($this->recruiter);
    [$page, $secret] = mfaReauthStartSetUp(Profile::class);
    $code = mfaReauthProvider()->getCurrentCode($this->recruiter, $secret);

    $page->fillForm(['code' => $code])->callMountedAction()->assertHasFormErrors(['password' => 'required']);
    $page->fillForm(['code' => $code, 'password' => 'not-the-password'])->callMountedAction()->assertHasFormErrors(['password' => 'current_password']);

    expect($this->recruiter->fresh()->getAppAuthenticationSecret())->toBeEmpty()
        ->and(AuditLog::query()->where('action', 'mfa_enabled')->exists())->toBeFalse();
});

test('with the current password and a valid code, app MFA is set up and audited', function (): void {
    actingAs($this->recruiter);
    [$page, $secret] = mfaReauthStartSetUp(Profile::class);

    $page->fillForm(['code' => mfaReauthProvider()->getCurrentCode($this->recruiter, $secret), 'password' => 'password'])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect($this->recruiter->fresh()->getAppAuthenticationSecret())->toBe($secret)
        ->and(AuditLog::query()->where('action', 'mfa_enabled')->where('auditable_id', $this->recruiter->id)->exists())->toBeTrue();
});

test('password attempts at enrolment are throttled: after five, even the right password is refused', function (): void {
    actingAs($this->recruiter);
    [$page, $secret] = mfaReauthStartSetUp(Profile::class);

    // The per-account limit (any session, any address): since Filament 5.12 it is keyed on the scoped identifier.
    foreach (range(1, 5) as $attempt) {
        RateLimiter::hit('filament:auth:set_up_app_authentication:rate_limit:'.Filament::getUserScopedAuthIdentifier($this->recruiter));
    }

    $page->fillForm(['code' => mfaReauthProvider()->getCurrentCode($this->recruiter, $secret), 'password' => 'password'])
        ->goToNextWizardStep()
        ->assertHasFormErrors(['password' => __('filament-panels::auth/multi-factor/app/actions/set-up.modal.form.code.messages.rate_limited')]);

    expect($this->recruiter->fresh()->getAppAuthenticationSecret())->toBeEmpty();
});

test('regenerating recovery codes asks for the current password: an app code alone is no longer enough', function (): void {
    $secret = mfaReauthEnrol($this->recruiter);
    $codesBefore = $this->recruiter->fresh()->getRawOriginal('app_authentication_recovery_codes');
    $regenerations = fn (): int => AuditLog::query()->where('action', 'mfa_recovery_codes_regenerated')->where('auditable_id', $this->recruiter->id)->count();
    $regenerationsBefore = $regenerations();
    actingAs($this->recruiter->fresh());
    $page = Livewire::test(Profile::class)->mountAction(mfaReauthAction('regenerateAppAuthenticationRecoveryCodes'));

    $page->fillForm(['code' => mfaReauthProvider()->getCurrentCode($this->recruiter, $secret)])->callMountedAction()->assertHasFormErrors(['password' => 'required']);
    $page->fillForm(['password' => 'not-the-password'])->callMountedAction()->assertHasFormErrors(['password' => 'current_password']);

    expect($this->recruiter->fresh()->getRawOriginal('app_authentication_recovery_codes'))->toBe($codesBefore)
        ->and($regenerations())->toBe($regenerationsBefore);

    $page->fillForm(['password' => 'password'])->callMountedAction()->assertHasNoFormErrors();

    expect($this->recruiter->fresh()->getRawOriginal('app_authentication_recovery_codes'))->not->toBe($codesBefore)
        ->and($regenerations())->toBe($regenerationsBefore + 1);
});

test('turning MFA off asks for the current password', function (): void {
    $secret = mfaReauthEnrol($this->recruiter);
    actingAs($this->recruiter->fresh());
    $page = Livewire::test(Profile::class)->mountAction(mfaReauthAction('disableAppAuthentication'));

    $page->fillForm(['code' => mfaReauthProvider()->getCurrentCode($this->recruiter, $secret)])->callMountedAction()->assertHasFormErrors(['password' => 'required']);
    $page->fillForm(['code' => mfaReauthProvider()->getCurrentCode($this->recruiter, $secret), 'password' => 'not-the-password'])->callMountedAction()->assertHasFormErrors(['password' => 'current_password']);

    expect($this->recruiter->fresh()->getAppAuthenticationSecret())->toBe($secret);

    $page->fillForm(['code' => mfaReauthProvider()->getCurrentCode($this->recruiter, $secret), 'password' => 'password'])->callMountedAction()->assertHasNoFormErrors();

    expect($this->recruiter->fresh()->getAppAuthenticationSecret())->toBeEmpty()
        ->and(AuditLog::query()->where('action', 'mfa_disabled')->where('auditable_id', $this->recruiter->id)->exists())->toBeTrue();
});

test('someone whose role requires MFA can change authenticator: turned off with password and code, then set-up before any other page', function (): void {
    $secret = mfaReauthEnrol($this->manager);
    $setUpUrl = Filament::getSetUpRequiredMultiFactorAuthenticationUrl();
    actingAs($this->manager->fresh());
    $page = Livewire::test(Profile::class)->mountAction(mfaReauthAction('disableAppAuthentication'));

    $page->fillForm(['code' => '000000', 'password' => 'password'])->callMountedAction()->assertHasFormErrors(['code']);
    $page->fillForm(['code' => mfaReauthProvider()->getCurrentCode($this->manager, $secret), 'password' => 'not-the-password'])->callMountedAction()->assertHasFormErrors(['password' => 'current_password']);

    expect($this->manager->fresh()->getAppAuthenticationSecret())->toBe($secret);

    $page->fillForm(['code' => mfaReauthProvider()->getCurrentCode($this->manager, $secret), 'password' => 'password'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertRedirect($setUpUrl);

    expect($this->manager->fresh()->getAppAuthenticationSecret())->toBeEmpty()
        ->and($this->manager->fresh()->getAppAuthenticationRecoveryCodes())->toBeEmpty()
        ->and(AuditLog::query()->where('action', 'mfa_disabled')->where('auditable_id', $this->manager->id)->exists())->toBeTrue();

    actingAs($this->manager->fresh())->get('/admin/acme')->assertRedirect($setUpUrl);

    [$setUp, $newSecret] = mfaReauthStartSetUp(SetUpRequiredMultiFactorAuthentication::class);
    $setUp->fillForm(['code' => mfaReauthProvider()->getCurrentCode($this->manager, $newSecret), 'password' => 'password'])->callMountedAction()->assertHasNoFormErrors();

    expect($this->manager->fresh()->getAppAuthenticationSecret())->toBe($newSecret)->not->toBe($secret);

    actingAs($this->manager->fresh())->get('/admin/acme')->assertOk();
});

test('the platform\'s required enrolment page asks for the current password too', function (): void {
    $operator = PlatformWorld::operator('mfa.reauth@platform.test', PlatformRole::Administrator);
    Filament::setCurrentPanel('platform');
    actingAs($operator);
    [$page, $secret] = mfaReauthStartSetUp(SetUpRequiredMultiFactorAuthentication::class);
    $code = mfaReauthProvider()->getCurrentCode($operator, $secret);

    $page->fillForm(['code' => $code])->callMountedAction()->assertHasFormErrors(['password' => 'required']);
    $page->fillForm(['code' => $code, 'password' => 'not-the-password'])->callMountedAction()->assertHasFormErrors(['password' => 'current_password']);

    expect($operator->fresh()->getAppAuthenticationSecret())->toBeEmpty();

    $page->fillForm(['code' => $code, 'password' => 'password'])->callMountedAction()->assertHasNoFormErrors();

    expect($operator->fresh()->getAppAuthenticationSecret())->toBe($secret);
});
