<?php

use App\Filament\Auth\StaffAppAuthentication;
use App\Filament\Platform\Auth\PlatformProfile;
use App\Filament\Platform\Widgets\PlatformOverview;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Tenancy\TenantContext;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Feature\Platform\PlatformWorld;

/*
 * A platform operator opens their own account from their name in the user menu, and changes their
 * authenticator there. The panel has no tenant, so everything here runs without one.
 */
beforeEach(function (): void {
    config(['identity.mfa.enforce' => true]);
    $this->world = PlatformWorld::build($this->tenant);
    TenantContext::current()->clear();
    Filament::setTenant(null);
    Filament::setCurrentPanel('platform');
});

function platformAuthenticator(): StaffAppAuthentication
{
    return collect(Filament::getPanel('platform')->getMultiFactorAuthenticationProviders())->first();
}

function platformOperatorWithAuthenticator(User $operator): string
{
    $secret = platformAuthenticator()->generateSecret();
    $operator->saveAppAuthenticationSecret($secret);
    $operator->saveAppAuthenticationRecoveryCodes(['code-one-1111']);

    return $secret;
}

test('the name in the user menu opens the operator\'s own account, whatever their role', function (): void {
    foreach ([$this->world->administrator, $this->world->support, $this->world->compliance] as $operator) {
        platformOperatorWithAuthenticator($operator);
        $url = Filament::getPanel('platform')->getProfileUrl();

        $this->actingAs($operator->fresh())->get('/platform')->assertOk()->assertSee('href="'.$url.'"', false)
            ->assertSeeInOrder(['class="re-operator-name"', $operator->name], false);
        $this->get($url)->assertOk()->assertSee('Authenticator app');
    }
});

test('a tenant administrator cannot open the platform profile', function (): void {
    $this->actingAs($this->world->identity->adminA)->get('/platform/profile')->assertRedirect(Filament::getPanel('platform')->getLoginUrl());
});

test('an operator changes authenticator: password and code turn the old one off, then set-up comes before any other page', function (): void {
    $operator = $this->world->administrator;
    $secret = platformOperatorWithAuthenticator($operator);
    $setUpUrl = Filament::getSetUpRequiredMultiFactorAuthenticationUrl();
    $this->actingAs($operator->fresh());

    $page = Livewire::test(PlatformProfile::class)->mountAction(TestAction::make('disableAppAuthentication')->schemaComponent('app', schema: 'content'));

    $page->fillForm(['code' => '000000', 'password' => 'password'])->callMountedAction()->assertHasFormErrors(['code']);
    expect($operator->fresh()->getAppAuthenticationSecret())->toBe($secret);

    $page->fillForm(['code' => platformAuthenticator()->getCurrentCode($operator, $secret), 'password' => 'password'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertRedirect($setUpUrl);

    expect($operator->fresh()->getAppAuthenticationSecret())->toBeEmpty()
        ->and(AuditLog::query()->withoutTenancy()->where('action', 'mfa_disabled')->where('auditable_id', $operator->id)->exists())->toBeTrue();

    $this->actingAs($operator->fresh())->get('/platform')->assertRedirect($setUpUrl);
});

test('the overview\'s first box loads its counts', function (): void {
    $this->actingAs($this->world->everything);

    Livewire::test(PlatformOverview::class)->assertSee(['Tenants in use', 'Failed jobs', 'Open support cases']);
});

test('a missing table takes only its own count off the overview, and its restore migration brings it back', function (): void {
    $restore = require collect(glob(database_path('migrations/*_restore_missing_support_cases_table.php')))->sole();
    $this->actingAs($this->world->everything);
    Schema::drop('support_cases');

    Livewire::test(PlatformOverview::class)
        ->assertOk()
        ->assertSee(['Tenants in use', 'Failed jobs', 'Open support cases', 'Not available']);

    $restore->up();
    $restore->up();

    Livewire::test(PlatformOverview::class)->assertSee('0 critical · 0 unassigned')->assertDontSee('Not available');
});
