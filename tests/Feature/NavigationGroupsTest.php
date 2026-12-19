<?php

use App\Filament\Pages\Dashboard;
use App\Filament\Pages\HiringGuide;
use App\Filament\Pages\InterviewWorkspace;
use App\Filament\Pages\NotificationCenter;
use App\Filament\Pages\Pipeline;
use App\Filament\Resources\CandidateApplications\CandidateApplicationResource;
use App\Filament\Resources\CandidateJoinings\CandidateJoiningResource;
use App\Filament\Resources\Candidates\CandidateResource;
use App\Filament\Resources\Interviews\InterviewResource;
use App\Filament\Resources\JobPostings\JobPostingResource;
use App\Filament\Resources\Offers\OfferResource;
use App\Filament\Resources\RecruiterActions\RecruiterActionResource;
use App\Filament\Resources\RecruiterPerformanceRules\RecruiterPerformanceRuleResource;
use App\Filament\Resources\RecruitmentDailyActivities\RecruitmentDailyActivityResource;
use App\Filament\Resources\RecruitmentRequisitions\RecruitmentRequisitionResource;
use App\Livewire\CommandPalette;
use App\Models\Employee;
use App\Models\RecruiterAction;
use App\Models\User;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\Filament\PlatformPanelProvider;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Livewire\Livewire;
use Tests\Feature\Platform\PlatformWorld;

test('the menu groups follow the hiring journey, with daily work, insight and setup after it', function (): void {
    $panel = (new AdminPanelProvider(app()))->panel(Panel::make());

    $labels = collect($panel->getNavigationGroups())
        ->map(fn (NavigationGroup|string $group): string => $group instanceof NavigationGroup ? $group->getLabel() : $group)
        ->values()
        ->all();

    expect($labels)->toBe([
        'Overview',
        'Requisition & Sourcing',
        'Candidates & Screening',
        'Interviews',
        'Offer, Joining & Handover',
        'Recruiter Desk',
        'Candidate Experience',
        'Targets & Incentives',
        'Reports & Intelligence',
        'Tools & Setup',
        'Automation',
        'AI Assistant',
        'Templates & Setup',
        'Organisation',
        'Administration',
    ]);
});

test('the hiring journey screens appear in the order the work happens', function (): void {
    $journey = collect([
        RecruitmentRequisitionResource::class,
        JobPostingResource::class,
        CandidateResource::class,
        CandidateApplicationResource::class,
        Pipeline::class,
        InterviewWorkspace::class,
        InterviewResource::class,
        OfferResource::class,
        CandidateJoiningResource::class,
    ]);

    $panel = (new AdminPanelProvider(app()))->panel(Panel::make());
    $groupOrder = collect($panel->getNavigationGroups())
        ->map(fn (NavigationGroup|string $group): string => $group instanceof NavigationGroup ? $group->getLabel() : $group)
        ->flip();

    $positions = $journey->map(fn (string $screen): array => [$groupOrder[$screen::getNavigationGroup()], $screen::getNavigationSort()]);

    expect($positions->all())->toBe($positions->sort()->values()->all())
        ->and(RecruitmentRequisitionResource::getNavigationGroup())->toBe('Requisition & Sourcing')
        ->and(CandidateJoiningResource::getNavigationLabel())->toBe('Joining & Handover');
});

test('the Dashboard page belongs to the Overview navigation group', function (): void {
    expect(Dashboard::getNavigationGroup())->toBe('Overview');
});

test('recruiter rules sit with targets and incentives, and daily activities on the recruiter desk', function (): void {
    expect(RecruiterPerformanceRuleResource::getNavigationGroup())->toBe('Targets & Incentives')
        ->and(RecruitmentDailyActivityResource::getNavigationLabel())->toBe('Daily Activities')
        ->and(RecruitmentDailyActivityResource::getNavigationGroup())->toBe('Recruiter Desk');
});

/**
 * The modules a page tells the browser to keep closed, read from the page as the menu's script receives them.
 *
 * @return list<string>
 */
function navigationClosedModules(string $html): array
{
    preg_match("/setItem\('filament:sidebar:collapsed_groups', JSON\.stringify\(JSON\.parse\('(.*?)'\)\)\)/", $html, $script);

    return json_decode(json_decode('"'.$script[1].'"'), true);
}

test('the menu opens only the module of the page you are on', function (): void {
    (new RolePermissionSeeder)->run();
    $this->actingAs(User::factory()->create()->assignRole('chro'));

    $closedOnCandidates = navigationClosedModules($this->get(CandidateResource::getUrl())->assertOk()->getContent());
    $closedOnDashboard = navigationClosedModules($this->get(Dashboard::getUrl())->assertOk()->getContent());

    expect($closedOnCandidates)->toContain('Requisition & Sourcing', 'Interviews', 'Administration')
        ->and($closedOnCandidates)->not->toContain('Candidates & Screening')
        ->and($closedOnDashboard)->toContain('Candidates & Screening')
        ->and($closedOnDashboard)->not->toContain('Overview')
        ->and($closedOnDashboard)->not->toContain('Tools & Setup');
});

test('every row of both menus has a hue the theme draws, and every module an icon of the menu set', function (string $provider): void {
    $theme = file_get_contents(resource_path('css/filament/admin/theme.css'));

    foreach ((new $provider(app()))->panel(Panel::make())->getNavigationGroups() as $group) {
        expect($theme)->toContain('.re-module[data-hue="'.$group->getExtraSidebarAttributes()['data-hue'].'"]');

        if ($group->isCollapsible()) {
            expect($group->getIcon())->toStartWith('menu-')
                ->and(svg($group->getIcon())->toHtml())->toContain('<svg');
        }
    }
})->with([AdminPanelProvider::class, PlatformPanelProvider::class]);

test('the hiring guide stands first under tools and setup', function (): void {
    (new RolePermissionSeeder)->run();
    $this->actingAs(User::factory()->create()->assignRole('chro'));

    expect(HiringGuide::getNavigationGroup())->toBe('Tools & Setup');

    $this->get(Dashboard::getUrl())->assertOk()->assertSeeInOrder([
        'data-group-label="Reports &amp; Intelligence"',
        'data-group-label="Tools &amp; Setup"',
        HiringGuide::getUrl(),
        'data-group-label="Automation"',
    ], false);
});

test('the action center opens from the flash beside the search box, with the viewer\'s own open actions', function (): void {
    (new RolePermissionSeeder)->run();
    $employee = Employee::factory()->create();
    RecruiterAction::factory()->count(2)->create(['owner_id' => $employee->id]);
    RecruiterAction::factory()->create();
    $this->actingAs(User::factory()->create(['employee_id' => $employee->id])->assignRole('recruiter'));

    $this->get(Dashboard::getUrl())->assertOk()->assertSeeInOrder([
        'class="re-command-trigger"',
        'href="'.RecruiterActionResource::getUrl().'"',
        'aria-label="Action Center, 2 open"',
    ], false);
});

test('the flash is not offered to someone who may not open the action center', function (): void {
    (new RolePermissionSeeder)->run();
    $this->actingAs(User::factory()->create(['employee_id' => null])->assignRole('recruiter'));

    $this->get(Dashboard::getUrl())->assertOk()
        ->assertSee('class="re-command-trigger"', false)
        ->assertDontSee('class="re-command-flash"', false);
});

test('the bell offers the latest notifications and the notification list', function (): void {
    (new RolePermissionSeeder)->run();
    $this->actingAs(User::factory()->create()->assignRole('chro'));

    $this->get(Dashboard::getUrl())->assertOk()->assertSeeInOrder([
        'fi-topbar-database-notifications-btn',
        'Latest notifications',
        'href="'.NotificationCenter::getUrl().'"',
        'Notification list',
    ], false);
});

test('the action center and the notifications left the menu but are still found by the search', function (): void {
    (new RolePermissionSeeder)->run();
    $this->actingAs(User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('chro'));
    $this->get(Dashboard::getUrl())->assertOk();

    $inMenu = collect(Filament::getNavigation())
        ->flatMap(fn (NavigationGroup $group): array => collect($group->getItems())->map(fn (NavigationItem $item): string => $item->getLabel())->all());
    $found = collect(Livewire::test(CommandPalette::class)->get('navigation'))->pluck('label');

    expect($inMenu)->toContain('Hiring Guide')
        ->not->toContain('Action Center', 'Notifications')
        ->and($found)->toContain('Action Center', 'Notifications');
});

test('the platform menu opens the module of the current page, and its stand-alone pages are always in view', function (): void {
    $this->actingAs(PlatformWorld::build($this->tenant)->everything);

    $onTenants = $this->get('/platform/tenants')->assertOk()->getContent();
    $closedOnOverview = navigationClosedModules($this->get('/platform')->assertOk()->getContent());

    // The overview page is in no group, and "Platform" cannot be closed: neither may ever be listed.
    expect(navigationClosedModules($onTenants))->toBe(['Commercial', 'Support'])
        ->and($closedOnOverview)->toBe(['Tenants', 'Commercial', 'Support']);

    $this->get('/platform')->assertSeeInOrder(['data-group-label="Platform"', 'Platform audit', 'Compliance exports', 'Events', 'Public website'], false);
});
