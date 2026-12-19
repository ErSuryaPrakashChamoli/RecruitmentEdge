<?php

namespace App\Enums;

/**
 * A website team member's role: a preset of WebsitePermission values, chosen when an operator invites them and
 * adjustable afterwards (then the role reads Custom).
 */
enum WebsiteRole: string
{
    case Manager = 'manager';
    case Marketing = 'marketing';
    case SocialMedia = 'social_media';
    case Seo = 'seo';
    case Editor = 'editor';
    case Custom = 'custom';

    public function label(): string
    {
        return match ($this) {
            self::Manager => 'Website manager',
            self::Marketing => 'Digital marketer',
            self::SocialMedia => 'Social media marketer',
            self::Seo => 'SEO specialist',
            self::Editor => 'Content writer',
            self::Custom => 'Custom permissions',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Manager => 'Runs the website: everything, including publishing and enquiries.',
            self::Marketing => 'Campaign landing pages, social and ad tracking, SEO, the blog and the leads it brings in.',
            self::SocialMedia => 'Social campaigns: landing pages, the announcement bar, blog posts, and the Meta and LinkedIn tracking.',
            self::Seo => 'Search settings, redirects and on-page SEO; edits page copy and blog posts.',
            self::Editor => 'Writes and edits pages and draft blog posts; a manager reviews and publishes.',
            self::Custom => 'Pick the permissions yourself.',
        };
    }

    /**
     * @return list<WebsitePermission> the preset (Custom has none of its own)
     */
    public function permissions(): array
    {
        return match ($this) {
            self::Manager => WebsitePermission::cases(),
            self::Marketing => [WebsitePermission::Content, WebsitePermission::Blog, WebsitePermission::BlogPublish, WebsitePermission::Seo, WebsitePermission::Marketing, WebsitePermission::Leads],
            self::SocialMedia => [WebsitePermission::Content, WebsitePermission::Blog, WebsitePermission::BlogPublish, WebsitePermission::Marketing],
            self::Seo => [WebsitePermission::Content, WebsitePermission::Blog, WebsitePermission::Seo],
            self::Editor => [WebsitePermission::Content, WebsitePermission::Blog],
            self::Custom => [],
        };
    }

    /**
     * The preset that holds exactly these permissions, else Custom.
     *
     * @param  list<string>  $permissions  permission values, in any order
     */
    public static function matching(array $permissions): self
    {
        sort($permissions);

        foreach (self::cases() as $role) {
            $preset = array_map(fn (WebsitePermission $permission): string => $permission->value, $role->permissions());
            sort($preset);

            if ($role !== self::Custom && $preset === $permissions) {
                return $role;
            }
        }

        return self::Custom;
    }
}
