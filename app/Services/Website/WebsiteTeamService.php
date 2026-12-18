<?php

namespace App\Services\Website;

use App\Enums\WebsiteRole;
use App\Mail\WebsiteTeamInvitationMail;
use App\Models\User;
use App\Services\Identity\SessionRevocationService;
use App\Services\Tenancy\TenantContext;
use DomainException;
use Filament\Facades\Filament;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

/**
 * The website team (Website → Team): the digital marketing, social media, SEO and content people who edit the public
 * website. Only platform operators with platform.website.manage invite, change, suspend or remove members.
 *
 * A member is a global identity with a website role and per-person permissions — no tenant membership and no platform
 * role — that signs in only to the Website studio (/studio): they choose a password from the invitation link (the
 * staff password policy applies) and enrol an authenticator app when MFA is enforced. Removing a member keeps the
 * identity (for the audit trail) but takes every website permission away and ends their sessions. Every change is
 * audited on the platform stream, attributed to the operator.
 */
final class WebsiteTeamService
{
    public const string BROKER = 'website_team';

    public function __construct(private readonly SessionRevocationService $sessions) {}

    /**
     * @return Collection<int, User> members, newest first (removed ones are not listed)
     */
    public function members(): Collection
    {
        return User::query()->whereNotNull('website_role')->whereDoesntHave('memberships')->orderByDesc('id')->get()
            ->filter(fn (User $user): bool => ! WebsiteAccess::isOperator($user))->values();
    }

    /**
     * Add a member and e-mail the invitation (with $sendEmail false the operator copies the link from invitationLink()).
     *
     * @param  list<string>  $permissions
     *
     * @throws DomainException with a message for the operator
     */
    public function invite(string $name, string $email, array $permissions, User $operator, bool $sendEmail = true): User
    {
        WebsiteAccess::authorizeTeam($operator);
        $email = User::normaliseEmail($email);
        $name = trim($name);
        $permissions = WebsiteAccess::clean($permissions);

        if ($name === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new DomainException('Enter the person\'s name and e-mail address.');
        }

        if ($permissions === []) {
            throw new DomainException('Give the member at least one permission.');
        }

        $member = TenantContext::current()->runWithoutTenant(fn (): User => DB::transaction(function () use ($name, $email, $permissions, $operator): User {
            // A website team login is its own identity: never one that already signs in to an organisation or the platform.
            if (User::query()->whereEmailIs($email)->lockForUpdate()->exists()) {
                throw new DomainException('That address already signs in to '.config('app.name').'. Invite a separate address for the website team.');
            }

            return WebsiteAudit::as($operator, fn (): User => User::query()->forceCreate([
                'name' => mb_substr($name, 0, 120),
                'email' => $email,
                // Unusable until they choose their own from the invitation — nobody else ever knows it.
                'password' => Str::password(64),
                'website_role' => WebsiteRole::matching($permissions)->value,
                'website_permissions' => $permissions,
            ]));
        }));

        WebsiteAudit::record($operator, $member, 'website_team_invited', null, ['role' => $member->website_role, 'permissions' => $permissions]);

        if ($sendEmail) {
            $this->sendInvitation($member, $operator);
        }

        return $member;
    }

    /**
     * @param  list<string>  $permissions
     */
    public function update(User $member, string $name, array $permissions, User $operator): void
    {
        WebsiteAccess::authorizeTeam($operator);
        $this->assertMember($member);
        $permissions = WebsiteAccess::clean($permissions);

        if ($permissions === []) {
            throw new DomainException('Give the member at least one permission (or remove them from the team).');
        }

        $before = ['role' => $member->website_role, 'permissions' => $member->website_permissions];
        TenantContext::current()->runWithoutTenant(fn () => WebsiteAudit::as($operator, fn (): bool => $member->forceFill([
            'name' => mb_substr(trim($name), 0, 120) ?: $member->name,
            'website_role' => WebsiteRole::matching($permissions)->value,
            'website_permissions' => $permissions,
        ])->save()));

        WebsiteAudit::record($operator, $member, 'website_team_permissions_changed', $before, ['role' => $member->website_role, 'permissions' => $permissions]);
    }

    /**
     * E-mail a new invitation link (any earlier link stops working).
     */
    public function sendInvitation(User $member, User $operator): void
    {
        $url = $this->invitationLink($member, $operator, audited: false);
        Mail::to($member->email)->send(new WebsiteTeamInvitationMail(
            memberName: $member->name,
            roleLabel: WebsiteAccess::roleLabel($member->website_role),
            url: $url,
            hours: self::invitationHours(),
        ));

        WebsiteAudit::record($operator, $member, 'website_team_invitation_sent', null, ['by' => 'email']);
    }

    /**
     * A new invitation link for the operator to hand over themselves, for when e-mail is not an option. Any earlier link
     * stops working. The link itself is never stored or audited.
     */
    public function invitationLink(User $member, User $operator, bool $audited = true): string
    {
        WebsiteAccess::authorizeTeam($operator);
        $this->assertMember($member);

        if ($member->website_joined_at !== null) {
            throw new DomainException('This member has already chosen a password. They can use "Forgot password" on the studio sign-in page.');
        }

        $url = Filament::getPanel('studio')->getResetPasswordUrl(Password::broker(self::BROKER)->createToken($member), $member);

        if ($audited) {
            WebsiteAudit::record($operator, $member, 'website_team_invitation_sent', null, ['by' => 'link']);
        }

        return $url;
    }

    public static function invitationHours(): int
    {
        return max(1, (int) config('website.team.invitation_hours', 72));
    }

    /**
     * Suspend (signed out at once, cannot sign in) or let back in.
     */
    public function setSuspended(User $member, bool $suspended, User $operator, string $reason = ''): void
    {
        WebsiteAccess::authorizeTeam($operator);
        $this->assertMember($member);
        TenantContext::current()->runWithoutTenant(fn () => WebsiteAudit::as($operator, fn (): bool => $member->forceFill(['website_suspended_at' => $suspended ? now() : null])->save()));

        if ($suspended) {
            $this->endSessions($member, $operator, 'website_team_suspended');
        }

        WebsiteAudit::record($operator, $member, $suspended ? 'website_team_suspended' : 'website_team_restored', null, ['member' => $member->email], filled($reason) ? $reason : null);
    }

    /**
     * Take the person off the team for good: the identity stays for the audit trail but holds no website permission
     * and cannot sign in with its old password.
     */
    public function remove(User $member, User $operator): void
    {
        WebsiteAccess::authorizeTeam($operator);
        $this->assertMember($member);
        $before = ['role' => $member->website_role, 'permissions' => $member->website_permissions];

        TenantContext::current()->runWithoutTenant(fn () => WebsiteAudit::as($operator, fn (): bool => $member->forceFill([
            'website_role' => null,
            'website_permissions' => null,
            'website_suspended_at' => null,
            'password' => Str::password(64),
        ])->save()));

        $this->endSessions($member, $operator, 'website_team_removed');
        WebsiteAudit::record($operator, $member, 'website_team_removed', $before, null);
    }

    /**
     * After a member chooses a password from the invitation: they have joined the team.
     */
    public function joined(User $member): void
    {
        if (! WebsiteAccess::isMember($member) || $member->website_joined_at !== null) {
            return;
        }

        TenantContext::current()->runWithoutTenant(fn () => WebsiteAudit::as($member, fn (): bool => $member->forceFill(['website_joined_at' => now()])->save()));
        WebsiteAudit::record($member, $member, 'website_team_joined', null, ['role' => $member->website_role]);
    }

    private function assertMember(User $member): void
    {
        if (! WebsiteAccess::isMember($member)) {
            throw new DomainException('That person is not on the website team.');
        }
    }

    private function endSessions(User $member, User $operator, string $reason): void
    {
        TenantContext::current()->runWithoutTenant(fn () => WebsiteAudit::as($operator, fn (): int => $this->sessions->revokeAll($member, null, $reason)));
    }
}
