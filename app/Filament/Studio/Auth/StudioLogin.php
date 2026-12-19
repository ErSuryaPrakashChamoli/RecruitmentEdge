<?php

namespace App\Filament\Studio\Auth;

use App\Filament\Pages\Auth\StaffLogin;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;

/**
 * Website studio sign-in: the staff sign-in (per-account lockout, MFA challenge, audit), titled for the website team.
 */
class StudioLogin extends StaffLogin
{
    public function getHeading(): string|Htmlable|null
    {
        return 'Sign in to edit the website';
    }

    public function getSubheading(): string|Htmlable|null
    {
        if (filled($this->userUndertakingMultiFactorAuthentication)) {
            return parent::getSubheading();
        }

        return new HtmlString('For the website team. <a class="font-medium text-primary-600 hover:underline" href="'.e(url('/admin')).'">Recruiting teams sign in here</a>.');
    }
}
