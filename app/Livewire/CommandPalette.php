<?php

namespace App\Livewire;

use App\Enums\ApplicationStatus;
use App\Enums\InterviewRoundNumber;
use App\Filament\Resources\CandidateApplications\CandidateApplicationResource;
use App\Filament\Resources\Candidates\CandidateResource;
use App\Filament\Resources\Offers\OfferResource;
use App\Filament\Resources\RecruitmentRequisitions\RecruitmentRequisitionResource;
use App\Filament\Support\CandidateActions;
use App\Filament\Support\CommandCatalog;
use App\Filament\Support\PageGuide;
use App\Filament\Support\RecentCandidates;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\CandidateJoining;
use App\Models\Interview;
use App\Models\Offer;
use App\Models\RecruitmentFollowup;
use App\Services\CandidateSearchTerm;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Resources\Resource;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Throwable;
use UnitEnum;

/**
<<<<<<< HEAD
<<<<<<< HEAD
 * A single Ctrl/Cmd+K surface combining record search, jump-to navigation, and action-style
 * commands (Section 10). It is the panel's only search: the top-bar Search box opens it
 * (resources/views/filament/components/command-palette-trigger.blade.php) and Filament's own
 * global search field is turned off.
 *
 * - Record search covers every resource Filament's global search would: the four recruitment
 *   resources first, then every other resource that canGloballySearch().
 * - Record search reuses each resource's own global-search config
 *   (getGlobalSearchEloquentQuery()/getGloballySearchableAttributes()/getGlobalSearchResultTitle()/
 *   getGlobalSearchResultUrl()) so results inherit hierarchy scoping from the resource's
 *   getEloquentQuery(). Dotted attributes (e.g. `candidate.full_name`) are matched through
 *   whereHas on the relation, exactly like Filament's native global search.
 * - Navigation is derived from the panel's registered resources and pages, filtered by each one's
 *   own canAccess(), so it never lists a destination the user would get a 403 on.
=======
=======
>>>>>>> main
 * The search box at the top of every page (Ctrl/Cmd+K or "/"): any candidate, application, requisition or offer, any
 * action of any module, and any page (owner, 2026-12-18, modelled on HumIQ's command center).
 *
 * - Choosing a candidate opens their page, where everything about them and every action is.
 * - Choosing an action that needs a record first asks which one ("pick"), listing only records it applies to, then opens
 *   the right page with the action ready to fill in.
 * - It is the panel's only search, so after the four recruitment lists it also searches every other list that
 *   canGloballySearch(), such as Users.
 *
 * Records are read through each resource's own scoped query and search configuration, actions through CommandCatalog and
 * CandidateActions, and pages through canAccess(), so nothing is listed that the person may not open. The box opens,
 * closes and moves with the keyboard in the browser (resources/views/filament/components/command-search.blade.php).
<<<<<<< HEAD
>>>>>>> main
=======
>>>>>>> main
 */
class CommandPalette extends Component
{
    private const int RESULTS_PER_RESOURCE = 5;

    private const int PICK_RESULTS = 8;

    /**
     * How many of the newest matching records are checked for "does this action apply" in the second step.
     */
    private const int PICK_CANDIDATES = 40;

    /**
     * Shown for an action a person looks for most, before anything is typed.
     */
    private const array SUGGESTED = [
        'module:candidates:create', 'candidate:advanceStage', 'candidate:scheduleInterview', 'candidate:addFollowup',
        'candidate:raiseOffer', 'module:recruitment-requisitions:create', 'candidate:joiningMarkJoined', 'person:sendMessage',
    ];

    /**
     * Resources searched first, with the group label shown. Every other globally searchable
     * resource follows (searchableResources()). What is searched and how a result is titled comes
     * entirely from each resource's own global-search config.
     *
     * @var array<class-string<resource>, string>
     */
    private const array PRIMARY_SEARCHABLE_RESOURCES = [
        CandidateResource::class => 'Candidates',
        CandidateApplicationResource::class => 'Applications',
        RecruitmentRequisitionResource::class => 'Requisitions',
        OfferResource::class => 'Offers',
    ];

    /**
     * False until the box is first opened, so a page load costs no search.
     */
    public bool $isOpen = false;

    public string $search = '';

    /**
     * What is searched: all, actions or candidates.
     */
    public string $mode = 'all';

    /**
     * The action waiting for its record, by CommandCatalog id.
     */
    public ?string $picking = null;

    public function opened(): void
    {
        $this->isOpen = true;
        $this->reset('search', 'mode', 'picking');
    }

    public function setMode(string $mode): void
    {
        $this->mode = in_array($mode, ['all', 'actions', 'candidates'], true) ? $mode : 'all';
    }

    public function pick(?string $commandId): void
    {
        // Only an action this person is offered, and only one that needs a record.
        $this->picking = filled($commandId) && filled($this->catalog[$commandId]['pick'] ?? null) ? $commandId : null;
        $this->search = '';
    }

    /**
     * Matching records.
     *
     * @return list<array{title: string, subtitle: string, url: string, group: string, key: int}>
     */
    #[Computed]
    public function results(): array
    {
        if (mb_strlen(trim($this->search)) < 2) {
            return [];
        }

        return collect($this->searchableResources())
            ->flatMap(fn (string $group, string $resourceClass) => $this->searchResource($resourceClass, $group))
            ->values()
            ->all();
    }

    /**
<<<<<<< HEAD
<<<<<<< HEAD
     * The primary resources, then every other panel resource the user can globally search,
     * grouped under its plural label — what Filament's top-bar search found before this replaced it.
=======
     * The four recruitment lists, then every other list in the panel the person can search, under its plural name.
>>>>>>> main
     *
     * @return array<class-string<resource>, string>
     */
    private function searchableResources(): array
    {
        if ($this->mode === 'candidates') {
            return [CandidateResource::class => 'Candidates'];
        }

        $others = collect(Filament::getCurrentOrDefaultPanel()?->getResources() ?? [])
            ->reject(fn (string $resourceClass): bool => array_key_exists($resourceClass, self::PRIMARY_SEARCHABLE_RESOURCES))
            ->filter(fn (string $resourceClass): bool => $resourceClass::canGloballySearch())
            ->mapWithKeys(fn (string $resourceClass): array => [$resourceClass => Str::headline($resourceClass::getPluralModelLabel())]);

        return [...self::PRIMARY_SEARCHABLE_RESOURCES, ...$others->all()];
    }

    /**
<<<<<<< HEAD
     * @return array<int, array{label: string, url: string}>
=======
     * Matching actions, best match first.
     *
     * @return list<array<string, mixed>>
>>>>>>> main
=======
     * Matching actions, best match first.
     *
     * @return list<array<string, mixed>>
>>>>>>> main
     */
    #[Computed]
    public function commands(): array
    {
        $catalog = $this->catalog;

        if (blank($this->search)) {
            return $this->mode === 'actions'
                ? array_values($catalog)
                : array_values(array_filter(array_map(fn (string $id): ?array => $catalog[$id] ?? null, self::SUGGESTED)));
        }

        return collect($catalog)
            ->map(fn (array $command): array => [...$command, 'score' => $this->score($command['title'], $command['module'].' '.$command['keywords'])])
            ->where('score', '>', 0)
            ->sortByDesc('score')
            ->take($this->mode === 'actions' ? 30 : 8)
            ->values()
            ->all();
    }

    /**
     * Every resource list and page in the panel the person can open, with what it is for.
     *
     * @return list<array{label: string, url: string, group: string, purpose: string}>
     */
    #[Computed]
    public function navigation(): array
    {
        $panel = Filament::getCurrentOrDefaultPanel();

        if ($panel === null) {
            return [];
        }

        $resources = collect($panel->getResources())
            ->filter(fn (string $resource): bool => $resource::hasPage('index') && $resource::shouldRegisterNavigation() && $resource::canAccess());

        $pages = collect($panel->getPages())
            ->filter(fn (string $page): bool => is_subclass_of($page, Page::class) && $page::shouldRegisterNavigation() && $page::canAccess());

        return $pages->merge($resources)
            ->map(fn (string $destination): ?array => $this->navigationEntry($destination))
            ->filter()
            ->unique('url')
            ->when(
                filled($this->search),
                fn (Collection $entries) => $entries->filter(fn (array $entry): bool => $this->score($entry['label'], $entry['group']) > 0),
            )
            ->sortBy('label')
            ->values()
            ->all();
    }

    /**
     * What the box shows now.
     *
     * @return list<array{key: string, label: string, items: list<array<string, mixed>>}>
     */
    public function groups(): array
    {
        if ($this->picking !== null) {
            return $this->group('pick', 'Choose', $this->pickItems());
        }

        $actions = collect($this->commands)->map(fn (array $command): array => [
            'id' => $command['id'],
            'title' => $command['title'],
            'subtitle' => $command['module'].($command['pick'] !== null ? " · choose the {$this->noun($command)} next" : ''),
            'icon' => $command['icon'],
            'url' => $command['url'],
            'pick' => $command['pick'] !== null ? $command['id'] : null,
        ])->all();

        if ($this->mode === 'actions') {
            return $this->group('actions', filled($this->search) ? 'Actions' : 'All actions', $actions);
        }

        $candidates = $this->candidateItems();

        if ($this->mode === 'candidates') {
            return $this->group('candidates', filled($this->search) ? 'Candidates' : 'Recent candidates', $candidates);
        }

        if (blank($this->search)) {
            return [
                ...$this->group('candidates', 'Recent candidates', $candidates),
                ...$this->group('actions', 'What do you want to do?', $actions),
            ];
        }

        // An application of a candidate already listed adds nothing: the candidate's page shows it.
        $listed = array_column($candidates, 'title');
        $records = collect($this->results)
            ->where('group', '!=', 'Candidates')
            ->reject(fn (array $result): bool => $result['group'] === 'Applications' && in_array(Str::before($result['title'], ' — '), $listed, true))
            ->groupBy('group')
            ->flatMap(fn (Collection $items, string $group): array => $this->group(Str::slug($group), $group, $items->map(fn (array $item): array => [
                'id' => $group.$item['key'],
                'title' => $item['title'],
                'subtitle' => $item['subtitle'],
                'icon' => match ($group) {
                    'Requisitions' => 'heroicon-o-briefcase',
                    'Offers' => 'heroicon-o-document-text',
                    default => 'heroicon-o-queue-list',
                },
                'url' => $item['url'],
            ])->all()));

        $pages = collect($this->navigation)->take(6)->map(fn (array $entry): array => [
            'id' => 'page'.$entry['url'],
            'title' => $entry['label'],
            'subtitle' => $entry['purpose'] ?: $entry['group'],
            'icon' => 'heroicon-o-arrow-right-circle',
            'url' => $entry['url'],
        ])->all();

        return [
            ...$this->group('candidates', 'Candidates', $candidates),
            ...$this->group('actions', 'Actions', $actions),
            ...$records,
            ...$this->group('pages', 'Pages', $pages),
        ];
    }

    /**
     * What an action needs chosen first: a candidate, or the kind of record it is about ("Requisition: approve").
     *
     * @param  array<string, mixed>  $command
     */
    private function noun(array $command): string
    {
        return $command['pick'] === 'row' ? Str::lower(Str::before($command['title'], ':')) : 'candidate';
    }

    /**
     * The title of the action waiting for its record.
     */
    public function pickTitle(): ?string
    {
        return $this->picking === null ? null : ($this->catalog[$this->picking]['title'] ?? null);
    }

    public function render(): View
    {
        return view('livewire.command-palette', ['groups' => $this->isOpen ? $this->groups() : []]);
    }

    /**
     * @return array<string, array{id: string, title: string, module: string, keywords: string, icon: string, url: ?string, pick: ?string}>
     */
    #[Computed]
    public function catalog(): array
    {
        return CommandCatalog::all();
    }

    /**
     * Candidates found (or opened last), each with where they stand and the actions used most.
     *
     * @return list<array<string, mixed>>
     */
    private function candidateItems(): array
    {
        if (! CandidateResource::canAccess()) {
            return [];
        }

        $keys = filled($this->search)
            ? collect($this->results)->where('group', 'Candidates')->pluck('key')->all()
            : RecentCandidates::ids();

        $candidates = CandidateResource::getEloquentQuery()->whereKey($keys)->get()->keyBy('id');

        // Nobody opened yet: the newest candidates in the person's team.
        if ($candidates->isEmpty() && blank($this->search)) {
            $candidates = CandidateResource::getEloquentQuery()->latest('id')->limit(self::RESULTS_PER_RESOURCE)->get()->keyBy('id');
            $keys = $candidates->keys()->all();
        }

        $applications = CandidateApplicationResource::getEloquentQuery()
            ->whereIn('candidate_id', $candidates->keys())
            ->with(['candidate', 'requisition.designation', 'recruiter'])
            ->latest('id')
            ->get()
            ->sortBy(fn (CandidateApplication $application): int => $application->status === ApplicationStatus::Active ? 0 : 1)
            ->groupBy('candidate_id');

        return collect($keys)
            ->map(fn (int $key): ?Candidate => $candidates->get($key))
            ->filter()
            ->map(fn (Candidate $candidate): array => $this->candidateItem($candidate, $applications->get($candidate->id)?->first()))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function candidateItem(Candidate $candidate, ?CandidateApplication $application): array
    {
        $shortcuts = [];

        if ($application !== null) {
            $actions = CandidateActions::all();

            foreach (['raiseOffer' => 'Raise offer', 'advanceStage' => 'Next stage', 'scheduleInterview' => 'Schedule interview', 'addFollowup' => 'Add follow-up'] as $name => $label) {
                $action = $actions[$name]['action']->record($application);

                if ($action->isVisible()) {
                    $shortcuts[] = ['label' => $label, 'url' => CandidateActions::url($name, $action, $application)];
                }
            }
        }

        return [
            'id' => "candidate{$candidate->id}",
            'title' => $candidate->full_name,
            'avatar' => $candidate->full_name,
            'subtitle' => collect([
                $candidate->mobile,
                $application === null ? 'Not applied to a position yet' : $this->position($application),
                $application?->current_stage->label(),
            ])->filter()->implode(' · '),
            'url' => CandidateResource::getUrl('view', ['record' => $candidate]),
            'shortcuts' => $shortcuts,
        ];
    }

    /**
     * The records the waiting action applies to.
     *
     * @return list<array<string, mixed>>
     */
    private function pickItems(): array
    {
        [$kind, $target] = explode(':', (string) $this->picking, 2);

        return match ($kind) {
            'candidate' => $this->pickForCandidateAction($target),
            'person' => $this->pickCandidate($target),
            'row' => $this->pickRow(Str::beforeLast($target, ':'), Str::afterLast($target, ':')),
            default => [],
        };
    }

    /**
     * Applications, interviews, offers, joinings or follow-ups the action applies to, found by the candidate.
     *
     * @return list<array<string, mixed>>
     */
    private function pickForCandidateAction(string $name): array
    {
        $entry = CandidateActions::all()[$name];
        $type = CandidateActions::TYPES[$entry['type']];
        $isApplication = $entry['type'] === 'application';

        $applications = CandidateApplicationResource::getEloquentQuery()
            ->when(filled($this->search), fn (Builder $query) => $query->whereIn(
                'candidate_id',
                $this->matching(CandidateResource::class, CandidateResource::getEloquentQuery())->select('candidates.id'),
            ));

        /** @var Builder<Model> $query */
        $query = $isApplication
            ? $applications->with(['candidate', 'requisition.designation', 'recruiter'])
            : $type['model']::query()
                ->whereIn('candidate_application_id', $applications->select('candidate_applications.id'))
                ->with(['candidateApplication.candidate', 'candidateApplication.requisition.designation', 'candidateApplication.recruiter']);

        return $query->latest('id')
            ->limit(self::PICK_CANDIDATES)
            ->get()
            ->filter(fn (Model $record): bool => $this->applies($entry['action'], $record))
            ->take(self::PICK_RESULTS)
            ->map(function (Model $record) use ($name, $entry): array {
                /** @var CandidateApplication $application */
                $application = $record instanceof CandidateApplication ? $record : $record->getRelationValue('candidateApplication');

                return [
                    'id' => "{$entry['type']}{$record->getKey()}",
                    'title' => $application->candidate->full_name,
                    'avatar' => $application->candidate->full_name,
                    'subtitle' => collect([$this->position($application), $this->stateOf($record), $application->candidate->mobile])->filter()->implode(' · '),
                    'url' => CandidateActions::url($name, (clone $entry['action'])->record($record), $record),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function pickCandidate(string $name): array
    {
        return $this->matching(CandidateResource::class, CandidateResource::getEloquentQuery())
            ->latest('id')
            ->limit(self::PICK_RESULTS)
            ->get()
            ->map(fn (Candidate $candidate): array => [
                'id' => "person{$candidate->id}",
                'title' => $candidate->full_name,
                'avatar' => $candidate->full_name,
                'subtitle' => collect([$candidate->mobile, $candidate->current_designation, $candidate->candidate_code])->filter()->implode(' · '),
                'url' => $name === 'edit'
                    ? CandidateResource::getUrl('edit', ['record' => $candidate])
                    : CandidateResource::getUrl('view', ['record' => $candidate, 'action' => $name]),
            ])
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function pickRow(string $slug, string $name): array
    {
        $resource = CommandCatalog::resourceBySlug($slug);
        $action = $resource === null ? null : CommandCatalog::rowAction($resource, $name);

        if ($action === null) {
            return [];
        }

        return $this->matching($resource, $resource::getGlobalSearchEloquentQuery())
            ->latest($resource::getModel()::make()->getQualifiedKeyName())
            ->limit(self::PICK_CANDIDATES)
            ->get()
            ->filter(fn (Model $record): bool => $name === 'edit' ? $resource::canEdit($record) : $this->applies($action, $record))
            ->take(self::PICK_RESULTS)
            ->map(fn (Model $record): array => [
                'id' => "row{$record->getKey()}",
                'title' => (string) $resource::getGlobalSearchResultTitle($record),
                'subtitle' => $this->details($resource, $record),
                'icon' => 'heroicon-o-chevron-right',
                'url' => CommandCatalog::rowUrl($resource, $name, $record),
            ])
            ->values()
            ->all();
    }

    /**
     * The action's own rule decides, so the list never offers a record the action would refuse.
     */
    private function applies(Action $action, Model $record): bool
    {
        return rescue(fn (): bool => (clone $action)->record($record)->isVisible(), false, report: false);
    }

    private function position(CandidateApplication $application): string
    {
        return (string) ($application->requisition?->designation?->name ?? $application->requisition?->code);
    }

    private function stateOf(Model $record): string
    {
        return match (true) {
            $record instanceof Interview => (InterviewRoundNumber::tryFrom($record->round_number)?->label() ?? "Round {$record->round_number}").', '.$record->scheduled_at?->format('d M, h:i A'),
            $record instanceof Offer => "{$record->offer_code}, {$record->status->label()}",
            $record instanceof CandidateJoining => 'Joining '.($record->expected_doj?->format('d M Y') ?? $record->status->label()),
            $record instanceof RecruitmentFollowup => $record->followup_type->label().', '.$record->followup_date->format('d M, h:i A'),
            $record instanceof CandidateApplication => $record->current_stage->label(),
            default => '',
        };
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array{key: string, label: string, items: list<array<string, mixed>>}>
     */
    private function group(string $key, string $label, array $items): array
    {
        return $items === [] ? [] : [['key' => $key, 'label' => $label, 'items' => array_values($items)]];
    }

    /**
     * How well a name fits what was typed: every word must start a word of the name or of its description; words in the
     * name count more, and a name that starts with the whole phrase comes first.
     */
    private function score(string $name, string $description): int
    {
        $name = ' '.Str::lower($name);
        $description = ' '.Str::lower($description);
        $term = Str::lower(trim($this->search));
        $score = str_starts_with($name, " {$term}") ? 10 : 0;

        foreach (preg_split('/\s+/', $term) ?: [] as $word) {
            $pattern = '/(?<![\p{L}\p{N}])'.preg_quote($word, '/').'/u';

            $points = match (true) {
                preg_match($pattern, $name) === 1 => 3,
                preg_match($pattern, $description) === 1 => 1,
                default => 0,
            };

            if ($points === 0) {
                return 0;
            }

            $score += $points;
        }

        return $score;
    }

    /**
     * @param  class-string<resource>  $resourceClass
     * @return list<array{title: string, subtitle: string, url: string, group: string, key: int}>
     */
    private function searchResource(string $resourceClass, string $group): array
    {
        if (! $resourceClass::canViewAny() || $resourceClass::getGloballySearchableAttributes() === []) {
            return [];
        }

        return $this->matching($resourceClass, $resourceClass::getGlobalSearchEloquentQuery())
            ->limit(self::RESULTS_PER_RESOURCE)
            ->get()
            ->map(function (Model $record) use ($resourceClass, $group): ?array {
                $url = $resourceClass::getGlobalSearchResultUrl($record);

                return $url === null ? null : [
                    'title' => (string) $resourceClass::getGlobalSearchResultTitle($record),
                    'subtitle' => $this->details($resourceClass, $record),
                    'url' => $url,
                    'group' => $group,
                    'key' => (int) $record->getKey(),
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @param  class-string<resource>  $resourceClass
     */
    private function details(string $resourceClass, Model $record): string
    {
        return collect($resourceClass::getGlobalSearchResultDetails($record))
            ->map(fn (mixed $value, string|int $label): string => is_string($label) ? "{$label}: {$value}" : (string) $value)
            ->implode(' · ');
    }

    /**
     * Narrows a resource's query to what was typed, through the resource's own searchable attributes.
     *
     * @template TModel of Model
     *
     * @param  class-string<resource>  $resourceClass
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function matching(string $resourceClass, Builder $query): Builder
    {
        $term = trim($this->search);

        // Phase 8.9 (P89-PERF-003): a complete email, mobile number or candidate code is an exact,
        // indexed candidate lookup; any other term keeps the substring match.
        if ($term === '' || ($resourceClass === CandidateResource::class && CandidateSearchTerm::applyExact($query, $term))) {
            return $query;
        }

        return $query->where(function (Builder $query) use ($resourceClass, $term): void {
            foreach (collect($resourceClass::getGloballySearchableAttributes())->flatten()->unique() as $attribute) {
                $this->applySearchConstraint($query, $attribute, $term);
            }
        });
    }

    /**
     * OR-matches one attribute; a dotted attribute (`relation.nested.column`) is matched through
     * whereHas on the relation path rather than as a (non-existent) column.
     */
    private function applySearchConstraint(Builder $query, string $attribute, string $term): void
    {
        if (! str_contains($attribute, '.')) {
            $query->orWhere($query->qualifyColumn($attribute), 'like', "%{$term}%");

            return;
        }

        $relation = Str::beforeLast($attribute, '.');
        $column = Str::afterLast($attribute, '.');

        $query->orWhereHas($relation, fn (Builder $related) => $related->where($related->qualifyColumn($column), 'like', "%{$term}%"));
    }

    /**
     * @param  class-string<resource|Page>  $destination
     * @return array{label: string, url: string, group: string, purpose: string}|null
     */
    private function navigationEntry(string $destination): ?array
    {
        try {
            $group = $destination::getNavigationGroup();

            return [
                'label' => (string) $destination::getNavigationLabel(),
                'url' => $destination::getUrl(),
                'group' => $group instanceof UnitEnum ? $group->name : (string) ($group ?? 'General'),
                'purpose' => PageGuide::for($destination)['purpose'] ?? '',
            ];
        } catch (Throwable) {
            // A page/resource whose URL needs route parameters can't be jumped to directly.
            return null;
        }
    }
}
