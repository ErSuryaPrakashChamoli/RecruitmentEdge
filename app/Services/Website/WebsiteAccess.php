<?php

namespace App\Services\Website;

use App\Enums\PlatformCapability;
use App\Enums\WebsitePermission;
use App\Enums\WebsiteRole;
use App\Models\User;
use App\Services\Identity\StaffAccessService;
use App\Services\Platform\PlatformAuthorization;
use DomainException;

/**
 * Who may do what with the public website.
 *
 * - Platform operators act through their platform capabilities: platform.website.manage holds every website
 *   permission and alone manages the website team and the sign-in notice; platform.website.leads holds the enquiries.
 * - Website team members (users.website_role set, no tenant membership, no platform role, not suspended) sign in only
 *   to the Website studio (/studio) and hold the permissions on their account. They never reach a tenant or the
 *   platform: the admin panel needs a tenant membership and the platform panel a platform role (User::canAccessPanel),
 *   and the studio panel holds nothing but the website editor.
 *
 * Every website service asks here first (authorize()); pages only mirror it.
 */
final class WebsiteAccess
{
    public static function isOperator(?User $user): bool
    {
        return $user !== null && app(PlatformAuthorization::class)->isOperator($user);
    }

    /**
     * Platform operators who run the website (and its team).
     */
    public static function managesWebsite(?User $user): bool
    {
        return $user !== null && app(PlatformAuthorization::class)->can($user, PlatformCapability::WebsiteManage);
    }

    /**
     * A website team member: a website role, no platform role and no tenant membership (in any state).
     */
    public static function isMember(?User $user): bool
    {
        return $user !== null
            && $user->exists
            && filled($user->getAttribute('website_role'))
            && ! self::isOperator($user)
            && $user->memberships()->doesntExist();
    }

    /**
     * @return list<WebsitePermission> what the person may do now
     */
    public static function permissions(?User $user): array
    {
        if ($user === null || ! app(StaffAccessService::class)->identityPermits($user)) {
            return [];
        }

        $authorization = app(PlatformAuthorization::class);

        if ($authorization->can($user, PlatformCapability::WebsiteManage)) {
            return WebsitePermission::cases();
        }

        if ($authorization->isOperator($user)) {
            return $authorization->can($user, PlatformCapability::WebsiteLeads) ? [WebsitePermission::Leads] : [];
        }

        if (! self::isMember($user) || $user->getAttribute('website_suspended_at') !== null) {
            return [];
        }

        return array_map(fn (string $value): WebsitePermission => WebsitePermission::from($value), self::clean((array) $user->getAttribute('website_permissions')));
    }

    public static function allows(?User $user, WebsitePermission ...$permissions): bool
    {
        return array_intersect(
            array_map(fn (WebsitePermission $permission): string => $permission->value, $permissions),
            array_map(fn (WebsitePermission $permission): string => $permission->value, self::permissions($user)),
        ) !== [];
    }

    /**
     * Whether the person may open the website editor at all.
     */
    public static function canEnter(?User $user): bool
    {
        return self::permissions($user) !== [];
    }

    /**
     * The person, when they hold any of $permissions; otherwise a refusal the editor shows as a message.
     *
     * @throws DomainException
     */
    public static function authorize(?User $user, WebsitePermission ...$permissions): User
    {
        if ($user === null || ! self::allows($user, ...$permissions)) {
            throw new DomainException('You do not have permission to do that on the website ('.implode(' or ', array_map(fn (WebsitePermission $permission): string => $permission->label(), $permissions)).').');
        }

        return $user;
    }

    /**
     * Only platform operators who run the website manage its team and the sign-in notice.
     *
     * @throws DomainException
     */
    public static function authorizeTeam(?User $user): User
    {
        if ($user === null || ! self::managesWebsite($user)) {
            throw new DomainException('Only platform operators who manage the website (platform.website.manage) can do that.');
        }

        return $user;
    }

    /**
     * Known permission values only, in their fixed order.
     *
     * @param  array<mixed>  $permissions
     * @return list<string>
     */
    public static function clean(array $permissions): array
    {
        $given = array_map(fn (mixed $permission): mixed => $permission instanceof WebsitePermission ? $permission->value : $permission, $permissions);

        return array_values(array_filter(WebsitePermission::values(), fn (string $value): bool => in_array($value, $given, true)));
    }

    public static function roleLabel(?string $role): string
    {
        return WebsiteRole::tryFrom((string) $role)?->label() ?? '—';
    }
}
