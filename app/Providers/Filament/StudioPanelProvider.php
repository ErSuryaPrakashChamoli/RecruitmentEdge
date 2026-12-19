<?php

namespace App\Providers\Filament;

use App\Enums\AppTheme;
use App\Filament\Auth\StaffAppAuthentication;
use App\Filament\Pages\Auth\StaffRequestPasswordReset;
use App\Filament\Pages\Auth\StaffResetPassword;
use App\Filament\Studio\Auth\StudioLogin;
use App\Filament\Studio\Auth\StudioProfile;
use App\Filament\Studio\Pages\WebsiteStudio;
use App\Http\Middleware\AddSecurityHeaders;
use App\Http\Middleware\EnforceStaffAccess;
use App\Http\Middleware\EnsurePlatformMfa;
use App\Http\Middleware\UseCandidateSessionContext;
use App\Models\User;
use App\Services\Branding;
use App\Services\Website\WebsiteTeamService;
use Filament\Enums\ThemeMode;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Event;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * The Website studio (/studio): where the website team — digital marketing, social media, SEO and content people —
 * edits the public website, and nothing else. It holds one page, the website editor, so no organisation's data and
 * no platform page can be reached from it; the admin panel refuses website team accounts (no tenant) and the
 * platform panel refuses them (no platform role). Platform operators who work on the website can use it too.
 *
 * Sign-in is the staff sign-in (per-account lockout, MFA challenge, audit): invitation link → choose a password (the
 * staff password policy) → an authenticator app whenever MFA is enforced (identity.mfa.enforce) → the editor. Every
 * request re-checks the session and the person's website access (EnforceStaffAccess, persistent).
 */
class StudioPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('studio')
            ->path('studio')
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->brandName(fn (): string => Branding::platformName().' · Website studio')
            ->brandLogo(fn () => view('filament.branding.logo', ['name' => Branding::platformName(), 'tag' => 'Website studio']))
            ->brandLogoHeight('2rem')
            ->favicon(asset('favicon.svg'))
            ->font('Instrument Sans')
            ->defaultThemeMode(ThemeMode::Light)
            ->login(StudioLogin::class)
            ->passwordReset(StaffRequestPasswordReset::class, StaffResetPassword::class)
            ->authPasswordBroker(WebsiteTeamService::BROKER)
            ->profile(StudioProfile::class, isSimple: false)
            ->multiFactorAuthentication([StaffAppAuthentication::make()->recoverable()->regenerableRecoveryCodes()], isRequired: true)
            ->multiFactorAuthenticationRequiredMiddlewareName(EnsurePlatformMfa::class)
            ->colors([
                'primary' => AppTheme::NAVY_TEAL_PRIMARY,
                'gray' => Color::Slate,
                'success' => Color::Emerald,
                'warning' => Color::Amber,
                'danger' => Color::Rose,
                'info' => Color::Blue,
            ])
            ->maxContentWidth(Width::Full)
            ->topNavigation()
            ->globalSearch(false)
            ->pages([WebsiteStudio::class])
            ->homeUrl(fn (): string => WebsiteStudio::getUrl(panel: 'studio'))
            ->middleware([
                UseCandidateSessionContext::class,
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                AddSecurityHeaders::class,
            ])
            // Persistent: every Livewire update re-checks the session and the person's website access — a suspended
            // or removed member is signed out on the spot.
            ->authMiddleware([
                EnforceStaffAccess::class,
                Authenticate::class,
            ], isPersistent: true);
    }

    public function boot(): void
    {
        // A website team member who chose a password from the invitation has joined the team.
        Event::listen(PasswordReset::class, function (PasswordReset $event): void {
            if ($event->user instanceof User) {
                app(WebsiteTeamService::class)->joined($event->user);
            }
        });
    }
}
