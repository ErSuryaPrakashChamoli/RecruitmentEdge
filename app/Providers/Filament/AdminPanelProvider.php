<?php

namespace App\Providers\Filament;

use App\Enums\AppTheme;
use App\Filament\Auth\StaffAppAuthentication;
use App\Filament\Pages\Auth\ChooseTenant;
use App\Filament\Pages\Auth\StaffLogin;
use App\Filament\Pages\Auth\StaffRequestPasswordReset;
use App\Filament\Pages\Auth\StaffResetPassword;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\Profile;
use App\Filament\Support\MenuModule;
use App\Filament\Support\PageGuide;
use App\Filament\Support\RecentPages;
use App\Http\Middleware\AddSecurityHeaders;
use App\Http\Middleware\EnforceStaffAccess;
use App\Http\Middleware\EnsureStaffMfa;
use App\Http\Middleware\SetTenantContextFromPanel;
use App\Http\Middleware\SetWorkingTenantContext;
use App\Http\Middleware\UseCandidateSessionContext;
use App\Models\Tenant;
use App\Services\Tenancy\TenantContext;
use Filament\Actions\Action;
use Filament\Enums\ThemeMode;
use Filament\Facades\Filament;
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
use Filament\Widgets\AccountWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->brandName(config('app.name'))
            ->brandLogo(fn () => view('filament.branding.logo'))
            ->brandLogoHeight('2rem')
            ->favicon(asset('favicon.svg'))
            ->font('Instrument Sans')
            ->defaultThemeMode(ThemeMode::Light)
            ->sidebarCollapsibleOnDesktop()
            ->sidebarWidth('16rem')
            // Lists use the whole width of the screen.
            ->maxContentWidth(Width::Full)
            // SaaS-1: Filament's native tenancy — every panel page lives under /admin/{tenant slug}.
            // IdentifyTenant checks User::canAccessTenant() (membership, usable tenant, a role);
            // SetTenantContextFromPanel (persistent, so Livewire updates too) turns the selection
            // into the TenantContext that models, roles, jobs and caches enforce on their own.
            ->tenant(Tenant::class, slugAttribute: 'slug', ownershipRelationship: 'tenant')
            ->tenantMiddleware([SetTenantContextFromPanel::class], isPersistent: true)
            // The organisation is shown in the top bar (components.organisation), not in a box over the menu.
            ->tenantMenu(false)
            // SaaS-2: the switcher lists only tenants the person may enter (User::getTenants); the
            // chooser also sets the default. Tenant-less, but signed in (and MFA-checked).
            ->tenantMenuItems([
                Action::make('chooseOrganisation')
                    ->label('All organisations')
                    ->icon('heroicon-o-building-office-2')
                    ->url(fn (): string => ChooseTenant::getUrl())
                    ->visible(fn (): bool => (Filament::auth()->user()?->accessibleTenants()->count() ?? 0) > 1),
            ])
            ->authenticatedRoutes(function (): void {
                Route::get('/organisations', ChooseTenant::class)->middleware(EnsureStaffMfa::class)->name('choose-tenant');
            })
            // Phase 8.4: per-account lockout on top of Filament's per-IP throttle; staff password
            // reset (single-use, expiring broker tokens); email changes apply only once verified.
            // Phase 8.6 (D8.6-027): a Filament action without an explicit policy method throws in
            // local and test runs, so a missing rule is caught before release. In production a
            // missing method is denied by AppServiceProvider's Gate::before (fail closed, no error).
            ->strictAuthorization(fn (): bool => app()->environment(['local', 'testing']))
            ->login(StaffLogin::class)
            // SaaS-2: the request page answers the same for every address (no enumeration).
            ->passwordReset(StaffRequestPasswordReset::class, StaffResetPassword::class)
            ->emailChangeVerification()
            // Phase 8.4: authenticator-app MFA with recovery codes, required per person (roles and
            // permissions in config/identity.php) by EnsureStaffMfa.
            ->multiFactorAuthentication([StaffAppAuthentication::make()->recoverable()->regenerableRecoveryCodes()], isRequired: true)
            ->multiFactorAuthenticationRequiredMiddlewareName(EnsureStaffMfa::class)
            ->profile(Profile::class, isSimple: false)
            // SaaS-1/2: the profile (tenant-less URL) works in the person's working tenant. Its route
            // middleware is persistent so the bell's poll and every other Livewire update from the
            // page run in that tenant too, not only updates to the page component itself.
            ->persistentMiddleware([SetWorkingTenantContext::class])
            // SaaS-1: notifications are tenant-owned, so the tenant-less simple pages (MFA enrolment)
            // show no bell; their user menu, with sign-out, stays.
            ->databaseNotifications(fn (): bool => TenantContext::current()->hasTenant())
            ->databaseNotificationsPolling('30s')
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn (): string => TenantContext::current()->hasTenant() ? Blade::render('<livewire:command-palette />') : '',
            )
            // The command search (Ctrl K or "/") finds records, actions and pages, so it replaces Filament's search field.
            ->globalSearch(false)
            // The hiring journey (requisition to joining) and the search box share the top bar's free space.
            ->renderHook(
                PanelsRenderHook::GLOBAL_SEARCH_BEFORE,
                fn (): string => view('filament.components.hiring-journey')->render()
                    .(TenantContext::current()->hasTenant() ? view('filament.components.command-search')->render() : ''),
            )
            // What the page is for and how to use it, under its title.
            ->renderHook(
                PanelsRenderHook::PAGE_HEADER_HEADING_AFTER,
                fn (array $scopes): string => view('filament.components.page-guide', ['guide' => PageGuide::forScopes($scopes)])->render(),
            )
            // One module is open at a time: the one of the page you are on, or the one you open.
            ->renderHook(
                PanelsRenderHook::SIDEBAR_NAV_START,
                fn (): string => view('filament.components.sidebar-one-open-module')->render(),
            )
            // Whose data this is, beside the person's own menu. A phone's top bar has no room for it, so there
            // it opens the menu drawer. Tenant-less pages have no organisation to name.
            ->renderHook(
                PanelsRenderHook::USER_MENU_BEFORE,
                fn (): string => Filament::getTenant() === null ? '' : view('filament.components.organisation')->render(),
            )
            ->renderHook(
                PanelsRenderHook::SIDEBAR_NAV_START,
                fn (): string => Filament::getTenant() === null ? '' : view('filament.components.organisation')->render(),
            )
            // The pages and records opened last, at the end of the menu. They belong to an organisation.
            ->renderHook(
                PanelsRenderHook::SIDEBAR_NAV_END,
                fn (): string => Filament::getTenant() === null ? '' : view('filament.components.recent', ['pages' => RecentPages::visit(request()->route())])->render(),
            )
            // One search: the top-bar Search box opens the Ctrl/Cmd+K palette, which also finds every
            // record Filament's global search did, so Filament's own field is off.
            ->globalSearch(false)
            ->renderHook(
                PanelsRenderHook::GLOBAL_SEARCH_BEFORE,
                fn (): string => view('filament.components.command-palette-trigger')->render(),
            )
            // SaaS-3: a trial tenant sees when its trial ends.
            ->renderHook(
                PanelsRenderHook::BODY_START,
                fn (): string => view('filament.components.trial-banner')->render(),
            )
            ->renderHook(
                PanelsRenderHook::HEAD_START,
                fn (): string => view('filament.components.theme-anti-fouc')->render(),
            )
            ->colors([
                // Navy & Teal (HumIQ's palette) is the default theme; others override --primary-* in theme.css.
                'primary' => AppTheme::NAVY_TEAL_PRIMARY,
                'gray' => Color::Slate,
                'success' => Color::Emerald,
                'warning' => Color::Amber,
                'danger' => Color::Rose,
                'info' => Color::Blue,
            ])
            // The menu follows the hiring journey: a position is requested and sourced, candidates are
            // screened and interviewed, an offer is made, the hire joins and is handed over to HumIQ
            // (which closes the position). Daily work, insight and setup come after the journey. The
            // numbered steps are in the top bar only, so the names here carry no number. The Action Center
            // and the notifications are in the top bar too: the flash beside the search box and the bell.
            ->navigationGroups([
                MenuModule::pages('Overview', 'iris'),
                MenuModule::make('Requisition & Sourcing', 'menu-requisition', 'teal', 'Hiring'),
                MenuModule::make('Candidates & Screening', 'menu-people', 'blue', 'Hiring'),
                MenuModule::make('Interviews', 'menu-interviews', 'plum', 'Hiring'),
                MenuModule::make('Offer, Joining & Handover', 'menu-offer', 'lime', 'Hiring'),
                MenuModule::make('Recruiter Desk', 'menu-work', 'gold', 'Team & Results'),
                MenuModule::make('Candidate Experience', 'menu-communication', 'coral', 'Team & Results'),
                MenuModule::make('Targets & Incentives', 'menu-targets', 'teal', 'Team & Results'),
                MenuModule::make('Reports & Intelligence', 'menu-insights', 'plum', 'Team & Results'),
                MenuModule::pages('Tools & Setup', 'iris'),
                MenuModule::make('Automation', 'menu-workflows', 'lime', 'Tools & Setup'),
                MenuModule::make('AI Assistant', 'menu-assistant', 'teal', 'Tools & Setup'),
                MenuModule::make('Templates & Setup', 'menu-templates', 'gold', 'Tools & Setup'),
                MenuModule::make('Organisation', 'menu-organisation', 'green', 'Tools & Setup'),
                MenuModule::make('Administration', 'menu-admin', 'slate', 'Tools & Setup'),
            ])
            ->icons([
                PanelsIconAlias::SIDEBAR_COLLAPSE_BUTTON => Heroicon::OutlinedBars3BottomLeft,
                PanelsIconAlias::SIDEBAR_EXPAND_BUTTON => Heroicon::OutlinedBars3,
                PanelsIconAlias::PAGES_DASHBOARD_NAVIGATION_ITEM => 'menu-home',
            ])
            // Saving a create or edit form goes back to the list, on every resource.
            ->resourceCreatePageRedirect('index')
            ->resourceEditPageRedirect('index')
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                AccountWidget::class,
            ])
            ->middleware([
                // Phase 8.8 (D8.8-001): the panel always uses the staff session cookie and guard.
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
                // Phase 8.8 (SEC-88-11): the sign-in and password-reset pages get defensive headers.
                AddSecurityHeaders::class,
            ])
            // Phase 8.4: persistent, so Livewire updates are re-checked too — a suspended or revoked
            // login, or a session from before a revocation, is signed out on its next request.
            ->authMiddleware([
                EnforceStaffAccess::class,
                Authenticate::class,
            ], isPersistent: true);
    }
}
