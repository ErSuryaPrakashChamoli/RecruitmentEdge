<?php

use App\Enums\CandidateStage;
use App\Enums\OfferRevisionStatus;
use App\Filament\Pages\Pipeline;
use App\Filament\Resources\CandidateApplications\Pages\ListCandidateApplications;
use App\Filament\Resources\CandidateJoinings\Pages\ListCandidateJoinings;
use App\Filament\Resources\Candidates\Pages\ListCandidates;
use App\Filament\Resources\CandidateSources\Pages\ListCandidateSources;
use App\Filament\Resources\Departments\Pages\ListDepartments;
use App\Filament\Resources\Interviews\Pages\ListInterviews;
use App\Filament\Resources\Offers\Pages\ListOffers;
use App\Filament\Resources\Offers\Pages\ViewOffer;
use App\Filament\Resources\Offers\RelationManagers\RevisionsRelationManager;
use App\Filament\Resources\RecruitmentFollowups\Pages\ListRecruitmentFollowups;
use App\Filament\Resources\RecruitmentRequisitions\Pages\ViewRecruitmentRequisition;
use App\Filament\Resources\RecruitmentRequisitions\RelationManagers\ApplicationsRelationManager;
use App\Filament\Resources\RecruitmentStages\Pages\ListRecruitmentStages;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\CandidateJoining;
use App\Models\CandidateSource;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Interview;
use App\Models\Offer;
use App\Models\OfferRevision;
use App\Models\RecruitmentFollowup;
use App\Models\RecruitmentRequisition;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Livewire\Livewire;

use function Filament\Support\get_query_orders;
use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    $this->travelTo('2026-09-20 10:00:00');

    $user = User::factory()->create(['employee_id' => Employee::factory()->create()->id]);
    $user->assignRole('chro');
    actingAs($user);
});

test('the record added last is on top, whatever its own name or date', function (string $page, Closure $factory): void {
    [$first, $second, $last] = lifecycleFixture(fn (): array => array_map(
        fn (int $position) => $factory($position)->create(),
        // Neither the lowest nor the highest name or date is added last, so no order by either gives this one.
        [1, 3, 2],
    ));

    Livewire::test($page)->assertCanSeeTableRecords([$last, $second, $first], inOrder: true);
})->with([
    'candidates' => [ListCandidates::class, fn (int $position): Factory => Candidate::factory()->state(['full_name' => "Candidate {$position}"])],
    'applications' => [ListCandidateApplications::class, fn (int $position): Factory => CandidateApplication::factory()->state(['application_date' => now()->addDays($position)])],
    'interviews' => [ListInterviews::class, fn (int $position): Factory => Interview::factory()->state(['scheduled_at' => now()->addDays($position)])],
    'offers' => [ListOffers::class, fn (int $position): Factory => Offer::factory()->state(['offer_date' => now()->addDays($position)])],
    'joinings' => [ListCandidateJoinings::class, fn (int $position): Factory => CandidateJoining::factory()->state(['expected_doj' => now()->addDays($position)])],
    'follow-ups' => [ListRecruitmentFollowups::class, fn (int $position): Factory => RecruitmentFollowup::factory()->state(['followup_date' => now()->addDays($position)])],
    'departments' => [ListDepartments::class, fn (int $position): Factory => Department::factory()->state(['name' => "Department {$position}"])],
]);

test('candidate sources are listed from A to Z, a new one included', function (): void {
    [$website, $agency, $justAdded] = lifecycleFixture(fn (): array => array_map(
        fn (string $name): CandidateSource => CandidateSource::factory()->create(['name' => $name]),
        ['Website', 'Agency', 'Instagram'],
    ));

    Livewire::test(ListCandidateSources::class)->assertCanSeeTableRecords([$agency, $justAdded, $website], inOrder: true);
});

test('the newest application is on top among the candidates of a requisition', function (): void {
    $requisition = RecruitmentRequisition::factory()->create();
    [$older, $newer] = CandidateApplication::factory()->count(2)->for($requisition, 'requisition')->create();

    Livewire::test(ApplicationsRelationManager::class, ['ownerRecord' => $requisition, 'pageClass' => ViewRecruitmentRequisition::class])
        ->assertCanSeeTableRecords([$newer, $older], inOrder: true);
});

test('the latest revision of an offer is on top', function (): void {
    $offer = Offer::factory()->create();
    $released = OfferRevision::factory()->for($offer)->create(['revision' => 1, 'status' => OfferRevisionStatus::Released]);
    $proposed = OfferRevision::factory()->for($offer)->create(['revision' => 2]);

    Livewire::test(RevisionsRelationManager::class, ['ownerRecord' => $offer, 'pageClass' => ViewOffer::class])
        ->assertCanSeeTableRecords([$proposed, $released], inOrder: true);
});

test('every list opens with the newest first, except candidate sources (A to Z) and the hiring stages (their own order)', function (): void {
    $panel = Filament::getPanel('admin');

    $opensWithTheOldest = collect($panel->getResources())
        ->filter(fn (string $resource): bool => $resource::hasPage('index') && $resource::canAccess())
        ->map(fn (string $resource): string => $resource::getPages()['index']->getPage())
        ->merge($panel->getPages())
        ->filter(fn (string $page): bool => is_subclass_of($page, HasTable::class) && $page::canAccess())
        ->filter(function (string $page): bool {
            $query = Livewire::test($page)->instance()->getFilteredSortedTableQuery();
            $order = $query === null ? null : get_query_orders($query)[0];

            return $order !== null && ! str_ends_with($order['direction'] ?? $order['sql'], 'desc');
        });

    expect($opensWithTheOldest->values()->all())->toEqualCanonicalizing([ListCandidateSources::class, ListRecruitmentStages::class]);
});

test('a candidate just added is on top of their column on the pipeline board', function (): void {
    $application = fn (array $attributes): CandidateApplication => lifecycleFixture(
        fn (): CandidateApplication => CandidateApplication::factory()->create(['current_stage' => CandidateStage::Sourced, ...$attributes]),
    );
    $untouchedSinceLastWeek = $application(['created_at' => now()->subWeek()]);
    $workedOnYesterday = $application(['created_at' => now()->subMonth(), 'last_activity_at' => now()->subDay()]);
    // More than one column shows, so a new candidate at the end would not be on the board at all.
    $workedOnLastMonth = collect(range(1, 15))->map(fn (int $day) => $application(['created_at' => now()->subMonths(3), 'last_activity_at' => now()->subMonth()->subDays($day)]));
    $justAdded = $application(['created_at' => now()]);

    $page = Livewire::test(Pipeline::class)->instance();
    $cards = $page->getCardsFor(collect($page->getColumns())->first(fn (array $column): bool => in_array(CandidateStage::Sourced, $column['stages'], true)));

    expect($cards['applications']->modelKeys())->toBe([
        $justAdded->id,
        $workedOnYesterday->id,
        $untouchedSinceLastWeek->id,
        ...$workedOnLastMonth->take(12)->pluck('id'),
    ])->and($cards['total'])->toBe(18);
});
