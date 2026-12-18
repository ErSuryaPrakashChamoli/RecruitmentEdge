<?php

namespace App\Filament\Platform\Pages;

use App\Enums\PlatformCapability;
use App\Filament\Platform\Concerns\InteractsWithPlatform;
use App\Filament\Website\Concerns\EditsWebsite;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Platform → Website: the public website's CMS for platform operators. Owners and administrators
 * (platform.website.manage) edit and publish everything and manage the website team; sales
 * (platform.website.leads) works the enquiries. The website team itself works in the Website studio
 * (/studio) with the same editor (App\Filament\Website\Concerns\EditsWebsite).
 */
class Website extends Page
{
    use EditsWebsite;
    use InteractsWithPlatform;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected static string|UnitEnum|null $navigationGroup = 'Website';

    protected static ?string $navigationLabel = 'Public website';

    protected static ?string $title = 'Public website';

    protected static ?string $slug = 'website';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.website.editor';

    public static function canAccess(): bool
    {
        return self::allows(PlatformCapability::WebsiteManage) || self::allows(PlatformCapability::WebsiteLeads);
    }
}
