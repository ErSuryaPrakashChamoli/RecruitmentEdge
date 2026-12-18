<?php

use App\Filament\Pages\Dashboard;
use App\Filament\Pages\InterviewWorkspace;
use App\Filament\Pages\Pipeline;
use App\Filament\Resources\CandidateApplications\CandidateApplicationResource;
use App\Filament\Resources\CandidateJoinings\CandidateJoiningResource;
use App\Filament\Resources\Candidates\CandidateResource;
use App\Filament\Resources\Interviews\InterviewResource;
use App\Filament\Resources\JobPostings\JobPostingResource;
use App\Filament\Resources\Offers\OfferResource;
use App\Filament\Resources\RecruiterPerformanceRules\RecruiterPerformanceRuleResource;
use App\Filament\Resources\RecruitmentDailyActivities\RecruitmentDailyActivityResource;
use App\Filament\Resources\RecruitmentRequisitions\RecruitmentRequisitionResource;
use App\Providers\Filament\AdminPanelProvider;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;

test('the menu groups follow the hiring journey, with daily work, insight and setup after it', function (): void {
    $panel = (new AdminPanelProvider(app()))->panel(Panel::make());

    $labels = collect($panel->getNavigationGroups())
        ->map(fn (NavigationGroup|string $group): string => $group instanceof NavigationGroup ? $group->getLabel() : $group)
        ->values()
        ->all();

    expect($labels)->toBe([
        'Overview',
        '1 · Requisition & Sourcing',
        '2 · Candidates & Screening',
        '3 · Interviews',
        '4 · Offer, Joining & Handover',
        'Recruiter Desk',
        'Candidate Experience',
        'Targets & Incentives',
        'Reports & Intelligence',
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
        ->and(RecruitmentRequisitionResource::getNavigationGroup())->toBe('1 · Requisition & Sourcing')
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
