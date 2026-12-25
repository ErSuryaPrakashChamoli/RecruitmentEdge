<?php

namespace App\Filament\Resources\Candidates\Pages;

use App\Enums\ApplicationStatus;
use App\Enums\TimelineEventType;
use App\Enums\TimelineSource;
use App\Enums\TimelineVisibility;
use App\Filament\Resources\CandidateApplications\CandidateApplicationResource;
use App\Filament\Resources\CandidateCommunicationPreferences\Actions\EditPreferencesAction;
use App\Filament\Resources\CandidateCommunications\Actions\SendMessageAction;
use App\Filament\Resources\Candidates\Actions\ApplyToPositionAction;
use App\Filament\Resources\Candidates\CandidateResource;
use App\Filament\Resources\Candidates\Concerns\LeadsBackToCandidates;
use App\Filament\Resources\Candidates\Schemas\CandidateForm;
use App\Filament\Resources\Candidates\Schemas\CandidateInfolist;
use App\Filament\Resources\InformationSheets\Actions\InformationSheetActions;
use App\Filament\Resources\InformationSheets\Concerns\SharesInformationForm;
use App\Filament\Resources\Interviews\Tables\InterviewsTable;
use App\Filament\Support\RecentCandidates;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Services\CandidatePortalService;
use App\Services\CandidateTimelineService;
use App\Services\ExperienceDuration;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Everything about one person and everything to do with them, on one page (owner, 2026-12-18): the facts a
 * recruiter asks about, a card per application with all its actions (App\Livewire\ApplicationWorkspace),
 * the full details and tabs, and the unified timeline across every application (Phase 4).
 */
class ViewCandidate extends ViewRecord
{
    use LeadsBackToCandidates;
    use SharesInformationForm;

    protected static string $resource = CandidateResource::class;

    private const int APPLICATIONS_SHOWN = 4;

    protected string $view = 'filament.resources.candidates.view';

    protected function getHeaderActions(): array
    {
        return [
            ApplyToPositionAction::make()->color($this->applicationCount() === 0 ? 'primary' : 'gray'),
            SendMessageAction::make($this->getRecord())->color('gray'),
            $this->addNoteAction(),
            EditAction::make()->color('gray'),
            ActionGroup::make([
                InformationSheetActions::send($this->getRecord()),
                $this->invitePortalAction(),
                EditPreferencesAction::make(fn () => $this->getRecord()),
                $this->revokePortalAction(),
            ])->label('More')->icon('heroicon-m-ellipsis-horizontal')->button()->color('gray'),
        ];
    }

    public function getTitle(): string
    {
        return $this->getRecord()->full_name;
    }

    /**
     * Remembers who was opened, so the command search can offer them again (ids only, this session).
     */
    public function mount(int|string $record): void
    {
        parent::mount($record);

        RecentCandidates::remember($this->getRecord()->getKey());
    }

    /**
     * The applications worked on from this page: active ones first, then the latest. Older ones stay in the
     * Applications tab.
     *
     * @return list<int>
     */
    public function applicationIds(): array
    {
        return $this->scopedApplications()
            ->orderByRaw('case when status = ? then 0 else 1 end', [ApplicationStatus::Active->value])
            ->latest('id')
            ->limit(self::APPLICATIONS_SHOWN)
            ->pluck('id')
            ->all();
    }

    public function applicationCount(): int
    {
        return $this->scopedApplications()->count();
    }

    /**
     * The person at a glance, in the order a recruiter asks about them.
     *
     * @return array<string, string>
     */
    public function facts(): array
    {
        /** @var Candidate $record */
        $record = $this->getRecord();

        return array_filter([
            'Now' => collect([$record->current_designation, $record->current_company])->filter()->implode(' at '),
            'Experience' => (string) ExperienceDuration::label($record->total_experience),
            'Qualification' => (string) $record->qualification,
            'City' => (string) $record->current_city,
            'Notice' => $record->notice_period_days !== null ? (CandidateForm::NOTICE_PERIODS[$record->notice_period_days] ?? "{$record->notice_period_days} days") : '',
            'Current salary' => $record->current_salary !== null ? CandidateInfolist::salary($record->current_salary, $record->current_salary_basis) : '',
            'Expected salary' => $record->expected_salary !== null ? CandidateInfolist::salary($record->expected_salary, $record->expected_salary_basis) : '',
        ], filled(...));
    }

    /**
     * @return Builder<CandidateApplication>
     */
    private function scopedApplications(): Builder
    {
        return CandidateApplicationResource::getEloquentQuery()->where('candidate_id', $this->getRecord()->getKey());
    }

    /**
     * @return Collection<int, array{icon: string, color: string, title: string, subtitle: ?string, meta: ?string, at: Carbon}>
     */
    public function getTimeline(): Collection
    {
        /** @var Candidate $record */
        $record = $this->getRecord();

        return app(CandidateTimelineService::class)->forCandidate($record);
    }

    /**
     * Gives the candidate (or re-sends) candidate portal access. The set-password link is emailed to
     * the candidate only — never shown to staff (Phase 8.8, D8.8-037, SEC-88-04).
     */
    public function invitePortalAction(): Action
    {
        return Action::make('invitePortal')
            ->label(fn (): string => $this->getRecord()->portalAccount?->is_active ? 'Resend portal link' : 'Invite to portal')
            ->icon('heroicon-o-key')
            ->color('gray')
            ->visible(fn (): bool => (bool) auth()->user()?->can('portal.manage') && (bool) auth()->user()?->can('view', $this->getRecord()))
            ->schema([
                TextInput::make('email')
                    ->email()
                    ->required()
                    ->default(fn (): ?string => $this->getRecord()->portalAccount?->email ?? $this->getRecord()->email),
            ])
            ->action(function (array $data): void {
                /** @var Candidate $record */
                $record = $this->getRecord();

                InterviewsTable::guarded('Portal access could not be granted', fn () => app(CandidatePortalService::class)->invite($record, auth()->user()?->employee, $data['email']));

                Notification::make()
                    ->title('Portal invitation sent')
                    ->body('The candidate was emailed a link to set their password (valid for 48 hours). The link is sent only to the candidate.')
                    ->success()
                    ->send();
            });
    }

    public function revokePortalAction(): Action
    {
        return Action::make('revokePortal')
            ->label('Revoke portal access')
            ->icon('heroicon-o-no-symbol')
            ->color('danger')
            ->requiresConfirmation()
            ->visible(fn (): bool => (bool) $this->getRecord()->portalAccount?->is_active
                && (bool) auth()->user()?->can('portal.manage') && (bool) auth()->user()?->can('view', $this->getRecord()))
            ->action(function (): void {
                app(CandidatePortalService::class)->deactivate($this->getRecord()->portalAccount, auth()->user()?->employee);

                Notification::make()->title('Portal access revoked')->success()->send();
            });
    }

    public function addNoteAction(): Action
    {
        return Action::make('addNote')
            ->label('Add Note')
            ->icon('heroicon-o-pencil-square')
            ->color('gray')
            ->visible(fn (): bool => (bool) auth()->user()?->can('update', $this->getRecord()))
            ->schema([
                TextInput::make('title')
                    ->default('Note')
                    ->required()
                    ->maxLength(255),
                Textarea::make('description')
                    ->label('Note')
                    ->required()
                    ->maxLength(5000),
                Select::make('candidate_application_id')
                    ->label('Related application')
                    ->options(fn (): array => $this->getRecord()->applications()->pluck('application_code', 'id')->all())
                    ->placeholder('Candidate-level note'),
            ])
            ->action(function (array $data): void {
                /** @var Candidate $record */
                $record = $this->getRecord();

                app(CandidateTimelineService::class)->record(
                    $record,
                    TimelineEventType::Note,
                    $data['title'],
                    $data['description'],
                    TimelineSource::Recruiter,
                    TimelineVisibility::Internal,
                    auth()->user()?->employee,
                    ['application' => filled($data['candidate_application_id'] ?? null) ? $record->applications()->find($data['candidate_application_id']) : null],
                );

                Notification::make()->title('Note added to the timeline')->success()->send();
            });
    }
}
