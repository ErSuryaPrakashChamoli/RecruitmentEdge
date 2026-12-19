<?php

use App\Enums\PlatformRole;
use App\Enums\TenantStatus;
use App\Filament\Pages\Auth\StaffLogin;
use App\Filament\Pages\SignInPage;
use App\Filament\Platform\Pages\TenantDetail;
use App\Models\AuditLog;
use App\Models\Tenant;
use App\Services\Identity\SignInBrandingService;
use App\Services\Identity\SignInOrganisation;
use App\Services\Platform\TenantAdministrationService;
use App\Services\Tenancy\TenantContext;
use App\Services\Website\WebsiteMediaLibrary;
use App\Services\Website\WebsiteService;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\IdentityAccess\IdentityWorld;
use Tests\Feature\Platform\PlatformWorld;

/*
 * The staff sign-in page: the product and the website's hero on the left, the organisation's logo and name over the form
 * on the right — changed by the organisation's administrators, or by the platform for any organisation.
 */
beforeEach(function (): void {
    $this->withoutVite();
    $this->world = IdentityWorld::build($this->tenant);
    $this->branding = app(SignInBrandingService::class);
});

function signInPicture(string $name = 'logo.png'): UploadedFile
{
    return UploadedFile::fake()->image($name, 400, 200);
}

/**
 * The public disk's files in a tenant's own sign-in folder.
 *
 * @return list<string>
 */
function signInFilesOf(Tenant $tenant): array
{
    return Storage::disk('public')->allFiles("tenants/{$tenant->id}/sign-in");
}

// ------------------------------------------------------------------ The page

test('the page shows HumIQ and the website hero beside the form', function (): void {
    $this->get('/admin/login')->assertOk()
        ->assertSeeInOrder(['ps-hero is-ink', 'Hum<b>IQ</b>', 'ps-orbit-ring', 'Hire with clarity,', 'from requisition to day one.', 'fi-simple-header-heading'], false);
});

test('the home page and the sign-in page open with the same turning circle', function (): void {
    foreach (['/', '/admin/login'] as $address) {
        $this->get($address)->assertOk()->assertSee('ps-orbit-ring', false)->assertDontSee('ps-v-board', false);
    }
});

test('an address inside an organisation opens the sign-in page with that organisation\'s name and logo', function (): void {
    $this->branding->change($this->world->beta, ['name' => 'Beta People Team', 'logo' => signInPicture()]);

    $this->get('/admin/beta')->assertRedirect('/admin/login');

    $this->get('/admin/login')->assertOk()
        ->assertSee('Beta People Team')
        ->assertSee($this->branding->look($this->world->beta->fresh())['logo'], false);
});

test('a browser someone has worked in remembers the organisation for the next sign-in', function (): void {
    $this->actingAs($this->world->adminB)->get('/admin/beta')->assertCookie(SignInOrganisation::COOKIE, $this->world->beta->public_id);
    auth()->logout();
    session()->flush();

    $this->withCookie(SignInOrganisation::COOKIE, $this->world->beta->public_id)->get('/admin/login')->assertOk()->assertSee('Beta Staffing');
});

test('no organisation is named when the browser gives no reason to pick one', function (): void {
    $this->get('/admin/login')->assertOk()->assertDontSee('re-client', false)->assertDontSee('Beta Staffing');
    $this->withCookie(SignInOrganisation::COOKIE, 'not-an-organisation')->get('/admin/login')->assertOk()->assertDontSee('re-client', false);
});

test('a suspended organisation is not shown', function (): void {
    $this->world->beta->forceFill(['status' => TenantStatus::Suspended])->save();

    $this->withCookie(SignInOrganisation::COOKIE, $this->world->beta->public_id)->get('/admin/login')->assertOk()->assertDontSee('Beta Staffing');
});

test('a server with one organisation always shows it, unless visitors can sign up for their own', function (): void {
    $this->world->beta->forceFill(['status' => TenantStatus::Cancelled])->save();

    $this->get('/admin/login')->assertOk()->assertSee('re-client', false)->assertSee($this->tenant->name);

    config(['platform.signup.enabled' => true]);
    $this->get('/admin/login')->assertOk()->assertDontSee('re-client', false);
});

test('the platform\'s own sign-in names no organisation', function (): void {
    $this->withCookie(SignInOrganisation::COOKIE, $this->world->beta->public_id)->get('/platform/login')->assertOk()
        ->assertSee('Hum<b>IQ</b>', false)->assertDontSee('Beta Staffing');
});

test('the password pages share the layout', function (): void {
    $this->withCookie(SignInOrganisation::COOKIE, $this->world->beta->public_id)->get('/admin/password-reset/request')->assertOk()
        ->assertSee('re-signin-stage', false)->assertSee('Beta Staffing');
});

test('names are shown as plain text', function (): void {
    $this->branding->change($this->world->beta, ['name' => '<script>alert(1)</script>']);

    $this->withCookie(SignInOrganisation::COOKIE, $this->world->beta->public_id)->get('/admin/login')->assertOk()
        ->assertDontSee('<script>alert(1)</script>', false)->assertSee('<script>alert(1)</script>');
});

// ------------------------------------------------------------------ The organisation's administrators

test('an administrator changes the name, logo and banner of their own organisation', function (): void {
    $this->actingAs($this->world->adminA);

    Livewire::test(SignInPage::class)
        ->callAction('change', data: ['name' => 'Acme Careers', 'logo' => signInPicture(), 'banner' => signInPicture('banner.png')])
        ->assertHasNoFormErrors()->assertNotified('Sign-in page updated')->assertSee('Acme Careers');

    $look = $this->branding->look($this->tenant->fresh());
    expect($look['name'])->toBe('Acme Careers')
        ->and($look['logo'])->not->toBeNull()
        ->and($look['banner'])->not->toBeNull()
        ->and(signInFilesOf($this->tenant))->toHaveCount(2)
        ->and($this->branding->stored($this->world->beta->fresh()))->toBe(['name' => null, 'logo' => null, 'banner' => null])
        ->and(AuditLog::query()->where('action', 'sign_in_branding_changed')->sole()->user_id)->toBe($this->world->adminA->id);
});

test('saving again keeps the pictures, and removing one deletes its file', function (): void {
    $this->branding->change($this->tenant, ['name' => 'Acme', 'logo' => signInPicture(), 'banner' => signInPicture('banner.png')]);
    $stored = $this->branding->stored($this->tenant->fresh());
    TenantContext::current()->setTenant($this->tenant->fresh());
    $this->actingAs($this->world->adminA);

    Livewire::test(SignInPage::class)->callAction('change', data: ['name' => 'Acme Group'])->assertHasNoFormErrors();
    expect($this->branding->stored($this->tenant->fresh()))->toBe(['name' => 'Acme Group'] + $stored);

    $this->branding->change($this->tenant, ['name' => 'Acme Group', 'logo' => $stored['logo'], 'banner' => null]);
    expect(signInFilesOf($this->tenant))->toBe([$stored['logo']]);
});

test('the form names the current picture and asks for it to be removed before another is chosen', function (): void {
    $this->branding->change($this->tenant, ['logo' => signInPicture()]);
    TenantContext::current()->setTenant($this->tenant->fresh());
    $this->actingAs($this->world->adminA);

    $logo = Livewire::test(SignInPage::class)->mountAction('change')->instance()
        ->getSchema('mountedActionSchema0')->getFlatFields()['logo'];

    expect(array_column($logo->getUploadedFiles(), 'name'))->toBe(['Current logo.png'])
        ->and($logo->getExtraAlpineAttributes()['x-effect'] ?? '')->toContain('allowReplace: false', 'Remove the current picture first');
});

test('changing the look keeps the organisation\'s other branding', function (): void {
    $this->tenant->forceFill(['branding' => ['display_name' => 'Acme Public Name']])->save();

    $changed = $this->branding->change($this->tenant, ['name' => 'Acme Sign-in']);

    expect($changed->branding['display_name'])->toBe('Acme Public Name')
        ->and($this->branding->look($changed)['name'])->toBe('Acme Sign-in');
});

test('people without settings access can neither open the page nor change it', function (): void {
    $this->actingAs($this->world->personB)->get('/admin/acme/sign-in-page')->assertForbidden();

    expect(fn () => $this->branding->changeOwn(['name' => 'Mine now'], $this->world->personB))->toThrow(DomainException::class);
});

test('a picture path that is not the stored one is refused', function (): void {
    $this->branding->change($this->world->beta, ['logo' => signInPicture()]);

    expect(fn () => $this->branding->change($this->tenant, ['logo' => $this->branding->stored($this->world->beta->fresh())['logo']]))->toThrow(DomainException::class)
        ->and($this->branding->stored($this->tenant->fresh())['logo'])->toBeNull();
});

test('a file that is not a picture is refused and nothing is stored', function (): void {
    $script = UploadedFile::fake()->createWithContent('logo.png', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

    expect(fn () => $this->branding->change($this->tenant, ['banner' => signInPicture(), 'logo' => $script]))->toThrow(DomainException::class)
        ->and(signInFilesOf($this->tenant))->toBe([]);
});

// ------------------------------------------------------------------ The platform

test('a platform administrator changes any client\'s name and logo', function (): void {
    $operator = PlatformWorld::operator('admin@platform.test', PlatformRole::Administrator);
    $this->actingAs($operator);
    Filament::setCurrentPanel('platform');

    TenantContext::current()->runWithoutTenant(fn () => Livewire::test(TenantDetail::class, ['tenant' => $this->world->beta->id])
        ->callAction('signInPage', data: ['name' => 'Beta by Platform', 'logo' => signInPicture()])
        ->assertHasNoFormErrors()->assertNotified('Sign-in page updated'));

    $look = $this->branding->look($this->world->beta->fresh());
    $entry = TenantContext::current()->run($this->world->beta, fn () => AuditLog::query()->where('action', 'sign_in_branding_changed')->sole());

    expect($look['name'])->toBe('Beta by Platform')
        ->and(signInFilesOf($this->world->beta))->toHaveCount(1)
        ->and($entry->actor_kind)->toBe('platform')
        ->and($entry->user_id)->toBe($operator->id);
});

test('a platform operator who does not manage tenants cannot change a client\'s look', function (): void {
    $support = PlatformWorld::operator('support@platform.test', PlatformRole::Support);

    expect(fn () => app(TenantAdministrationService::class)->brandSignIn($this->world->beta, ['name' => 'Nope'], $support))->toThrow(DomainException::class)
        ->and($this->branding->stored($this->world->beta->fresh())['name'])->toBeNull();

    $this->actingAs($support);
    Filament::setCurrentPanel('platform');
    TenantContext::current()->runWithoutTenant(fn () => Livewire::test(TenantDetail::class, ['tenant' => $this->world->beta->id])->assertActionHidden('signInPage'));
});

test('the product\'s name, words and banner come from the website editor once published', function (): void {
    $owner = PlatformWorld::operator('owner@platform.test', PlatformRole::Owner);
    $website = app(WebsiteService::class);
    $upload = signInPicture('banner.png');
    $banner = app(WebsiteMediaLibrary::class)->store((string) $upload->getRealPath(), 'banner.png', 'Banner', null, $owner);
    $website->saveArea('sign_in', ['brand_name' => 'HumIQ Recruit', 'headline' => 'Welcome back.', 'highlight' => '', 'banner' => $banner->key], $owner);

    $this->get('/admin/login')->assertDontSee('HumIQ Recruit');

    $website->publish($owner);
    auth()->logout();

    $this->get('/admin/login')->assertOk()->assertSee('HumIQ Recruit')->assertSee('Welcome back.')->assertSee($banner->url(), false);
    expect(fn () => app(WebsiteMediaLibrary::class)->delete($banner, $owner))->toThrow(DomainException::class, 'Sign-in page');
});

test('an organisation\'s own banner replaces the standard one', function (): void {
    $this->branding->change($this->world->beta, ['banner' => signInPicture('beta.png')]);

    $this->withCookie(SignInOrganisation::COOKIE, $this->world->beta->public_id)->get('/admin/login')->assertOk()
        ->assertSee($this->branding->look($this->world->beta->fresh())['banner'], false)->assertDontSee('re-signin-visual', false);
});

test('signing in still works from another organisation\'s page', function (): void {
    Filament::setCurrentPanel('admin');
    auth()->logout();

    Livewire::withCookies([SignInOrganisation::COOKIE => $this->world->beta->public_id])->test(StaffLogin::class)
        ->fillForm(['email' => $this->world->adminA->email, 'password' => 'password'])->call('authenticate')->assertHasNoFormErrors();

    $this->assertAuthenticatedAs($this->world->adminA);
});
