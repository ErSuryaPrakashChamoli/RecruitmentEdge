<?php

use App\Filament\Pages\HiringGuide;
use App\Filament\Resources\CandidateApplications\CandidateApplicationResource;
use App\Filament\Resources\Candidates\CandidateResource;
use App\Filament\Resources\Candidates\Pages\CreateCandidate;
use App\Filament\Resources\Candidates\Pages\ListCandidates;
use App\Filament\Resources\Offers\OfferResource;
use App\Filament\Support\PageGuide;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
});

function pageGuideUser(string $role): User
{
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

test('every page the guide names exists in the panel and has its own entry', function (): void {
    $panel = Filament::getPanel('admin');
    $pages = [...$panel->getResources(), ...$panel->getPages()];

    $named = collect(PageGuide::all())
        ->flatMap(fn (array $guide, string $page): array => array_filter([$page, $guide['next'] ?? null]))
        ->merge(collect(PageGuide::journey())->flatMap(fn (array $step): array => [$step['page'], ...$step['also']]))
        ->merge(collect(PageGuide::chapters())->flatten())
        ->unique();

    expect($named->reject(fn (string $page): bool => in_array($page, $pages, true))->values()->all())->toBe([])
        ->and($named->reject(fn (string $page): bool => PageGuide::for($page) !== null)->values()->all())->toBe([]);
});

test('a list page explains itself and the top bar marks where it is in the hiring journey', function (): void {
    actingAs(pageGuideUser('chro'))
        ->get(CandidateResource::getUrl())
        ->assertSeeInOrder(['aria-label="Hiring journey"', 'aria-current="step"', 'Candidates', 'Screening'], false)
        ->assertSee(PageGuide::for(CandidateResource::class)['purpose'])
        ->assertSee('How it works')
        ->assertSee('Next: '.CandidateApplicationResource::getNavigationLabel());
});

test('the guide belongs to the list page, not to a form or record of the same resource', function (): void {
    expect(PageGuide::forScopes([ListCandidates::class, CandidateResource::class]))->toBe(PageGuide::for(CandidateResource::class))
        ->and(PageGuide::forScopes([CreateCandidate::class, CandidateResource::class]))->toBeNull();
});

test('a sub-page of a step counts as that step', function (string $path, string $step): void {
    actingAs(pageGuideUser('chro'));

    $current = collect(PageGuide::journeyFor($path))->where('current', true)->pluck('label')->all();

    expect($current)->toBe([$step]);
})->with([
    'a candidate form' => ['admin/acme/candidates/create', 'Candidates'],
    'the pipeline board' => ['admin/acme/pipeline', 'Screening'],
    'a job posting' => ['admin/acme/job-postings', 'Requisition'],
]);

test('the journey offers only the steps a person may open', function (): void {
    $user = User::factory()->create();
    $user->givePermissionTo('candidates.viewAny', 'requisitions.viewAny');
    actingAs($user);

    $steps = collect(PageGuide::journeyFor('admin/acme'))->pluck('label');

    expect($steps)->toContain('Requisition', 'Candidates')
        ->and($steps)->not->toContain('Offer');
});

test('the hiring guide shows every step, and links only to the ones the person may open', function (): void {
    $user = pageGuideUser('employee');
    $user->givePermissionTo('candidates.viewAny');

    actingAs($user)
        ->get(HiringGuide::getUrl())
        ->assertSee(PageGuide::for(OfferResource::class)['purpose'])
        ->assertSee('href="'.CandidateResource::getUrl().'"', false)
        ->assertDontSee('href="'.OfferResource::getUrl().'"', false);
});

test('a list names its filter button in words', function (): void {
    actingAs(pageGuideUser('chro'))
        ->get(CandidateApplicationResource::getUrl())
        ->assertSeeInOrder(['fi-ta-filters', 'Filters'], false);
});
