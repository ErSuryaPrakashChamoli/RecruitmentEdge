<?php

namespace App\Providers\Filament;

use App\Enums\AppTheme;
use App\Filament\Auth\StaffAppAuthentication;
use App\Filament\Pages\Auth\StaffLogin;
use App\Filament\Pages\Auth\StaffRequestPasswordReset;
use App\Filament\Pages\Auth\StaffResetPassword;
use App\Filament\Platform\Auth\PlatformProfile;
use App\Filament\Platform\Pages\Dashboard;
use App\Filament\Support\MenuModule;
use App\Http\Middleware\AddSecurityHeaders;
use App\Http\Middleware\EnforceStaffAccess;
use App\Http\Middleware\EnsurePlatformMfa;
use App\Http\Middleware\UseCandidateSessionContext;
use App\Services\Branding;
use Filament\Enums\ThemeMode;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsIconAlias;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * SaaS-5: the platform control plane — a separate panel at /platform, without tenancy. Only
 * platform operators get in (User::canAccessPanel: an active platform role), every one of them
 * with MFA; what each page and action allows comes from PlatformCapability, checked again by
 * every platform service. It shows operational metadata across tenants (PlatformDirectory) and a
 * tenant's data only through that tenant's own support grant — never by entering the tenant.
 */
class PlatformPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('platform')
            ->path('platform')
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->brandName(fn (): string => Branding::platformName().' · Platform')
            ->brandLogo(fn () => view('filament.branding.logo', ['name' => Branding::platformName(), 'tag' => 'Platform']))
            ->brandLogoHeight('2rem')
            ->favicon(asset('favicon.svg'))
            ->font('Instrument Sans')
            ->defaultThemeMode(ThemeMode::Light)
            ->sidebarCollapsibleOnDesktop()
            ->sidebarWidth('16rem')
            ->maxContentWidth(Width::Full)
            ->login(StaffLogin::class)
            ->passwordReset(StaffRequestPasswordReset::class, StaffResetPassword::class)
            ->profile(PlatformProfile::class, isSimple: false)
            ->multiFactorAuthentication([StaffAppAuthentication::make()->recoverable()->regenerableRecoveryCodes()], isRequired: true)
            ->multiFactorAuthenticationRequiredMiddlewareName(EnsurePlatformMfa::class)
            ->colors([
                // The same Navy & Teal as the organisations' panel; the logo says "Platform".
                'primary' => AppTheme::NAVY_TEAL_PRIMARY,
                'gray' => Color::Slate,
                'success' => Color::Emerald,
                'warning' => Color::Amber,
                'danger' => Color::Rose,
                'info' => Color::Blue,
            ])
            // The same menu as the organisations' panel: the work with customers in modules, one open at a time.
            ->navigationGroups([
                MenuModule::make('Tenants', 'menu-tenants', 'blue', 'Customers'),
                MenuModule::make('Commercial', 'menu-commercial', 'gold', 'Customers'),
                MenuModule::make('Support', 'menu-services', 'teal', 'Customers'),
                MenuModule::pages('Platform', 'slate'),
            ])
            ->renderHook(
                PanelsRenderHook::SIDEBAR_NAV_START,
                fn (): string => view('filament.components.sidebar-one-open-module')->render(),
            )
            // Who is signed in, by name, beside their picture; it opens their own account.
            ->renderHook(
                PanelsRenderHook::USER_MENU_BEFORE,
                fn (): string => view('filament.components.operator-name')->render(),
            )
            ->icons([
                PanelsIconAlias::SIDEBAR_COLLAPSE_BUTTON => Heroicon::OutlinedBars3BottomLeft,
                PanelsIconAlias::SIDEBAR_EXPAND_BUTTON => Heroicon::OutlinedBars3,
                PanelsIconAlias::PAGES_DASHBOARD_NAVIGATION_ITEM => 'menu-home',
            ])
            ->discoverPages(in: app_path('Filament/Platform/Pages'), for: 'App\Filament\Platform\Pages')
            ->pages([Dashboard::class])
            ->discoverWidgets(in: app_path('Filament/Platform/Widgets'), for: 'App\Filament\Platform\Widgets')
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
            // Persistent: every Livewire update re-checks the session and the operator's roles — a
            // revoked operator or a session from before a revocation is signed out on the spot.
            ->authMiddleware([
                EnforceStaffAccess::class,
                Authenticate::class,
            ], isPersistent: true);
    }
}
