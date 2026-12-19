<?php

namespace App\Filament\Pages;

use App\Enums\EmployeeStatus;
use App\Filament\Resources\CandidateApplications\CandidateApplicationResource;
use App\Filament\Resources\RecruiterPerformanceSnapshots\RecruiterPerformanceSnapshotResource;
use App\Filament\Resources\RecruitmentRequisitions\RecruitmentRequisitionResource;
use App\Models\Employee;
use App\Models\User;
use App\Services\HierarchyService;
use App\Services\Identity\HierarchyIntegrityService;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * A read-only visualization of HierarchyService's existing closure-table hierarchy, plus a single
 * controlled reassignment action — HierarchyService, the employee_hierarchy closure table, and
 * EmployeeObserver's incremental maintenance of it are all preserved untouched (Section 32). Node
 * "inspect" links navigate to the existing scoped resources rather than duplicating their data.
 */
class OrganizationHierarchy extends Page
{
    protected string $view = 'filament.pages.organization-hierarchy';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShare;

    protected static string|UnitEnum|null $navigationGroup = 'Organisation';

    protected static ?int $navigationSort = 20;

    protected static ?string $navigationLabel = 'Organization / Hierarchy';

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user !== null && ((bool) $user->can('hierarchy.view-all') || $user->employee_id !== null);
    }

    /**
     * @var array<int, array{employee: Employee, team_size: int, children: array<int, array<string, mixed>>}>|null
     */
    private ?array $trees = null;

    /**
     * @return array<int, array{employee: Employee, team_size: int, children: array<int, array<string, mixed>>}>
     */
    public function getTrees(): array
    {
        return $this->trees ??= $this->buildTrees();
    }

    /**
     * The header, from the organisation shown — never an assumed chain of role titles, since each
     * customer names and layers its roles differently.
     */
    public function getSummary(): string
    {
        $trees = $this->getTrees();

        if ($trees === []) {
            return 'No reporting lines to show.';
        }

        $people = array_sum(array_map(fn (array $tree): int => $this->countPeople($tree), $trees));
        $levels = max(array_map(fn (array $tree): int => $this->countLevels($tree), $trees));

        return $people.' '.str('person')->plural($people).' in '.count($trees).' reporting '.str('line')->plural(count($trees)).', up to '.$levels.' '.str('level')->plural($levels).' deep';
    }

    /**
     * @param  array{children: array<int, array<string, mixed>>}  $node
     */
    private function countPeople(array $node): int
    {
        return 1 + array_sum(array_map(fn (array $child): int => $this->countPeople($child), $node['children']));
    }

    /**
     * @param  array{children: array<int, array<string, mixed>>}  $node
     */
    private function countLevels(array $node): int
    {
        return 1 + ($node['children'] === [] ? 0 : max(array_map(fn (array $child): int => $this->countLevels($child), $node['children'])));
    }

    /**
     * @return array<int, array{employee: Employee, team_size: int, children: array<int, array<string, mixed>>}>
     */
    private function buildTrees(): array
    {
        /** @var User $user */
        $user = Filament::auth()->user();
        $hierarchy = app(HierarchyService::class);

        if ($user->can('hierarchy.view-all')) {
            return Employee::query()
                ->whereNull('reports_to_id')
                ->get()
                ->map(fn (Employee $root) => $hierarchy->treeFor($root->id))
                ->filter()
                ->values()
                ->all();
        }

        if ($user->employee_id === null) {
            return [];
        }

        $tree = $hierarchy->treeFor($user->employee_id);

        return $tree !== null ? [$tree] : [];
    }

    public function canReassign(): bool
    {
        return (bool) Filament::auth()->user()?->can('hierarchy.reassign');
    }

    public function candidatesUrl(int $employeeId): string
    {
        return CandidateApplicationResource::getUrl('index', ['filters' => ['recruiter' => ['value' => $employeeId]]]);
    }

    public function vacanciesUrl(int $employeeId): string
    {
        return RecruitmentRequisitionResource::getUrl('index', ['filters' => ['manager' => ['value' => $employeeId]]]);
    }

    public function performanceUrl(int $employeeId): string
    {
        return RecruiterPerformanceSnapshotResource::getUrl('index', ['filters' => ['employee' => ['value' => $employeeId]]]);
    }

    public function reassignManagerAction(): Action
    {
        return Action::make('reassignManager')
            ->label('Reassign Manager')
            ->icon('heroicon-o-arrows-right-left')
            ->visible(fn (): bool => $this->canReassign())
            ->schema(function (array $arguments) {
                $employee = Employee::query()->findOrFail($arguments['employeeId']);
                /** @var User $user */
                $user = Filament::auth()->user();
                $visible = app(HierarchyService::class)->visibleEmployeeIdsFor($user);

                // Phase 8.4: only current employees inside the actor's hierarchy, never someone in
                // the moved employee's own reporting line (HierarchyIntegrityService re-checks).
                return [
                    Select::make('reports_to_id')
                        ->label('New Manager')
                        ->options(Employee::query()
                            ->where('status', EmployeeStatus::Active->value)
                            ->whereNotIn('id', app(HierarchyService::class)->descendantIdsOf($employee->id))
                            ->when($visible !== null, fn ($query) => $query->whereIn('id', $visible))
                            ->get()
                            ->mapWithKeys(fn (Employee $e) => [$e->id => $e->fullName()]))
                        ->searchable()
                        ->default($employee->reports_to_id)
                        ->required(),
                ];
            })
            ->action(function (array $arguments, array $data): void {
                abort_unless($this->canReassign(), 403);

                $employee = Employee::query()->findOrFail($arguments['employeeId']);
                /** @var User $user */
                $user = Filament::auth()->user();

                try {
                    app(HierarchyIntegrityService::class)->reassign($employee, (int) $data['reports_to_id'], $user);
                } catch (DomainException $e) {
                    Notification::make()->title('Manager could not be reassigned')->body($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title('Manager reassigned')->success()->send();
            });
    }
}
