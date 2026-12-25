<?php

namespace App\Filament\Resources\CandidateApplications\Actions;

use App\Enums\ApplicationStatus;
use App\Enums\FollowupType;
use App\Filament\Resources\InformationSheets\Actions\FormBeforeInterview;
use App\Filament\Resources\Interviews\Schemas\InterviewForm;
use App\Filament\Resources\Interviews\Tables\InterviewsTable;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\Interview;
use App\Models\Interviewer;
use App\Models\InterviewScorecard;
use App\Models\RecruitmentFollowup;
use App\Services\Intelligence\EvidenceLookup;
use App\Services\Intelligence\TalentSignalService;
use App\Services\InterviewSchedulingService;
use App\Services\InterviewService;
use App\Services\StageTransitionService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Support\Enums\Width;

/**
 * What can be done on one application besides moving its stage (CandidateApplicationsTable holds those). One
 * definition for the application page and for the application card on the candidate page.
 */
class ApplicationActions
{
    /**
     * EDGE Intelligence (Phase 7): this candidate's Talent Signal against the requisition's current
     * Role DNA — components and evidence. Recomputed on open only if stale (deterministic, no AI).
     */
    public static function talentSignal(): Action
    {
        return Action::make('talentSignal')
            ->label('Talent Signal')
            ->icon('heroicon-o-sparkles')
            ->color('gray')
            ->visible(fn (): bool => (bool) auth()->user()?->can('intelligence.view'))
            ->slideOver()
            ->modalWidth(Width::ThreeExtraLarge)
            ->modalHeading('Talent Signal')
            ->modalDescription('How this candidate aligns with the role as defined in its Role DNA — components and the facts behind them, not a single score. Advisory only.')
            ->modalContent(function (CandidateApplication $record) {
                $snapshot = app(TalentSignalService::class)->refresh($record);

                return view('filament.intelligence.talent-signal', [
                    'snapshot' => $snapshot,
                    'evidence' => app(EvidenceLookup::class)->for(auth()->user(), 'talent_signal', $snapshot->id)?->groupBy('subject_key') ?? collect(),
                ]);
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }

    /**
     * Invites the candidate to pick their own interview slot (Phase 4 self-scheduling) and shows
     * the temporary signed link to share. The candidate also sees the invitation in the portal.
     */
    public static function inviteToSelfSchedule(): Action
    {
        return FormBeforeInterview::then(
            Action::make('inviteToSelfSchedule')
                ->label('Invite to self-schedule')
                ->icon('heroicon-o-calendar')
                ->color('gray')
                ->visible(fn (CandidateApplication $record): bool => $record->status === ApplicationStatus::Active
                    && ! $record->current_stage->isAfterInterviews()
                    && (bool) auth()->user()?->can('interview-slots.manage')
                    && (bool) auth()->user()?->can('update', $record)),
            heading: fn (CandidateApplication $record): string => 'Invite '.self::candidateName($record).' to choose an interview time',
            submitLabel: 'Create invitation link',
            fields: fn (): array => [
                Select::make('interviewer_id')
                    ->label('Only this interviewer\'s slots')
                    ->options(fn (): array => Interviewer::selectOptions())
                    ->placeholder('Any interviewer')
                    ->searchable(),
                TextInput::make('round_name')->label('Round type')->datalist(fn (): array => array_values(InterviewScorecard::options()))->maxLength(255),
            ],
            run: function (CandidateApplication $record, array $data): void {
                $scheduling = app(InterviewSchedulingService::class);
                $interviewer = filled($data['interviewer_id'] ?? null) ? Employee::query()->whereKey(array_keys(Interviewer::selectOptions()))->find($data['interviewer_id']) : null;

                $invitation = InterviewsTable::guarded('Invitation could not be created', fn () => $scheduling->invite($record, auth()->user()?->employee, $interviewer, $data['round_name'] ?? null));

                Notification::make()
                    ->title('Self-scheduling invitation created')
                    ->body("Share this link with the candidate (valid until {$invitation->expires_at->format('d M Y')}). It also appears in their candidate portal:\n".$scheduling->signedLinkFor($invitation))
                    ->success()
                    ->persistent()
                    ->send();
            },
        );
    }

    public static function scheduleInterview(): Action
    {
        return FormBeforeInterview::then(
            Action::make('scheduleInterview')
                ->label('Schedule Interview')
                ->icon('heroicon-o-calendar-days')
                ->color('gray')
                ->visible(fn (CandidateApplication $record): bool => ! $record->current_stage->isAfterInterviews() && (bool) auth()->user()?->can('interviews.manage')),
            heading: fn (CandidateApplication $record): string => 'Schedule an interview for '.self::candidateName($record),
            submitLabel: 'Schedule interview',
            fields: fn (CandidateApplication $record): array => [Grid::make(2)->schema(InterviewForm::schedulingFields($record))],
            run: function (CandidateApplication $record, array $data): void {
                InterviewsTable::guarded('Interview could not be scheduled', fn () => app(InterviewService::class)->schedule($record, $data, auth()->user()?->employee));

                Notification::make()->title('Interview scheduled')->success()->send();
            },
        );
    }

    /**
     * Selects the candidate from their latest completed, non-rejected interview round — the same
     * InterviewService::selectCandidate() decision as the Interviews table's action. Not offered while
     * another round is still to be held or waits for its feedback.
     */
    public static function selectCandidate(): Action
    {
        return Action::make('selectCandidate')
            ->label('Select Candidate')
            ->color('success')
            ->icon('heroicon-o-trophy')
            ->requiresConfirmation()
            ->modalHeading(fn (CandidateApplication $record): string => 'Select '.self::candidateName($record))
            ->modalDescription(fn (CandidateApplication $record): string => InterviewsTable::maySelect($record) ? 'Moves the application to the Selected stage based on its latest completed interview.' : 'This candidate cannot be selected right now.')
            ->schema(fn (CandidateApplication $record): array => InterviewsTable::selectionNotices($record))
            ->modalSubmitAction(fn (CandidateApplication $record): ?bool => InterviewsTable::maySelect($record) ? null : false)
            ->visible(function (CandidateApplication $record): bool {
                $interview = self::latestSelectableInterview($record);

                return $interview !== null && InterviewsTable::canSelectCandidate($interview)
                    && app(StageTransitionService::class)->interviewFeedbackBlocker($record) === null;
            })
            ->action(function (CandidateApplication $record): void {
                $interview = self::latestSelectableInterview($record);

                abort_if($interview === null, 404);

                InterviewsTable::performSelectCandidate($interview);
            });
    }

    public static function addFollowup(): Action
    {
        return Action::make('addFollowup')
            ->label('Add Follow-up')
            ->icon('heroicon-o-bell-alert')
            ->color('gray')
            ->visible(fn (): bool => (bool) auth()->user()?->can('followups.manage'))
            ->modalHeading(fn (CandidateApplication $record): string => 'Add a follow-up for '.self::candidateName($record))
            ->modalSubmitActionLabel('Add follow-up')
            ->schema([
                Grid::make(2)->schema([
                    Select::make('followup_type')
                        ->label('Type')
                        ->options(collect(FollowupType::cases())->mapWithKeys(fn ($t) => [$t->value => $t->label()]))
                        ->required(),
                    DateTimePicker::make('followup_date')
                        ->label('Date and time')
                        ->required(),
                    Textarea::make('remarks')
                        ->columnSpanFull(),
                ]),
            ])
            ->action(function (CandidateApplication $record, array $data): void {
                RecruitmentFollowup::query()->create([
                    'candidate_application_id' => $record->id,
                    'recruiter_id' => $record->recruiter_id,
                    'followup_type' => $data['followup_type'],
                    'followup_date' => $data['followup_date'],
                    'status' => 'pending',
                    'remarks' => $data['remarks'] ?? null,
                    'created_by' => Filament::auth()->user()?->employee_id,
                ]);

                Notification::make()->title('Follow-up added')->success()->send();
            });
    }

    public static function updateNextFollowup(): Action
    {
        return Action::make('updateNextFollowup')
            ->label('Update Follow-up')
            ->icon('heroicon-o-pencil')
            ->color('gray')
            ->visible(fn (CandidateApplication $record): bool => (bool) auth()->user()?->can('update', $record))
            ->modalHeading(fn (CandidateApplication $record): string => 'Change the follow-up for '.self::candidateName($record))
            ->modalSubmitActionLabel('Save')
            ->schema([
                DateTimePicker::make('next_followup_at')
                    ->label('Next follow-up')
                    ->default(fn (CandidateApplication $record) => $record->next_followup_at),
                Textarea::make('remarks')
                    ->default(fn (CandidateApplication $record) => $record->remarks),
            ])
            ->action(function (CandidateApplication $record, array $data): void {
                $record->update([
                    'next_followup_at' => $data['next_followup_at'],
                    'remarks' => $data['remarks'] ?? null,
                ]);

                Notification::make()->title('Follow-up updated')->success()->send();
            });
    }

    private static function candidateName(CandidateApplication $record): string
    {
        return $record->candidate?->full_name ?? 'this candidate';
    }

    private static function latestSelectableInterview(CandidateApplication $record): ?Interview
    {
        return $record->interviews()
            ->orderByDesc('round_number')
            ->orderByDesc('scheduled_at')
            ->get()
            ->first(fn (Interview $interview): bool => app(InterviewService::class)->canSelectCandidateFrom($interview));
    }
}
