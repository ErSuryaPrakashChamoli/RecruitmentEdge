<?php

namespace App\Filament\Resources\Interviews\Tables;

use App\Enums\ApplicationStatus;
use App\Enums\CandidateStage;
use App\Enums\FeedbackRecommendation;
use App\Enums\InterviewMode;
use App\Enums\InterviewResult;
use App\Enums\InterviewRoundNumber;
use App\Enums\InterviewStatus;
use App\Enums\OpeningStep;
use App\Filament\Concerns\GuardsDomainExceptions;
use App\Filament\Exports\InterviewExporter;
use App\Filament\Resources\Interviews\InterviewResource;
use App\Filament\Resources\Interviews\Schemas\InterviewerBriefing;
use App\Filament\Resources\Interviews\Schemas\InterviewForm;
use App\Filament\Support\AmountInput;
use App\Filament\Support\InterviewRatings;
use App\Filament\Support\OpeningPlaces;
use App\Models\CandidateApplication;
use App\Models\Interview;
use App\Models\Interviewer;
use App\Models\InterviewFeedback;
use App\Models\InterviewScorecard;
use App\Models\RecruitmentRejectionReason;
use App\Services\ClientCurrency;
use App\Services\InterviewFeedbackService;
use App\Services\InterviewRatings\InterviewRatingService;
use App\Services\InterviewRatings\InterviewRatingSummary;
use App\Services\InterviewService;
use App\Services\Openings\RequisitionOpenings;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ExportAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Livewire\Component as LivewireComponent;

/**
 * @phpstan-import-type Snapshot from InterviewScorecard
 */
class InterviewsTable
{
    /** The feedback listed below an interview is read again when some was added from the top of its page. */
    public const string FEEDBACK_ADDED = 'interview-feedback-added';

    use GuardsDomainExceptions;

    /**
     * Value of the `rounds` filter that lists every round. Links that point at particular interviews
     * (e.g. the Action Center) pass it, as the list otherwise shows each application's current round only.
     */
    public const string ALL_ROUNDS = 'all';

    /**
     * "Now at Offer Released", or "Now at Interview Round 2 · Rejected": where the candidate is, for the interviewer
     * following them after their round (owner, 2026-12-22).
     */
    public static function candidateNow(CandidateApplication $application): string
    {
        return 'Now at '.($application->pipelineStage?->name ?? $application->current_stage->label())
            .($application->status === ApplicationStatus::Active ? '' : ' · '.$application->status->label());
    }

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with([
                'interviewer',
                'feedback',
                'candidateApplication' => ['candidate', 'recruiter', 'requisition.designation', 'interviews.feedback', 'pipelineStage'],
            ]))
            ->columns([
                TextColumn::make('candidateApplication.candidate.full_name')
                    ->label('Candidate')
                    ->html()
                    ->formatStateUsing(fn ($record) => view('filament.tables.columns.person-name', [
                        'name' => $record->candidateApplication->candidate->full_name,
                        'subtitle' => $record->candidateApplication->requisition?->designation?->name,
                    ]))
                    ->searchable(),
                TextColumn::make('candidateApplication.application_code')
                    ->label('Application')
                    ->description(fn (Interview $record): string => self::candidateNow($record->candidateApplication))
                    ->searchable(),
                TextColumn::make('round_number')
                    ->label('Round')
                    ->formatStateUsing(fn (int $state): string => self::roundLabel($state))
                    ->description(fn (Interview $record): HtmlString => new HtmlString(collect([$record->round_name, self::nextBookedRoundNote($record)])
                        ->filter()
                        ->map(fn (string $line): string => e($line))
                        ->implode('<br>')))
                    ->sortable(),
                TextColumn::make('interviewer.first_name')
                    ->label('Interviewer')
                    ->formatStateUsing(fn ($record) => $record->interviewer->fullName())
                    ->description(fn (Interview $record): ?string => $record->isAwaitingFeedback() ? 'Waiting for feedback' : null),
                TextColumn::make('scheduled_at')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('mode')
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn (InterviewMode $state) => $state->label()),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (Interview $record): string => $record->statusLabel())
                    ->color(fn (Interview $record): string => $record->statusColor())
                    ->description(fn (Interview $record): ?string => $record->ratingPercent() !== null ? 'Rated '.InterviewRatingSummary::format($record->ratingPercent()) : null),
                TextColumn::make('result')
                    ->badge()
                    ->formatStateUsing(fn (?InterviewResult $state) => $state?->label() ?? '—')
                    ->color(fn (?InterviewResult $state) => $state?->color() ?? 'gray'),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(collect(InterviewStatus::cases())->mapWithKeys(fn (InterviewStatus $s) => [$s->value => $s->label()])),
                Filter::make('awaiting_feedback')
                    ->label('Waiting for feedback')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->awaitingFeedback()),
                SelectFilter::make('rounds')
                    ->placeholder('Current round only')
                    ->options([self::ALL_ROUNDS => 'All rounds, finished ones too'])
                    ->query(fn (Builder $query, array $data): Builder => ($data['value'] ?? null) === self::ALL_ROUNDS
                        ? $query
                        : $query->whereIn($query->qualifyColumn('id'), self::currentRoundIds()))
                    // A round that has just been finished leaves the list, but its open action must still find it.
                    ->excludeWhenResolvingRecord(),
            ])
            ->recordActions([
                self::confirmAction(),
                self::rescheduleAction(),
                self::holdAction(),
                self::addFeedbackAction(),
                InterviewRatings::action(),
                self::completeAction(),
                self::selectCandidateAction(),
                self::scheduleNextRoundAction(),
                self::noShowAction(),
                self::cancelAction(),
                EditAction::make(),
            ])
            ->toolbarActions([
                ExportAction::make()
                    ->exporter(InterviewExporter::class)
                    ->visible(fn (): bool => (bool) auth()->user()?->can('reports.export')),
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->emptyStateHeading('No interviews scheduled')
            ->emptyStateDescription('Interviews scheduled against candidate applications will appear here.')
            ->emptyStateIcon('heroicon-o-video-camera');
    }

    /**
     * One interview per application: the earliest round still to be held or closed, or the latest
     * round once all are finished. Ranked within the viewer's own scope, so an interviewer who only
     * sees their second-round interview keeps it while someone else's first round is still open.
     */
    private static function currentRoundIds(): QueryBuilder
    {
        $finished = array_map(fn (InterviewStatus $status): string => $status->value, InterviewStatus::terminal());
        $isFinished = 'status in ('.implode(', ', array_fill(0, count($finished), '?')).')';

        $ranked = InterviewResource::getEloquentQuery()
            ->select('interviews.id')
            ->selectRaw(
                "row_number() over (partition by candidate_application_id order by case when {$isFinished} then 1 else 0 end, case when {$isFinished} then null else round_number end, round_number desc, id desc) as round_order",
                [...$finished, ...$finished],
            );

        return DB::query()->fromSub($ranked, 'ranked_interviews')->where('round_order', 1)->select('id');
    }

    public static function roundLabel(int $roundNumber): string
    {
        return InterviewRoundNumber::tryFrom($roundNumber)?->label() ?? (string) $roundNumber;
    }

    /**
     * Says when the following round is, since it has no row of its own until this one is finished.
     */
    private static function nextBookedRoundNote(Interview $record): ?string
    {
        $next = self::nextBookedRound($record);

        return $next !== null && (bool) auth()->user()?->can('view', $record->candidateApplication)
            ? 'Next: '.self::roundLabel($next->round_number).', '.$next->scheduled_at->format('d M Y, h:i A')
            : null;
    }

    private static function nextBookedRound(Interview $record): ?Interview
    {
        return $record->candidateApplication->interviews
            ->filter(fn (Interview $interview): bool => ! $interview->status->isTerminal() && $interview->round_number > $record->round_number)
            ->sortBy('round_number')
            ->first();
    }

    /**
     * The round the recruiter chose for this candidate while no interview is booked for it, read from
     * the loaded rounds (StageTransitionService::roundToBook() for one application).
     */
    private static function chosenRoundToBook(Interview $record): ?InterviewRoundNumber
    {
        $application = $record->candidateApplication;
        $chosen = $application->awaited_round;

        return $application->interviews
            ->reject(fn (Interview $interview): bool => $interview->status->didNotTakePlace())
            ->contains(fn (Interview $interview): bool => (bool) $chosen?->covers($interview->round_number)) ? null : $chosen;
    }

    /**
     * The round to book from this row: the one chosen for the candidate, else the one after the last
     * round held or booked, or the same round again when it was cancelled or the candidate did not
     * turn up. Null after the final round.
     */
    private static function roundToSchedule(Interview $record): ?InterviewRoundNumber
    {
        $chosen = self::chosenRoundToBook($record);

        if ($chosen !== null) {
            return $chosen;
        }

        $lastRound = (int) $record->candidateApplication->interviews
            ->reject(fn (Interview $interview): bool => $interview->status->didNotTakePlace())
            ->max('round_number');

        return InterviewRoundNumber::tryFrom(
            $record->status->didNotTakePlace() && $record->round_number > $lastRound ? $record->round_number : $lastRound + 1,
        );
    }

    /**
     * Offered while the application is still being interviewed and no later round is booked yet.
     */
    public static function canScheduleNextRound(Interview $record): bool
    {
        $application = $record->candidateApplication;

        return $application->status === ApplicationStatus::Active
            && $application->current_stage->order() < CandidateStage::Selected->order()
            && self::nextBookedRound($record) === null
            && self::roundToSchedule($record) !== null
            && (bool) auth()->user()?->can('create', Interview::class)
            && (bool) auth()->user()?->can('view', $application);
    }

    public static function scheduleNextRoundAction(): Action
    {
        return Action::make('scheduleNextRound')
            ->label(fn (Interview $record): string => self::roundToSchedule($record)?->value === $record->round_number ? 'Schedule Again' : 'Schedule Next Round')
            ->color('primary')
            ->icon('heroicon-o-calendar-days')
            ->visible(fn (Interview $record): bool => self::canScheduleNextRound($record))
            ->modalHeading(fn (Interview $record): string => 'Schedule an interview for '.$record->candidateApplication->candidate->full_name)
            ->modalSubmitActionLabel('Schedule interview')
            ->fillForm(fn (Interview $record): array => ['round_number' => self::roundToSchedule($record)?->value])
            ->schema(fn (Interview $record): array => [
                InterviewRatings::nextRoundNotice($record->candidateApplication, self::roundToSchedule($record)->value ?? $record->round_number),
                Grid::make(2)->schema(InterviewForm::schedulingFields($record->candidateApplication, roundNotice: false)),
            ])
            ->action(fn (Interview $record, array $data) => self::performScheduleNextRound($record, $data));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function performScheduleNextRound(Interview $record, array $data): void
    {
        self::guarded('Interview could not be scheduled', fn () => app(InterviewService::class)->schedule(
            $record->candidateApplication,
            $data,
            auth()->user()?->employee,
        ));

        Notification::make()->title('Interview scheduled')->success()->send();
    }

    /**
     * Whether the signed-in person manages this interview. The interviewer without interviews.manage sees it too, to give
     * their feedback, and nothing else (InterviewPolicy).
     */
    public static function canManage(Interview $record): bool
    {
        return (bool) auth()->user()?->can('update', $record);
    }

    /**
     * Whether there is still something to arrange or decide about this interview: not once it is finished, nor once it
     * has its feedback and the candidate was selected.
     */
    public static function isOpen(Interview $record): bool
    {
        return ! $record->status->isTerminal() && ! $record->isSettled();
    }

    public static function confirmAction(): Action
    {
        return Action::make('confirm')
            ->label('Confirm')
            ->color('success')
            ->icon('heroicon-o-check')
            ->visible(fn (Interview $record): bool => self::isOpen($record) && $record->status->awaitsConfirmation() && self::canManage($record))
            ->action(fn (Interview $record) => self::performConfirm($record));
    }

    public static function performConfirm(Interview $record): void
    {
        self::guarded('Interview could not be confirmed', fn () => app(InterviewService::class)->confirm($record));

        Notification::make()->title('Interview confirmed')->success()->send();
    }

    public static function rescheduleAction(): Action
    {
        return Action::make('reschedule')
            ->label('Reschedule')
            ->color('warning')
            ->icon('heroicon-o-calendar')
            ->visible(fn (Interview $record): bool => self::isOpen($record) && self::canManage($record))
            ->modalDescription('Choose a new time, another interviewer, or both. The candidate is told of a new time only.')
            ->fillForm(fn (Interview $record): array => self::rescheduleState($record))
            ->schema(fn (Interview $record): array => self::rescheduleSchema($record))
            ->action(fn (Interview $record, array $data) => self::performReschedule($record, $data));
    }

    /**
     * @return array<string, mixed>
     */
    public static function rescheduleState(Interview $record): array
    {
        return ['interviewer_id' => $record->interviewer_id, 'scheduled_at' => $record->scheduled_at];
    }

    /**
     * @return array<int, Component>
     */
    public static function rescheduleSchema(Interview $record): array
    {
        return [
            DateTimePicker::make('scheduled_at')->label('Date & time')->required(),
            Select::make('interviewer_id')
                ->label('Interviewer')
                ->options(fn (): array => Interviewer::selectOptions($record->interviewer_id))
                ->helperText('The new interviewer is told, and is then the only one who can give the feedback.')
                ->searchable()
                ->required(),
            Textarea::make('remarks')->label('Reason / remarks'),
        ];
    }

    /**
     * A new time, another interviewer, or both. With the time left as it is only the interviewer changes, and the
     * candidate is not written to. An interview on hold is taken up again, at the same time too.
     *
     * @param  array<string, mixed>  $data
     */
    public static function performReschedule(Interview $record, array $data): void
    {
        $scheduledAt = Carbon::parse($data['scheduled_at']);
        $interviewerId = (int) ($data['interviewer_id'] ?? $record->interviewer_id);
        $onlyInterviewer = $record->status !== InterviewStatus::Hold && $scheduledAt->format('Y-m-d H:i') === $record->scheduled_at->format('Y-m-d H:i');
        $remarks = $data['remarks'] ?? null;
        $actor = auth()->user()?->employee;

        self::guarded('Interview could not be rescheduled', fn () => $onlyInterviewer
            ? app(InterviewService::class)->changeInterviewer($record, $interviewerId, $remarks, $actor)
            : app(InterviewService::class)->reschedule($record, $scheduledAt, $remarks, $actor, ['interviewer_id' => $interviewerId]));

        Notification::make()->title($onlyInterviewer ? 'Interviewer changed' : 'Interview rescheduled')->success()->send();
    }

    public static function holdAction(): Action
    {
        return Action::make('hold')
            ->label('Hold')
            ->color('warning')
            ->icon('heroicon-o-pause-circle')
            ->visible(fn (Interview $record): bool => self::isOpen($record) && $record->status !== InterviewStatus::Hold && self::canManage($record))
            ->schema(self::holdSchema())
            ->action(fn (Interview $record, array $data) => self::performHold($record, $data));
    }

    /**
     * @return array<int, Component>
     */
    public static function holdSchema(): array
    {
        return [
            Textarea::make('remarks')->label('Why is this interview on hold?')->required(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function performHold(Interview $record, array $data): void
    {
        self::guarded('Interview could not be put on hold', fn () => app(InterviewService::class)->hold(
            $record,
            (string) ($data['remarks'] ?? ''),
            auth()->user()?->employee,
        ));

        Notification::make()->title('Interview put on hold')->success()->send();
    }

    public static function completeAction(): Action
    {
        return Action::make('complete')
            ->label('Complete')
            ->color('success')
            ->icon('heroicon-o-check-circle')
            ->modalDescription('The interviewer\'s feedback must be in before an interview can be completed.')
            ->visible(fn (Interview $record): bool => self::isOpen($record) && self::canManage($record))
            ->schema(fn (Interview $record): array => self::completeSchema($record))
            ->action(fn (Interview $record, array $data) => self::performComplete($record, $data));
    }

    /**
     * "Selected" cannot be chosen while the rating is too low to go ahead (InterviewService refuses it too).
     *
     * @return array<int, Component>
     */
    public static function completeSchema(Interview $record): array
    {
        $ratings = app(InterviewRatingService::class);
        $blocker = $ratings->completionBlocker($record);
        $percent = $ratings->summary($record->candidateApplication, (int) $record->round_number)->percent();

        return [
            InterviewRatings::notice($record->candidateApplication, $blocker),
            Text::make('Interview rating so far: '.InterviewRatingSummary::format($percent ?? 0).($ratings->passPercent() > 0 ? ". Pass mark: {$ratings->passPercent()}%." : '.'))
                ->visible($percent !== null && $blocker === null),
            Select::make('result')
                ->options(collect(InterviewResult::cases())->mapWithKeys(fn (InterviewResult $r) => [$r->value => $r->label()]))
                ->disableOptionWhen(fn (string $value): bool => $blocker !== null && $value === InterviewResult::Selected->value)
                ->live()
                ->required(),
            Select::make('rejection_reason_id')
                ->label('Rejection Reason')
                ->options(fn (): array => RecruitmentRejectionReason::groupedActiveOptions())
                ->searchable()
                ->required(fn (Get $get) => $get('result') === InterviewResult::Rejected->value)
                ->visible(fn (Get $get) => $get('result') === InterviewResult::Rejected->value),
        ];
    }

    /**
     * InterviewService enforces the domain guards (feedback required, rejection reason required)
     * for every write path, so they arrive here as DomainException. Surface them as a notification
     * and halt the action — an uncaught one renders a 500 error page over the panel.
     *
     * @param  array<string, mixed>  $data
     */
    public static function performComplete(Interview $record, array $data): void
    {
        self::guarded('Interview could not be completed', fn () => app(InterviewService::class)->complete(
            $record,
            InterviewResult::from($data['result']),
            auth()->user()?->employee,
            filled($data['rejection_reason_id'] ?? null)
                ? RecruitmentRejectionReason::query()->find($data['rejection_reason_id'])
                : null,
        ));

        Notification::make()->title('Interview completed')->success()->send();
    }

    /**
     * The explicit pipeline "Selected" decision (InterviewService::selectCandidate()), separate from
     * any single round's result.
     */
    public static function selectCandidateAction(): Action
    {
        return Action::make('selectCandidate')
            ->label('Select Candidate')
            ->color('success')
            ->icon('heroicon-o-trophy')
            ->requiresConfirmation()
            ->modalDescription(fn (Interview $record): string => self::maySelect($record->candidateApplication) ? 'Moves the application to the Selected stage.' : 'This candidate cannot be selected right now.')
            ->schema(fn (Interview $record): array => self::selectionNotices($record->candidateApplication))
            ->modalSubmitAction(fn (Interview $record): ?bool => self::maySelect($record->candidateApplication) ? null : false)
            ->visible(fn (Interview $record): bool => self::canSelectCandidate($record))
            ->action(fn (Interview $record) => self::performSelectCandidate($record));
    }

    /**
     * Why the candidate cannot be selected on their interview rating, or null.
     */
    public static function selectionBlocker(CandidateApplication $application): ?string
    {
        return app(InterviewRatingService::class)->stageBlocker($application, CandidateStage::Selected);
    }

    /**
     * Why the candidate cannot be selected because every opening of the requisition is taken, or null.
     */
    public static function openingBlocker(CandidateApplication $application): ?string
    {
        return app(RequisitionOpenings::class)->blocker($application, OpeningStep::Selected);
    }

    /**
     * Whether nothing but the recruiter's decision stands between the candidate and Selected.
     */
    public static function maySelect(CandidateApplication $application): bool
    {
        return self::selectionBlocker($application) === null && self::openingBlocker($application) === null;
    }

    /**
     * What stands in the way, one reason at a time.
     *
     * @return array<int, Component>
     */
    public static function selectionNotices(CandidateApplication $application): array
    {
        $ratingBlocker = self::selectionBlocker($application);

        return [
            InterviewRatings::notice($application, $ratingBlocker),
            OpeningPlaces::notice($application, $ratingBlocker === null ? self::openingBlocker($application) : null),
        ];
    }

    public static function canSelectCandidate(Interview $record): bool
    {
        $application = $record->candidateApplication;

        return app(InterviewService::class)->canSelectCandidateFrom($record)
            && $application->status === ApplicationStatus::Active
            && $application->current_stage->order() < CandidateStage::Selected->order()
            && self::chosenRoundToBook($record) === null
            && (bool) auth()->user()?->can('transitionStage', $application);
    }

    public static function performSelectCandidate(Interview $record): void
    {
        abort_unless((bool) auth()->user()?->can('transitionStage', $record->candidateApplication), 403);

        self::guarded('Candidate could not be selected', fn () => app(InterviewService::class)->selectCandidate($record, auth()->user()?->employee));

        Notification::make()->title('Candidate selected')->success()->send();
    }

    /**
     * Completing an interview requires feedback, so feedback has to be capturable from the same
     * surface as the Complete action — otherwise the guard above is a dead end from the list page.
     * Offered to the assigned interviewer only, and until they have given it (InterviewFeedbackService); everybody else
     * waits for them, or gives the interview to somebody else with "Reschedule".
     */
    public static function addFeedbackAction(): Action
    {
        return Action::make('addFeedback')
            ->label('Add Feedback')
            ->color('gray')
            ->icon('heroicon-o-chat-bubble-left-right')
            ->visible(fn (Interview $record): bool => self::canAddFeedback($record))
            ->modalHeading(fn (Interview $record): string => "Your feedback on {$record->candidateApplication->candidate->full_name}")
            ->schema(fn (Interview $record): array => self::feedbackSchema($record))
            ->action(fn (Interview $record, array $data) => self::performAddFeedback($record, $data))
            ->after(fn (LivewireComponent $livewire) => $livewire->dispatch(self::FEEDBACK_ADDED));
    }

    /**
     * Whether the signed-in person is the interviewer whose feedback is still to be given.
     */
    public static function canAddFeedback(Interview $record): bool
    {
        $user = auth()->user();

        return $user !== null
            && ! $record->status->isTerminal()
            && $record->feedback->isEmpty()
            && app(InterviewFeedbackService::class)->canSubmit($user, $record);
    }

    /**
     * @param  InterviewFeedback|null  $corrected  the feedback being corrected, which is rated on the factors first used
     * @return array<int, Component>
     */
    public static function feedbackSchema(Interview $interview, ?InterviewFeedback $corrected = null): array
    {
        [$least, $most] = ClientCurrency::monthlyPayRange();
        $askForOneMonth = 'Enter the net pay for one month, between '.ClientCurrency::format($least, 0).' and '.ClientCurrency::format($most, 0).'.';

        return [
            InterviewerBriefing::otherRoundsFeedback($interview)->collapsed(),
            ...self::ratingFields($corrected?->scorecardSnapshot() ?? $interview->ratingScorecard()->snapshot()),
            Select::make('recommendation')
                ->options(collect(FeedbackRecommendation::cases())->mapWithKeys(fn (FeedbackRecommendation $r) => [$r->value => $r->label()]))
                ->required(),
            Textarea::make('feedback')->required()->columnSpanFull()
                ->helperText('Recorded in your name. It is locked once the interview is completed.'),
            AmountInput::make('proposed_net_salary')
                ->label('Proposed net pay per month')
                ->hint('Optional')
                ->helperText('What you think this candidate should take home each month. HR sees it with your feedback, as a reference only.')
                ->minValue($least)
                ->maxValue($most)
                ->validationMessages(['min' => $askForOneMonth, 'max' => $askForOneMonth])
                ->columnSpanFull(),
        ];
    }

    /**
     * One 1–5 rating per factor, and the round's rating they add up to, which is never typed.
     *
     * @param  Snapshot  $scorecard
     * @return array<int, Component>
     */
    private static function ratingFields(array $scorecard): array
    {
        return [
            Fieldset::make("{$scorecard['name']}: ratings (1–5)")
                ->columns(2)
                ->columnSpanFull()
                ->schema(array_map(fn (array $factor): Select => Select::make("ratings.{$factor['key']}")
                    ->label($factor['name'])
                    ->hint("Weightage {$factor['weight']}%")
                    ->helperText($factor['description'] ?? null)
                    ->options(InterviewFeedback::ratingOptions())
                    ->live()
                    ->required(), $scorecard['factors'])),
            Text::make(fn (Get $get): string => self::roundRatingNote($scorecard, $get('ratings')))
                ->columnSpanFull(),
        ];
    }

    /**
     * @param  Snapshot  $scorecard
     * @param  array<string, mixed>|null  $ratings
     */
    private static function roundRatingNote(array $scorecard, ?array $ratings): string
    {
        $percent = InterviewFeedback::percentFrom($scorecard['factors'], $ratings);
        $minimum = $scorecard['pass_percent'] !== null ? " This round needs at least {$scorecard['pass_percent']}%." : '';

        return ($percent === null
            ? 'The round rating is worked out from the ratings above and their weightage.'
            : 'Round rating: '.InterviewRatingSummary::format($percent).'.').$minimum;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function performAddFeedback(Interview $record, array $data): void
    {
        self::guarded('Feedback could not be recorded', fn () => app(InterviewFeedbackService::class)->submit($record, $data, auth()->user()));
        $record->unsetRelation('feedback');

        Notification::make()->title('Feedback added')->success()->send();
    }

    public static function noShowAction(): Action
    {
        return Action::make('noShow')
            ->label('No Show')
            ->color('danger')
            ->icon('heroicon-o-x-circle')
            ->visible(fn (Interview $record): bool => self::isOpen($record) && self::canManage($record))
            ->requiresConfirmation()
            ->action(fn (Interview $record) => self::performNoShow($record));
    }

    public static function performNoShow(Interview $record): void
    {
        self::guarded('Interview could not be marked as a no-show', fn () => app(InterviewService::class)->markNoShow($record, auth()->user()?->employee));

        Notification::make()->title('Interview marked no-show')->success()->send();
    }

    public static function cancelAction(): Action
    {
        return Action::make('cancelInterview')
            ->label('Cancel')
            ->color('gray')
            ->icon('heroicon-o-no-symbol')
            ->visible(fn (Interview $record): bool => self::isOpen($record) && self::canManage($record))
            ->schema([Textarea::make('remarks')->label('Reason')->required()->rows(2)])
            ->modalDescription('The candidate and interviewer are notified and the calendar event is removed.')
            ->action(fn (Interview $record, array $data) => self::performCancel($record, $data['remarks']));
    }

    public static function performCancel(Interview $record, string $remarks): void
    {
        self::guarded('Interview could not be cancelled', fn () => app(InterviewService::class)->cancel($record, $remarks, auth()->user()?->employee));

        Notification::make()->title('Interview cancelled')->success()->send();
    }
}
