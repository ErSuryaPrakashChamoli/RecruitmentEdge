<?php

namespace App\Services\Website;

use Illuminate\Support\HtmlString;
use Throwable;

/**
 * The icons editors can pick for menu links and feature cards: a curated Heroicons (outline) set, so a typo can never
 * break a public page and every icon reads well at 20px. An unknown name draws nothing.
 */
final class SiteIcons
{
    /**
     * @var array<string, string> heroicon outline name => label
     */
    public const array OPTIONS = [
        'clipboard-document-check' => 'Requisition',
        'check-badge' => 'Approved',
        'megaphone' => 'Job posting',
        'globe-alt' => 'Career site',
        'magnifying-glass' => 'Search',
        'user-plus' => 'Referral',
        'users' => 'People',
        'user-group' => 'Team',
        'user-circle' => 'Profile',
        'identification' => 'Candidate',
        'funnel' => 'Funnel',
        'view-columns' => 'Pipeline',
        'calendar-days' => 'Calendar',
        'video-camera' => 'Video interview',
        'clipboard-document-list' => 'Scorecard',
        'document-text' => 'Document',
        'document-check' => 'Offer letter',
        'pencil-square' => 'Edit',
        'arrow-right-end-on-rectangle' => 'Joining',
        'arrows-right-left' => 'Handover',
        'building-office-2' => 'Organisation',
        'briefcase' => 'Briefcase',
        'trophy' => 'Target',
        'banknotes' => 'Incentive',
        'currency-rupee' => 'Rupee',
        'bolt' => 'Automation',
        'arrow-path-rounded-square' => 'Workflow',
        'bell-alert' => 'Alert',
        'chat-bubble-left-right' => 'Conversation',
        'envelope' => 'E-mail',
        'device-phone-mobile' => 'Mobile',
        'sparkles' => 'AI',
        'light-bulb' => 'Insight',
        'cpu-chip' => 'Intelligence',
        'chart-bar' => 'Bar chart',
        'presentation-chart-line' => 'Analytics',
        'chart-pie' => 'Pie chart',
        'clock' => 'Time',
        'shield-check' => 'Security',
        'lock-closed' => 'Lock',
        'finger-print' => 'Identity',
        'key' => 'Key',
        'document-magnifying-glass' => 'Audit',
        'puzzle-piece' => 'Integration',
        'code-bracket' => 'API',
        'cloud-arrow-up' => 'Upload',
        'table-cells' => 'Spreadsheet',
        'squares-2x2' => 'Modules',
        'map-pin' => 'Location',
        'academic-cap' => 'Campus',
        'heart' => 'Care',
        'star' => 'Star',
        'rocket-launch' => 'Launch',
        'book-open' => 'Guide',
        'newspaper' => 'News',
        'play-circle' => 'Video',
        'phone' => 'Phone',
        'scale' => 'Legal',
        'lifebuoy' => 'Support',
    ];

    /**
     * @var array<string, string> hue key => label
     */
    public const array HUES = [
        'teal' => 'Teal',
        'navy' => 'Navy',
        'mint' => 'Mint',
        'sky' => 'Sky',
        'violet' => 'Violet',
        'amber' => 'Amber',
        'coral' => 'Coral',
        'slate' => 'Slate',
    ];

    public static function render(?string $name, string $class = 'ps-icon'): HtmlString
    {
        if (! is_string($name) || ! array_key_exists($name, self::OPTIONS)) {
            return new HtmlString('');
        }

        try {
            return new HtmlString(svg('heroicon-o-'.$name, $class, ['aria-hidden' => 'true', 'focusable' => 'false'])->toHtml());
        } catch (Throwable) {
            return new HtmlString('');
        }
    }

    public static function hue(?string $hue): string
    {
        return is_string($hue) && array_key_exists($hue, self::HUES) ? $hue : 'teal';
    }

    /**
     * @return array<string, string>
     */
    public static function pickerOptions(): array
    {
        return collect(self::OPTIONS)->sort()->all();
    }
}
