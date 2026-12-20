<?php

use App\Enums\PlatformEventSeverity;
use App\Enums\TenantStatus;
use App\Mail\TenantInvitationMail;
use App\Models\AuditLog;
use App\Models\PlatformEvent;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Platform\Commercial\PlanCatalogService;
use Illuminate\Support\Facades\Mail;

/*
 * Self-service sign-up: a visitor opens a trial workspace through the same provisioning as the
 * platform's Create tenant page, on the configured plan only, and becomes its owner by accepting
 * the emailed invitation. Off by default; bounded by a per-IP throttle and a daily ceiling.
 */
beforeEach(function (): void {
    Mail::fake();
    app(PlanCatalogService::class)->sync();
    config(['platform.signup' => ['enabled' => true, 'plan' => 'starter', 'trial_days' => 14, 'daily_limit' => 25, 'terms_url' => null]]);
});

/**
 * @return array<string, mixed>
 */
function signupForm(array $overrides = []): array
{
    return ['company' => 'Nova Hiring', 'slug' => 'nova-hiring', 'name' => 'Nova Owner', 'email' => 'owner@nova.test', ...$overrides];
}

test('sign-up is not found while it is switched off', function (string $method, string $uri): void {
    config(['platform.signup.enabled' => false]);

    $this->{$method}($uri, signupForm())->assertNotFound();

    expect(Tenant::query()->where('slug', 'nova-hiring')->exists())->toBeFalse();
})->with([
    'form' => ['get', '/signup'],
    'submit' => ['post', '/signup'],
    'confirmation' => ['get', '/signup/sent'],
]);

test('the country a visitor chooses sets their currency and time zone', function (array $form, array $region): void {
    $this->post('/signup', signupForm($form))->assertRedirect(route('signup.sent'));

    expect(Tenant::query()->where('slug', 'nova-hiring')->sole()->only(['country', 'currency', 'timezone']))->toBe($region);
})->with([
    'chosen' => [['country' => 'SG'], ['country' => 'SG', 'currency' => 'SGD', 'timezone' => 'Asia/Singapore']],
    'not sent' => [[], ['country' => 'IN', 'currency' => 'INR', 'timezone' => 'Asia/Kolkata']],
]);

test('a country that is not on the list is refused', function (): void {
    $this->post('/signup', signupForm(['country' => 'XX']))->assertSessionHasErrors('country');

    expect(Tenant::query()->where('slug', 'nova-hiring')->exists())->toBeFalse();
});

test('a visitor opens a trial workspace on the configured plan and is invited as its owner', function (): void {
    $this->post('/signup', signupForm(['plan' => 'enterprise', 'trial_days' => 90]))
        ->assertRedirect(route('signup.sent'));

    $tenant = Tenant::query()->where('slug', 'nova-hiring')->sole();

    expect($tenant->name)->toBe('Nova Hiring')
        ->and($tenant->status)->toBe(TenantStatus::Trial)
        ->and($tenant->trial_ends_at->toDateString())->toBe(now()->addDays(14)->toDateString())
        ->and(AuditLog::query()->withoutTenancy()->where('tenant_id', $tenant->id)->where('action', 'tenant_provisioned')->sole())
        ->actor_kind->toBe('self_service')
        ->user_id->toBeNull()
        ->changes->plan->toBe('starter');

    expect(PlatformEvent::query()->where('type', 'tenant.self_signup')->sole())
        ->tenant_id->toBe($tenant->id)
        ->severity->toBe(PlatformEventSeverity::Info);

    Mail::assertSent(TenantInvitationMail::class, fn (TenantInvitationMail $mail): bool => $mail->hasTo('owner@nova.test'));

    $this->get('/signup/sent')->assertOk();
});

test('the confirmation names the address the invitation went to', function (): void {
    $this->followingRedirects()->post('/signup', signupForm())
        ->assertOk()
        ->assertSee('Check your email')
        ->assertSee('owner@nova.test');
});

test('an empty workspace address is made from the company name', function (): void {
    $this->post('/signup', signupForm(['company' => 'Acme Robotics India', 'slug' => '']))->assertRedirect(route('signup.sent'));

    expect(Tenant::query()->where('slug', 'acme-robotics-india')->exists())->toBeTrue();
});

test('the required fields are asked for', function (): void {
    $this->post('/signup', [])->assertSessionHasErrors(['company', 'slug', 'name', 'email']);

    Mail::assertNothingSent();
});

test('a workspace address outside the slug rules is refused with the rule', function (): void {
    $this->post('/signup', signupForm(['slug' => '-nova-']))
        ->assertSessionHasErrors(['slug' => 'Use 3–63 lower-case letters, digits and hyphens, starting and ending with a letter or digit.']);

    expect(Tenant::query()->where('slug', '-nova-')->exists())->toBeFalse();
});

test('a reserved workspace address is refused', function (): void {
    $this->post('/signup', signupForm(['slug' => 'platform']))->assertSessionHasErrors(['signup' => '"platform" is reserved.']);

    expect(Tenant::query()->where('slug', 'platform')->exists())->toBeFalse();
});

test('a taken workspace address is refused and the existing workspace is untouched', function (): void {
    $this->post('/signup', signupForm(['slug' => 'acme', 'company' => 'Someone Else']))
        ->assertSessionHasErrors(['signup' => 'That workspace address is already taken. Choose another.']);

    expect($this->tenant->fresh()->name)->not->toBe('Someone Else');
    Mail::assertNothingSent();
});

test('the same details sent twice give one workspace and the second is refused as taken', function (): void {
    $this->post('/signup', signupForm())->assertRedirect(route('signup.sent'));
    $this->post('/signup', signupForm())->assertSessionHasErrors(['signup' => 'That workspace address is already taken. Choose another.']);

    expect(Tenant::query()->where('slug', 'nova-hiring')->count())->toBe(1);
    Mail::assertSentCount(1);
});

test('an address that already has an identity gets the same answer and an invitation', function (): void {
    User::factory()->create(['email' => 'owner@nova.test']);

    $this->followingRedirects()->post('/signup', signupForm())
        ->assertOk()
        ->assertSee('Check your email')
        ->assertDontSee('already');

    Mail::assertSent(TenantInvitationMail::class, fn (TenantInvitationMail $mail): bool => $mail->hasTo('owner@nova.test'));
});

test('a filled hidden field is answered like a sign-up but creates nothing', function (): void {
    $this->followingRedirects()->post('/signup', signupForm(['website' => 'https://spam.test', 'email' => '<script>alert(1)</script>']))
        ->assertOk()
        ->assertSee('Check your email')
        ->assertSee('&lt;script&gt;', false)
        ->assertDontSee('<script>alert(1)</script>', false);

    expect(Tenant::query()->where('slug', 'nova-hiring')->exists())->toBeFalse();
    Mail::assertNothingSent();
});

test('the daily limit pauses sign-up and tells operators once', function (): void {
    config(['platform.signup.daily_limit' => 1]);

    $this->post('/signup', signupForm())->assertRedirect(route('signup.sent'));
    $this->post('/signup', signupForm(['slug' => 'second-co', 'email' => 'second@co.test']))
        ->assertSessionHasErrors(['signup' => 'We have reached today\'s limit for new workspaces. Please try again tomorrow or contact us.']);
    $this->post('/signup', signupForm(['slug' => 'third-co', 'email' => 'third@co.test']))->assertSessionHasErrors('signup');

    expect(Tenant::query()->whereIn('slug', ['second-co', 'third-co'])->exists())->toBeFalse()
        ->and(PlatformEvent::query()->where('type', 'tenant.self_signup_paused')->sole()->severity)->toBe(PlatformEventSeverity::Warning);
});

test('a plan that is not offered stops sign-up without blaming the visitor', function (): void {
    config(['platform.signup.plan' => 'no-such-plan']);

    $this->post('/signup', signupForm())
        ->assertSessionHasErrors(['signup' => 'Sign-up is not available right now. Contact us to open a workspace.']);

    expect(Tenant::query()->where('slug', 'nova-hiring')->exists())->toBeFalse();
});

test('with a terms page configured the terms must be accepted', function (): void {
    config(['platform.signup.terms_url' => 'https://example.test/terms']);

    $this->get('/signup')->assertOk()->assertSee('https://example.test/terms');
    $this->post('/signup', signupForm())->assertSessionHasErrors(['terms' => 'Please accept the terms to continue.']);
    $this->post('/signup', signupForm(['terms' => '1']))->assertRedirect(route('signup.sent'));
});

test('one address is throttled after five attempts a minute', function (): void {
    foreach (range(1, 5) as $attempt) {
        $this->post('/signup', [])->assertSessionHasErrors('company');
    }

    $this->post('/signup', [])->assertTooManyRequests();
});

test('the home page offers the trial only while sign-up is on', function (): void {
    $this->get('/')->assertOk()->assertSee(route('signup.create'));

    config(['platform.signup.enabled' => false]);

    $this->get('/')->assertOk()->assertDontSee(route('signup.create'))->assertSee(route('filament.admin.auth.login'));
});
