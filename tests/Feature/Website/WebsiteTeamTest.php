<?php

use App\Enums\PlatformRole;
use App\Enums\WebsitePermission;
use App\Enums\WebsiteRole;
use App\Filament\Platform\Pages\Website;
use App\Mail\WebsiteTeamInvitationMail;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Website\WebsiteAccess;
use App\Services\Website\WebsiteTeamService;
use Filament\Auth\Pages\PasswordReset\ResetPassword;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Feature\Platform\PlatformWorld;

/*
 * The website team, managed by platform operators: invite with a role, adjust one person's permissions, suspend and
 * remove — each on the platform's audit trail — and the invited person choosing their own password.
 */
beforeEach(function (): void {
    $this->withoutVite();
    Mail::fake();
    $this->platform = PlatformWorld::build($this->tenant);
    $this->owner = PlatformWorld::operator('owner@platform.test', PlatformRole::Owner);
    $this->team = app(WebsiteTeamService::class);
    $this->actingAs($this->owner);
    Filament::setCurrentPanel('platform');
});

function websiteTeamPassword(): string
{
    return 'Copper-Lantern-Quay-58!';
}

test('an operator invites a digital marketer, who gets the preset permissions and one e-mail', function (): void {
    Livewire::test(Website::class)->call('open', 'team')
        ->callAction('inviteMember', data: ['name' => 'Meera Shah', 'email' => 'Meera@Agency.test', 'role' => 'marketing', 'permissions' => array_column(WebsiteRole::Marketing->permissions(), 'value'), 'send' => 'email'])
        ->assertHasNoFormErrors();

    $member = User::query()->where('email', 'meera@agency.test')->sole();

    expect($member->website_role)->toBe('marketing')
        ->and(WebsiteAccess::allows($member, WebsitePermission::Marketing))->toBeTrue()
        ->and(WebsiteAccess::allows($member, WebsitePermission::Publish))->toBeFalse()
        ->and($member->memberships()->count())->toBe(0);
    Mail::assertSent(WebsiteTeamInvitationMail::class, fn (WebsiteTeamInvitationMail $mail): bool => $mail->hasTo('meera@agency.test'));

    $rows = AuditLog::query()->withoutTenancy()->whereIn('action', ['website_team_invited', 'website_team_invitation_sent'])->get();
    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('user_id')->unique()->all())->toBe([$this->owner->id])
        ->and($rows->pluck('tenant_id')->filter()->all())->toBe([]);
});

test('the invitation link lets the person choose a password once and joins them to the studio', function (): void {
    $member = $this->team->invite('Meera Shah', 'meera@agency.test', ['content'], $this->owner, sendEmail: false);
    $link = $this->team->invitationLink($member, $this->owner);
    parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
    auth()->logout();

    $this->get($link)->assertOk();
    Filament::setCurrentPanel('studio');
    Livewire::test(ResetPassword::class, ['email' => $query['email'], 'token' => $query['token']])
        ->fillForm(['password' => websiteTeamPassword(), 'passwordConfirmation' => websiteTeamPassword()])
        ->call('resetPassword')->assertHasNoFormErrors();

    $member = $member->fresh();

    expect($member->website_joined_at)->not->toBeNull()
        ->and(Hash::check(websiteTeamPassword(), $member->password))->toBeTrue()
        ->and(AuditLog::query()->withoutTenancy()->where('action', 'website_team_joined')->count())->toBe(1)
        ->and(fn () => $this->team->invitationLink($member, $this->owner))->toThrow(DomainException::class);
});

test('one person\'s permissions can be adjusted, and the change is on record', function (): void {
    $member = $this->team->invite('Meera Shah', 'meera@agency.test', ['content', 'blog'], $this->owner, sendEmail: false);

    Livewire::test(Website::class)->call('open', 'team')
        ->callAction('editMember', data: ['name' => 'Meera Shah', 'role' => 'custom', 'permissions' => ['content', 'blog', 'leads']], arguments: ['member' => $member->id])
        ->assertHasNoFormErrors();

    $member = $member->fresh();
    $row = AuditLog::query()->withoutTenancy()->where('action', 'website_team_permissions_changed')->sole();

    expect($member->website_permissions)->toBe(['content', 'blog', 'leads'])
        ->and($member->website_role)->toBe('custom')
        ->and($row->old_values['permissions'])->toBe(['content', 'blog'])
        ->and($row->getAttribute('changes')['permissions'])->toBe(['content', 'blog', 'leads']);
});

test('an address that already signs in elsewhere is not turned into a website login', function (): void {
    foreach ([$this->platform->identity->adminA->email, $this->platform->support->email] as $email) {
        expect(fn () => $this->team->invite('Someone', $email, ['content'], $this->owner))->toThrow(DomainException::class, 'already signs in');
    }

    Mail::assertNothingOutgoing();
    expect($this->platform->identity->adminA->fresh()->website_role)->toBeNull();
});

test('only operators who run the website manage its team', function (): void {
    $member = $this->team->invite('Manager', 'manager@agency.test', array_column(WebsiteRole::Manager->permissions(), 'value'), $this->owner, sendEmail: false);
    $sales = PlatformWorld::operator('sales@platform.test', PlatformRole::Sales);

    foreach ([$member, $sales, $this->platform->support, $this->platform->identity->adminA] as $person) {
        expect(fn () => $this->team->invite('Friend', 'friend@agency.test', ['content'], $person))->toThrow(DomainException::class)
            ->and(fn () => $this->team->update($member, 'Manager', ['content'], $person))->toThrow(DomainException::class)
            ->and(fn () => $this->team->setSuspended($member, true, $person))->toThrow(DomainException::class)
            ->and(fn () => $this->team->remove($member, $person))->toThrow(DomainException::class)
            ->and(fn () => $this->team->invitationLink($member, $person))->toThrow(DomainException::class);
    }
});

test('the team actions never touch someone who is not on the website team', function (): void {
    $staff = $this->platform->identity->adminA;

    expect(fn () => $this->team->remove($staff, $this->owner))->toThrow(DomainException::class)
        ->and(fn () => $this->team->setSuspended($staff, true, $this->owner))->toThrow(DomainException::class)
        ->and(fn () => $this->team->update($staff, 'X', ['content'], $this->owner))->toThrow(DomainException::class)
        ->and(fn () => $this->team->invitationLink($staff, $this->owner))->toThrow(DomainException::class);
});

test('a removed member keeps their audit trail but no website access', function (): void {
    $member = $this->team->invite('Meera Shah', 'meera@agency.test', ['content'], $this->owner, sendEmail: false);

    Livewire::test(Website::class)->call('open', 'team')->callAction('removeMember', arguments: ['member' => $member->id])->assertHasNoFormErrors();

    expect($member->fresh())->not->toBeNull()
        ->and($member->fresh()->website_role)->toBeNull()
        ->and($this->team->members())->toHaveCount(0)
        ->and(AuditLog::query()->withoutTenancy()->where('action', 'website_team_removed')->where('auditable_id', $member->id)->count())->toBe(1);
});
