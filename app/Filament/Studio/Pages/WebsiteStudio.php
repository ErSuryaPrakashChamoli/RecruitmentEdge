<?php

namespace App\Filament\Studio\Pages;

use App\Filament\Website\Concerns\EditsWebsite;
use App\Models\User;
use App\Services\Website\WebsiteAccess;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

/**
 * The Website studio's only page (/studio/website): the website editor for the website team — digital marketing,
 * social media, SEO and content people. What each person sees and may do follows their permissions (WebsiteAccess);
 * the team and the sign-in notice stay with platform operators.
 */
class WebsiteStudio extends Page
{
    use EditsWebsite;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected static ?string $navigationLabel = 'Website';

    protected static ?string $title = 'Website studio';

    protected static ?string $slug = 'website';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.website.editor';

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && WebsiteAccess::canEnter($user);
    }
}
