<?php

use App\Enums\InvitationStatus;
use App\Filament\Pages\Auth\StaffLogin;
use App\Filament\Resources\TenantInvitations\Pages\ListTenantInvitations;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Mail\TenantInvitationMail;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\TenantInvitation;
use App\Models\User;
use App\Services\Identity\CredentialService;
use App\Services\Identity\RoleAssignmentService;
use App\Services\Identity\TenantInvitationService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\Feature\IdentityAccess\IdentityWorld;

use function Pest\Laravel\actingAs;

/*
 * An administrator adds someone with a first password they chose or generated, instead of the
 * emailed link — for a new person at once, or for an invitation still waiting. It never sets the
 * password of an identity that already exists, and never gives an administrator more than they hold.
 */
beforeEach(function (): void {
    Mail::fake();
    $this->world = IdentityWorld::build($this->tenant);
    $this->invitations = app(TenantInvitationService::class);
    $this->recruiter = Role::byKeyOrFail('recruiter')->id;
});

const ADMIN_SET_PASSWORD = 'Tr1cky-Ledger-Horse';

test('an administrator adds a member with a password: no email, and the person signs in with it', function (): void {
    actingAs($this->world->adminA);

    Livewire::test(ListTenantInvitations::class)
        ->callAction('inviteMember', ['method' => 'password', 'email' => 'New.Person@Example.TEST', 'name' => 'New Person', 'password' => ADMIN_SET_PASSWORD, 'roles' => [(string) $this->recruiter]])
        ->assertHasNoActionErrors()
        ->assertNotified('Member added');

    $user = User::query()->where('email', 'new.person@example.test')->sole();

    expect($user->getRoleNames()->all())->toBe(['recruiter'])
        ->and($user->email_verified_at)->toBeNull()
        ->and(TenantInvitation::query()->sole()->status)->toBe(InvitationStatus::Accepted)
        ->and(AuditLog::query()->where('action', 'identity_created')->sole()->getAttribute('changes'))->toMatchArray(['password_set_by_user_id' => $this->world->adminA->id])
        ->and(str_contains(json_encode(AuditLog::query()->get()->toArray()), ADMIN_SET_PASSWORD))->toBeFalse();
    Mail::assertNothingOutgoing();

    auth()->logout();
    Livewire::test(StaffLogin::class)->fillForm(['email' => 'new.person@example.test', 'password' => ADMIN_SET_PASSWORD])->call('authenticate')->assertHasNoFormErrors();
    expect(auth()->id())->toBe($user->id);
});

test('the password can be generated in the form, and always meets the staff policy', function (): void {
    actingAs($this->world->adminA);

    $page = Livewire::test(ListUsers::class)
        ->mountAction('inviteMember')
        ->fillForm(['method' => 'password'])
        ->callAction(TestAction::make('generatePassword')->schemaComponent('password'));

    $generated = $page->get('mountedActions.0.data.password');
    expect($generated)->toBeString()->toHaveLength(19);

    foreach ([$generated, ...array_map(fn (): string => CredentialService::generatePassword(), range(1, 200))] as $password) {
        CredentialService::assertAcceptablePassword($password);
    }
});

test('setting a password needs a name and a password that meets the policy; nothing is left behind', function (): void {
    actingAs($this->world->adminA);

    Livewire::test(ListUsers::class)
        ->callAction('inviteMember', ['method' => 'password', 'email' => 'new@example.test', 'name' => '', 'password' => 'weak', 'roles' => [(string) $this->recruiter]])
        ->assertHasActionErrors(['name', 'password']);

    expect(fn () => $this->invitations->inviteWithPassword(['email' => 'new@example.test', 'name' => 'New', 'roles' => [$this->recruiter]], 'weak', $this->world->adminA))->toThrow(DomainException::class)
        ->and(TenantInvitation::query()->count())->toBe(0)
        ->and(User::query()->where('email', 'new@example.test')->exists())->toBeFalse();
});

test('an address that already has an identity never gets the administrator\'s password: its owner is emailed the link', function (): void {
    actingAs($this->world->adminA);
    $before = $this->world->adminB->fresh()->password;

    Livewire::test(ListUsers::class)
        ->callAction('inviteMember', ['method' => 'password', 'email' => 'chief@beta.test', 'name' => 'Chief', 'password' => ADMIN_SET_PASSWORD, 'roles' => [(string) $this->recruiter]])
        ->assertNotified('Password not used — invitation emailed');

    $invitation = TenantInvitation::query()->sole();
    expect($invitation->status)->toBe(InvitationStatus::Pending)
        ->and($this->world->adminB->fresh()->password)->toBe($before)
        ->and($this->world->adminB->fresh()->isMemberOfCurrentTenant())->toBeFalse();
    Mail::assertSent(TenantInvitationMail::class, 1);

    // Finishing the waiting invitation with a password is refused the same way.
    expect($this->invitations->completeWithPassword($invitation, 'Chief', ADMIN_SET_PASSWORD, $this->world->adminA))->toBeNull()
        ->and($invitation->fresh()->status)->toBe(InvitationStatus::Pending)
        ->and($this->world->adminB->fresh()->password)->toBe($before);
    Mail::assertSent(TenantInvitationMail::class, 2);
});

test('a waiting invitation is finished with a password, and its emailed link stops working', function (): void {
    $invitation = $this->invitations->invite(['email' => 'waiting@example.test', 'name' => 'Waiting Person', 'roles' => [$this->recruiter]], $this->world->adminA);
    $link = Mail::sent(TenantInvitationMail::class)->last()->url;
    actingAs($this->world->adminA);

    Livewire::test(ListTenantInvitations::class)
        ->callAction(TestAction::make('setInvitationPassword')->table($invitation), ['password' => ADMIN_SET_PASSWORD])
        ->assertHasNoActionErrors()
        ->assertNotified('Member added');

    $user = User::query()->where('email', 'waiting@example.test')->sole();
    expect($user->name)->toBe('Waiting Person')
        ->and(Hash::check(ADMIN_SET_PASSWORD, $user->password))->toBeTrue()
        ->and($user->getRoleNames()->all())->toBe(['recruiter'])
        ->and($invitation->fresh()->status)->toBe(InvitationStatus::Accepted);
    Mail::assertSent(TenantInvitationMail::class, 1);

    $this->get($link)->assertNotFound();
});

test('nobody finishes an invitation whose roles they could not grant, the owner\'s, or one no longer pending', function (): void {
    $permissions = Permission::query()->whereIn('name', ['users.manage', 'hierarchy.view-all'])->pluck('id')->all();
    $officeRole = app(RoleAssignmentService::class)->createRole('Office admin', $permissions, $this->world->adminA);
    $officeAdmin = User::factory()->create()->assignRole($officeRole);

    $chro = $this->invitations->invite(['email' => 'next.chief@example.test', 'roles' => [Role::byKeyOrFail('chro')->id]], $this->world->adminA);
    $owner = $this->invitations->inviteOwner('owner@example.test', 'Owner');
    $revoked = $this->invitations->invite(['email' => 'revoked@example.test', 'roles' => [$this->recruiter]], $this->world->adminA);
    $this->invitations->revoke($revoked, $this->world->adminA, 'Sent by mistake');

    expect($officeAdmin->can('users.manage'))->toBeTrue()
        ->and(fn () => $this->invitations->completeWithPassword($chro, 'Next', ADMIN_SET_PASSWORD, $officeAdmin))->toThrow(DomainException::class)
        ->and(fn () => $this->invitations->completeWithPassword($chro, 'Next', ADMIN_SET_PASSWORD, $this->world->personB))->toThrow(DomainException::class, 'users.manage')
        ->and(fn () => $this->invitations->completeWithPassword($owner, 'Owner', ADMIN_SET_PASSWORD, $this->world->adminA))->toThrow(DomainException::class, 'owner')
        ->and(fn () => $this->invitations->completeWithPassword($revoked, 'Revoked', ADMIN_SET_PASSWORD, $this->world->adminA))->toThrow(DomainException::class, 'pending')
        ->and(User::query()->whereIn('email', ['next.chief@example.test', 'owner@example.test', 'revoked@example.test'])->exists())->toBeFalse();
});
