<?php

namespace App\Livewire;

use App\Enums\FollowupStatus;
use App\Filament\Resources\CandidateApplications\CandidateApplicationResource;
use App\Filament\Resources\CandidateApplications\Tables\CandidateApplicationsTable;
use App\Filament\Resources\InformationSheets\Concerns\SharesInformationForm;
use App\Filament\Support\CandidateActions;
use App\Filament\Support\InterviewRatings;
use App\Models\CandidateApplication;
use App\Models\CandidateJoining;
use App\Models\Interview;
use App\Models\Offer;
use App\Models\RecruitmentFollowup;
use App\Services\InterviewRatings\InterviewRatingSummary;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Support\Enums\Size;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One application on the candidate page: where it stands, what comes next, and every action that can be taken on it, its
 * interviews, offer, joining and follow-ups (App\Filament\Support\CandidateActions), without leaving the page.
 *
 * The application is always read through CandidateApplicationResource's hierarchy scope, so an id outside the person's
 * team is a 404, and each action keeps its own permission check.
 */
class ApplicationWorkspace extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use SharesInformationForm;

    /**
     * Application actions shown as buttons, the most useful next step first; the rest sit in the two menus.
     */
    private const array BUTTONS = ['raiseOffer', 'selectCandidate', 'advanceStage', 'scheduleInterview', 'addFollowup'];

    private const array CLOSING = ['hold', 'reactivate', 'reject', 'dropout'];

    #[Locked]
    public int $applicationId;

    private ?CandidateApplication $application = null;

    /**
     * @var array<string, Model>
     */
    private array $related = [];

    public function boot(): void
    {
        foreach (CandidateActions::all() as $entry) {
            $this->cacheAction($entry['action']->after(function (): void {
                // The card shows the application as it is now, and the page refreshes its timeline.
                $this->application = null;
                $this->related = [];
                $this->dispatch('refresh-page');
            }));
        }
    }

    public function mount(int $applicationId): void
    {
        $this->applicationId = $applicationId;
        $this->application();
    }

    /**
     * Lets a link open one of this card's actions: ?action=…&actionComponent=application-{id}.
     */
    public function getDefaultActionUrlIdentifier(): string
    {
        return "application-{$this->applicationId}";
    }

    public function getDefaultActionRecord(Action $action): Model
    {
        $type = CandidateActions::typeOf((string) $action->getName());

        return $type === 'application' ? $this->application() : $this->relatedRecord($type, $action->getArguments()['record'] ?? null);
    }

    public function application(): CandidateApplication
    {
        return $this->application ??= CandidateApplicationResource::getEloquentQuery()
            ->with(['candidate', 'requisition.designation', 'requisition.location', 'requisition.department', 'recruiter', 'rejectionReason', 'dropoutReason'])
            ->findOrFail($this->applicationId);
    }

    /**
     * The application's own buttons: the first one that applies is the next step and stands out.
     *
     * @return list<Action|ActionGroup>
     */
    public function applicationButtons(): array
    {
        $buttons = collect(self::BUTTONS)
            ->map(fn (string $name): Action => ($this->cachedActions[$name])([]))
            ->filter(fn (Action $action): bool => $action->isVisible())
            ->values()
            ->map(fn (Action $action, int $position): Action => $action->button()->size(Size::Small)->color($position === 0 ? 'primary' : 'gray'));

        $closing = $this->visible('application', only: self::CLOSING);
        $more = $this->visible('application', except: [...self::BUTTONS, ...self::CLOSING, 'updateNextFollowup', 'viewRatings', 'allowLowRating']);

        return [
            ...$buttons,
            ...($closing === [] ? [] : [ActionGroup::make($closing)->livewire($this)->label('Hold or reject')->icon('heroicon-m-chevron-down')->iconPosition('after')->button()->size(Size::Small)->color('gray')]),
            ...($more === [] ? [] : [ActionGroup::make($more)->livewire($this)->label('More')->icon('heroicon-m-chevron-down')->iconPosition('after')->button()->size(Size::Small)->color('gray')]),
        ];
    }

    /**
     * The actions that apply to one interview, offer, joining or follow-up, as quiet links beside it.
     *
     * @return list<Action>
     */
    public function rowActions(string $type, Model $record): array
    {
        $this->related["{$type}:{$record->getKey()}"] = $record;

        // Words, not coloured icons: several rows of them stay readable.
        return array_map(
            fn (Action $action): Action => $action->link()->size(Size::Small)->icon(null)->color('primary'),
            $this->visible($type, ['record' => $record->getKey()]),
        );
    }

    public function followupAction(): ?Action
    {
        return $this->visible('application', only: ['updateNextFollowup'])[0] ?? null;
    }

    /**
     * @return list<array{label: string, state: string}>
     */
    public function journey(): array
    {
        return CandidateApplicationsTable::stageJourney($this->application());
    }

    /**
     * Interviews still to happen first, then the most recent ones.
     *
     * @return Collection<int, Interview>
     */
    public function interviews(): Collection
    {
        if (! auth()->user()?->can('interviews.manage')) {
            return new Collection;
        }

        return $this->application()->interviews()->with('interviewer', 'feedback')->latest('scheduled_at')->limit(5)->get()
            ->sortBy(fn (Interview $interview): int => $interview->status->isTerminal() || $interview->isSettled() ? 1 : 0)
            ->values();
    }

    /**
     * The interview rating so far, once a round has been rated.
     */
    public function ratings(): ?InterviewRatingSummary
    {
        $summary = InterviewRatings::canView($this->application()) ? InterviewRatings::summary($this->application()) : null;

        return $summary?->percent() !== null ? $summary : null;
    }

    /**
     * Beside the rating: all rounds, and letting a low-rated candidate go ahead.
     *
     * @return list<Action>
     */
    public function ratingsActions(): array
    {
        return array_map(
            fn (Action $action): Action => ($action->getName() === 'viewRatings' ? $action->label('See all rounds') : $action)->link()->size(Size::Small)->icon(null)->color('primary'),
            $this->visible('application', only: ['viewRatings', 'allowLowRating']),
        );
    }

    public function offer(): ?Offer
    {
        return auth()->user()?->can('viewAny', Offer::class) ? $this->application()->offers()->latest('id')->first() : null;
    }

    public function joining(): ?CandidateJoining
    {
        return auth()->user()?->can('viewAny', CandidateJoining::class) ? $this->application()->joining()->first() : null;
    }

    /**
     * @return Collection<int, RecruitmentFollowup>
     */
    public function followups(): Collection
    {
        if (! auth()->user()?->can('viewAny', RecruitmentFollowup::class)) {
            return new Collection;
        }

        return $this->application()->followups()->where('status', FollowupStatus::Pending)->reorder('followup_date')->limit(5)->get();
    }

    public function render(): View
    {
        return view('livewire.application-workspace', ['application' => $this->application()]);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  list<string>|null  $only
     * @param  list<string>  $except
     * @return list<Action>
     */
    private function visible(string $type, array $arguments = [], ?array $only = null, array $except = []): array
    {
        return collect($this->cachedActions)
            ->filter(fn (Action $action, string $name): bool => CandidateActions::typeOf($name) === $type
                && ($only === null || in_array($name, $only, true))
                && ! in_array($name, $except, true))
            ->map(fn (Action $action): Action => $action($arguments))
            ->filter(fn (Action $action): bool => $action->isVisible())
            ->values()
            ->all();
    }

    private function relatedRecord(string $type, mixed $key): Model
    {
        $key = is_scalar($key) ? (int) $key : 0;

        return $this->related["{$type}:{$key}"] ??= $this->application()->{CandidateActions::TYPES[$type]['relation']}()->findOrFail($key);
    }
}
