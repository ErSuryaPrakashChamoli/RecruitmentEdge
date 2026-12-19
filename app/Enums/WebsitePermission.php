<?php

namespace App\Enums;

/**
 * What a website team member may do in the Website studio (App\Services\Website\WebsiteAccess). Platform operators
 * with platform.website.manage hold every one; a member holds the ones on their account (users.website_permissions),
 * usually filled from a WebsiteRole preset and adjustable per person.
 */
enum WebsitePermission: string
{
    case Content = 'content';
    case Blog = 'blog';
    case BlogPublish = 'blog_publish';
    case Seo = 'seo';
    case Marketing = 'marketing';
    case Publish = 'publish';
    case Leads = 'leads';
    case Settings = 'settings';

    public function label(): string
    {
        return match ($this) {
            self::Content => 'Pages and layout',
            self::Blog => 'Write blog posts',
            self::BlogPublish => 'Publish blog posts',
            self::Seo => 'SEO',
            self::Marketing => 'Tracking and consent',
            self::Publish => 'Publish the website',
            self::Leads => 'Enquiries (leads)',
            self::Settings => 'Site settings',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Content => 'Add, edit, copy and remove pages and their sections; header menus, announcement bar and footer; upload pictures.',
            self::Blog => 'Write and edit draft blog posts (published posts stay as they are).',
            self::BlogPublish => 'Publish, schedule, take down and delete blog posts, and edit published ones.',
            self::Seo => 'Search titles and descriptions, share images, indexing, site verification, redirects and the SEO of every page and post.',
            self::Marketing => 'Google Analytics, Tag Manager, Google Ads, Meta, LinkedIn and Clarity identifiers, and the cookie banner.',
            self::Publish => 'Put the draft live, discard it, or restore an earlier version.',
            self::Leads => 'See, update and export the contact form enquiries: names, work e-mails and phone numbers.',
            self::Settings => 'Site name, logo, favicon, contact details, legal details, blog settings and switching the website on or off.',
        };
    }

    /**
     * @return list<string> every permission's value, in the fixed order
     */
    public static function values(): array
    {
        return array_map(fn (self $permission): string => $permission->value, self::cases());
    }
}
