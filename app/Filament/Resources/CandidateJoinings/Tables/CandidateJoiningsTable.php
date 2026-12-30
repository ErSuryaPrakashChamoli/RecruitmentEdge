<?php

namespace App\Filament\Resources\CandidateJoinings\Tables;

use App\Enums\AssetRequestStatus;
use App\Enums\DocumentationStatus;
use App\Enums\DocumentStatus;
use App\Enums\EmployeeStatus;
use App\Enums\JoiningStatus;
use App\Enums\JoiningStep;
use App\Filament\Exports\CandidateJoiningExporter;
use App\Filament\Resources\CandidateJoinings\Actions\AskForHandOverAction;
use App\Filament\Resources\CandidateJoinings\Actions\HandOverToHumiqAction;
use App\Filament\Resources\CandidateJoinings\Actions\RequestPreboardingAction;
use App\Filament\Resources\CandidateJoinings\Actions\SendLateDocumentsAction;
use App\Filament\Resources\CandidateJoinings\Actions\SendSignedLetterAction;
use App\Filament\Resources\CandidateJoinings\CandidateJoiningResource;
use App\Filament\Resources\HireSeparations\Actions\RaiseSeparationAction;
use App\Filament\Resources\JoiningAssetRequests\Actions\JoinerAssetActions;
use App\Filament\Resources\JoiningAssetRequests\Tables\JoiningAssetRequestsTable;
use App\Models\CandidateJoining;
use App\Models\Employee;
use App\Models\RecruitmentRejectionReason;
use App\Models\User;
use App\Services\CandidateJoiningService;
use App\Services\CandidateOnboardingService;
use App\Services\EmployeeConversionService;
use App\Services\HierarchyService;
use App\Services\Integrations\Humiq\HumiqConnectionService;
use App\Services\Integrations\Humiq\HumiqCorrections;
use App\Services\JoiningAssetService;
use App\Services\JoiningSteps;
use App\Services\Metrics\MetricPeriod;
use App\Services\OnboardingSections;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ExportAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

class CandidateJoiningsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('candidateApplication.candidate.full_name')
                    ->label('Candidate')
                    ->html()
                    ->formatStateUsing(fn ($record) => view('filament.tables.columns.person-name', [
                        'name' => $record->candidateApplication->candidate->full_name,
                        'subtitle' => $record->candidateApplication->requisition?->designation?->name,
                    ]))
                    ->searchable(),
                TextColumn::make('next_step')
                    ->label('Next step')
                    ->state(fn (CandidateJoining $record): string => self::nextStep($record))
                    ->weight(FontWeight::Medium),
                TextColumn::make('candidateApplication.requisition.code')
                    ->label('Position')
                    ->searchable(),
                TextColumn::make('candidateApplication.recruiter.first_name')
                    ->label('Recruiter')
                    ->formatStateUsing(fn ($record) => $record->candidateApplication->recruiter->fullName()),
                TextColumn::make('expected_doj')
                    ->label('Expected DOJ')
                    ->date()
                    ->sortable(),
                TextColumn::make('actual_doj')
                    ->label('Actual DOJ')
                    ->date()
                    ->placeholder('—'),
                TextColumn::make('confirmed_at')
                    ->label('Confirmation')
                    ->dateTime()
                    ->placeholder('Not confirmed'),
                TextColumn::make('risk')
                    ->label('Risk')
                    ->badge()
                    ->state(fn (CandidateJoining $record) => $record->riskLevel())
                    ->formatStateUsing(fn (string $state) => match ($state) {
                        'green' => 'On Track',
                        'yellow' => 'Needs Follow-up',
                        'closed' => 'Closed',
                        default => 'High Risk',
                    })
                    ->color(fn (string $state) => match ($state) {
                        'green' => 'success',
                        'yellow' => 'warning',
                        'closed' => 'gray',
                        default => 'danger',
                    }),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (JoiningStatus $state) => $state->label())
                    ->color(fn (JoiningStatus $state) => $state->color()),
                TextColumn::make('documentation')
                    ->label('Documentation')
                    ->badge()
                    ->state(fn (CandidateJoining $record): ?DocumentationStatus => $record->documentationStatus())
                    ->formatStateUsing(fn (DocumentationStatus $state): string => $state->label())
                    ->color(fn (DocumentationStatus $state): string => $state->color())
                    ->description(fn (CandidateJoining $record): ?string => self::waitingFor($record)['short'] ?? null)
                    ->tooltip(fn (CandidateJoining $record): ?string => self::waitingFor($record)['full'] ?? null)
                    ->placeholder('—'),
                TextColumn::make('assets')
                    ->label('Assets')
                    ->badge()
                    ->state(fn (CandidateJoining $record): ?AssetRequestStatus => $record->assetRequest?->status)
                    ->formatStateUsing(fn (AssetRequestStatus $state): string => $state->label())
                    ->color(fn (AssetRequestStatus $state): string => $state->color())
                    ->description(fn (CandidateJoining $record): ?string => $record->assetRequest !== null ? JoiningAssetRequestsTable::statusNote($record->assetRequest) : null)
                    ->placeholder('Not asked'),
                TextColumn::make('documents_status')
                    ->label('Documents')
                    ->badge()
                    ->formatStateUsing(fn (DocumentStatus $state) => $state->label())
                    ->color(fn (DocumentStatus $state) => $state->color())
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['candidateApplication.candidate.onboardingDetail', 'humiqHandover', 'assetRequest']))
            ->filters([
                SelectFilter::make('status')
                    ->options(collect(JoiningStatus::cases())->mapWithKeys(fn (JoiningStatus $s) => [$s->value => $s->label()])),
                SelectFilter::make('documentation')
                    ->options(collect(DocumentationStatus::cases())->mapWithKeys(fn (DocumentationStatus $s) => [$s->value => $s->label()]))
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null) ? $query->whereDocumentation(DocumentationStatus::from($data['value'])) : $query),
                Filter::make('expected_doj')
                    ->schema([
                        Select::make('range')
                            ->options([
                                'today' => "Today's Joining",
                                'tomorrow' => "Tomorrow's Joining",
                                'next_7_days' => 'Next 7 Days',
                                'this_month' => 'This Month',
                            ]),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return match ($data['range'] ?? null) {
                            'today' => $query->whereDate('expected_doj', MetricPeriod::now()->toDateString()),
                            'tomorrow' => $query->whereDate('expected_doj', MetricPeriod::now()->addDay()->toDateString()),
                            'next_7_days' => $query->whereDate('expected_doj', '>=', MetricPeriod::now()->toDateString())->whereDate('expected_doj', '<=', MetricPeriod::now()->addDays(7)->toDateString()),
                            'this_month' => $query->whereDate('expected_doj', '>=', MetricPeriod::now()->startOfMonth()->toDateString())->whereDate('expected_doj', '<=', MetricPeriod::now()->endOfMonth()->toDateString()),
                            default => $query,
                        };
                    }),
                Filter::make('humiq_sent_back')
                    ->label('HumIQ needs a correction')
                    ->toggle()
                    ->visible(fn (): bool => HumiqConnectionService::current() !== null)
                    ->query(fn (Builder $query): Builder => $query->whereIn('candidate_application_id', app(HumiqCorrections::class)->applicationsSentBack())),
            ])
            ->recordActions([
                self::onboardingDetailsAction(),
                RequestPreboardingAction::make(),
                self::confirmAction(),
                JoinerAssetActions::askAction(),
                self::markJoinedAction(),
                HandOverToHumiqAction::make(),
                AskForHandOverAction::make(),
                SendSignedLetterAction::make(),
                SendLateDocumentsAction::make(),
                self::markDocumentsCompletedAction(),
                self::markOnboardingCompletedAction(),
                self::otherActions(),
            ])
            ->toolbarActions([
                ExportAction::make()
                    ->exporter(CandidateJoiningExporter::class)
                    ->visible(fn (): bool => (bool) auth()->user()?->can('reports.export')),
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->emptyStateHeading('No joinings tracked')
            ->emptyStateDescription('Joining records are created automatically once an offer is accepted.')
            ->emptyStateIcon('heroicon-o-user-plus');
    }

    /**
     * Everything HR needs before the hand-over, on one page.
     */
    public static function onboardingDetailsAction(): Action
    {
        return Action::make('onboardingDetails')
            ->label('Onboarding details')
            ->icon('heroicon-o-clipboard-document-list')
            ->color('gray')
            ->visible(fn (CandidateJoining $record): bool => (bool) auth()->user()?->can('update', $record))
            ->url(fn (CandidateJoining $record): string => CandidateJoiningResource::getUrl('onboarding', ['record' => $record]));
    }

    /**
     * What is done seldom, or ends the joining: behind one button, so that the next step stands out.
     */
    public static function otherActions(): ActionGroup
    {
        return ActionGroup::make([
            JoinerAssetActions::changeAction(),
            self::convertToEmployeeAction(),
            RaiseSeparationAction::make(),
            EditAction::make(),
            self::markNoShowAction(),
            self::markDropoutAction(),
        ])->label('More')->icon('heroicon-m-ellipsis-horizontal');
    }

    /**
     * The one thing that comes next for this person, in a few words.
     */
    private static function nextStep(CandidateJoining $record): string
    {
        $step = app(JoiningSteps::class)->nextFor($record);

        return $step === null ? 'All done' : $step->heading();
    }

    /**
     * What is still to come from the candidate, and whether they sent files that nobody has sorted yet: counted for the
     * list, and by name for whoever points at it.
     *
     * @return array{short: string, full: string}|null
     */
    private static function waitingFor(CandidateJoining $record): ?array
    {
        $candidate = $record->candidateApplication?->candidate;

        if ($candidate === null || $record->documentationStatus() !== DocumentationStatus::Waiting) {
            return null;
        }

        $onboarding = app(CandidateOnboardingService::class);
        $toSort = $onboarding->filesToSort($record);
        $missing = $onboarding->missing($candidate, $onboarding->requiredSections());
        $parts = array_map(fn (string $section): string => OnboardingSections::labels()[$section], array_keys(Arr::except($missing, [OnboardingSections::DOCUMENTS])));
        $parts = [...$parts, ...($missing[OnboardingSections::DOCUMENTS] ?? [])];

        if ($toSort === 0 && $parts === []) {
            return null;
        }

        $files = $toSort > 0 ? $toSort.' '.($toSort === 1 ? 'file' : 'files').' to sort' : null;

        return [
            'short' => implode(', ', array_filter([$files, $parts !== [] ? count($parts).' missing' : null])),
            'full' => implode('. ', array_filter([$files, $parts !== [] ? 'Missing: '.implode(', ', $parts) : null])),
        ];
    }

    public static function confirmAction(): Action
    {
        return Action::make('confirmJoining')
            ->label('Confirm')
            ->color('info')
            ->icon('heroicon-o-check')
            ->visible(fn (CandidateJoining $record): bool => app(JoiningSteps::class)->isReadyToConfirm($record))
            ->action(fn (CandidateJoining $record) => self::perform(
                fn (CandidateJoiningService $service) => $service->confirm($record, auth()->user()?->employee),
                'Joining confirmed',
            ));
    }

    public static function markJoinedAction(): Action
    {
        return Action::make('markJoined')
            ->label('Mark Joined')
            ->color('success')
            ->icon('heroicon-o-check-circle')
            // Owner, 2026-12-28: only once it is its turn. Until then the list and the joining's page say what comes first.
            ->visible(fn (CandidateJoining $record): bool => self::mayBeMarkedJoined($record))
            ->requiresConfirmation()
            // Owner, 2026-12-23: while the asset team has not said the assets are ready, the person joins only when
            // someone who may let a candidate go ahead gives the reason.
            ->modalDescription(fn (CandidateJoining $record): ?string => self::assetHold($record))
            ->schema(fn (CandidateJoining $record): array => [
                // Owner, 2026-12-26: somebody who joined earlier than expected, or is marked a day late, keeps the real date.
                DatePicker::make('joined_on')
                    ->label('Joined on')
                    ->helperText('The day the person really joined. It cannot be changed afterwards.')
                    ->default(fn (): string => MetricPeriod::now()->toDateString())
                    ->required()
                    ->minDate(fn (): ?string => self::earliestJoiningDate($record))
                    ->maxDate(fn (): string => MetricPeriod::now()->toDateString())
                    ->validationMessages([
                        'after_or_equal' => 'The person cannot have joined before the date of the offer.',
                        'before_or_equal' => 'The person cannot have joined on a day still to come.',
                    ]),
                ...(self::mayJoinWithoutAssets($record) ? [
                    Textarea::make('assets_go_ahead')
                        ->label('Why should the person join before the assets are ready?')
                        ->helperText('Kept on the asset request with your name, and told to the asset team.')
                        ->required()
                        ->maxLength(500)
                        ->rows(2),
                ] : []),
            ])
            ->action(fn (CandidateJoining $record, array $data) => self::perform(
                fn (CandidateJoiningService $service) => $service->markJoined(
                    $record,
                    isset($data['joined_on']) ? Carbon::parse($data['joined_on']) : null,
                    auth()->user()?->employee,
                    assetsGoAheadBy: filled($data['assets_go_ahead'] ?? null) ? auth()->user() : null,
                    assetsGoAheadReason: $data['assets_go_ahead'] ?? null,
                ),
                'Candidate marked as joined',
                $record->awaitsHumiq(...),
            ));
    }

    /**
     * The date of the offer, and today where that is still to come.
     */
    private static function earliestJoiningDate(CandidateJoining $record): ?string
    {
        $offeredOn = $record->offer?->offer_date?->toDateString();

        return $offeredOn === null ? null : min($offeredOn, MetricPeriod::now()->toDateString());
    }

    /**
     * What Mark Joined says while the assets hold the joining, or null when nothing does.
     */
    private static function assetHold(CandidateJoining $record): ?string
    {
        $hold = JoiningAssetService::holdReason($record->assetRequest);

        if ($hold === null) {
            return null;
        }

        return $hold.' You may still let the person join, with a reason.';
    }

    /**
     * Every step before it is done, and the assets are ready or this person may let somebody join without them.
     */
    private static function mayBeMarkedJoined(CandidateJoining $record): bool
    {
        return $record->isToCome()
            && ($record->assetRequest?->holdsJoining() !== true || self::mayJoinWithoutAssets($record))
            && app(JoiningSteps::class)->beforeJoining($record) === [];
    }

    private static function mayJoinWithoutAssets(CandidateJoining $record): bool
    {
        $user = auth()->user();

        return $user instanceof User && $record->assetRequest?->holdsJoining() === true && JoiningAssetService::mayLetJoinWithout($user, $record);
    }

    public static function markNoShowAction(): Action
    {
        return Action::make('markNoShow')
            ->label('No Show')
            ->color('danger')
            ->icon('heroicon-o-x-circle')
            ->visible(fn (CandidateJoining $record) => in_array($record->status, [JoiningStatus::Expected, JoiningStatus::Confirmed], true))
            ->schema([
                Select::make('reason_id')
                    ->label('Reason')
                    ->options(fn (): array => RecruitmentRejectionReason::groupedActiveOptions())
                    ->required()
                    ->searchable(),
            ])
            ->action(fn (CandidateJoining $record, array $data) => self::perform(
                fn (CandidateJoiningService $service) => $service->markNoShow(
                    $record,
                    RecruitmentRejectionReason::query()->findOrFail($data['reason_id']),
                    auth()->user()?->employee,
                ),
                'Marked as no-show',
            ));
    }

    public static function markDropoutAction(): Action
    {
        return Action::make('markDropout')
            ->label('Dropout')
            ->color('danger')
            ->icon('heroicon-o-arrow-uturn-left')
            ->visible(fn (CandidateJoining $record) => in_array($record->status, [JoiningStatus::Expected, JoiningStatus::Confirmed], true))
            ->schema([
                Select::make('reason_id')
                    ->label('Reason')
                    ->options(fn (): array => RecruitmentRejectionReason::groupedActiveOptions())
                    ->required()
                    ->searchable(),
            ])
            ->action(fn (CandidateJoining $record, array $data) => self::perform(
                fn (CandidateJoiningService $service) => $service->markDropout(
                    $record,
                    RecruitmentRejectionReason::query()->findOrFail($data['reason_id']),
                    auth()->user()?->employee,
                ),
                'Marked as dropout',
            ));
    }

    public static function markDocumentsCompletedAction(): Action
    {
        return Action::make('markDocumentsCompleted')
            ->label('Mark Documents Completed')
            ->color('success')
            ->icon('heroicon-o-document-check')
            ->visible(fn (CandidateJoining $record): bool => $record->status === JoiningStatus::Joined
                && app(JoiningSteps::class)->nextFor($record) === JoiningStep::CompleteDocuments)
            ->requiresConfirmation()
            ->action(fn (CandidateJoining $record) => self::perform(
                fn (CandidateJoiningService $service) => $service->markDocumentsCompleted($record, auth()->user()?->employee),
                'Documents marked as completed',
            ));
    }

    public static function markOnboardingCompletedAction(): Action
    {
        return Action::make('markOnboardingCompleted')
            ->label('Mark Onboarding Completed')
            ->color('success')
            ->icon('heroicon-o-academic-cap')
            ->visible(fn (CandidateJoining $record): bool => $record->status === JoiningStatus::Joined
                && app(JoiningSteps::class)->nextFor($record) === JoiningStep::CompleteOnboarding)
            ->requiresConfirmation()
            ->action(fn (CandidateJoining $record) => self::perform(
                fn (CandidateJoiningService $service) => $service->markOnboardingCompleted($record, auth()->user()?->employee),
                'Onboarding marked as completed',
            ));
    }

    public static function convertToEmployeeAction(): Action
    {
        return Action::make('convertToEmployee')
            ->label('Convert to Employee')
            ->color('success')
            ->icon('heroicon-o-user-plus')
            ->visible(fn (CandidateJoining $record) => $record->status === JoiningStatus::Joined
                // Phase 8.4: a separated former employee is rehired through the same action.
                && in_array($record->candidateApplication->candidate->employee?->status, [null, EmployeeStatus::Separated], true)
                // The employee code comes from HumIQ, once its HR marked the person as joined.
                && ($record->candidateApplication->candidate->employee !== null || $record->employeeCode() !== null || HumiqConnectionService::current() === null)
                // HumIQ keeps the employee record of everybody handed over (owner, 2026-12-28).
                && ! $record->isWithHumiq()
                && (bool) auth()->user()?->can('convert', $record))
            ->requiresConfirmation()
            ->modalDescription('Creates the employee record and their login (base role, set-password email), places them under the chosen manager and closes their candidate portal login.')
            // Phase 8.4: the new employee's manager is part of the conversion (hierarchy scope).
            ->schema([
                Select::make('manager_id')
                    ->label('Reports to')
                    ->options(fn (): array => self::assignableManagers())
                    ->default(fn (CandidateJoining $record): ?int => $record->candidateApplication->requisition?->reporting_manager_id
                        ?? $record->candidateApplication->requisition?->hiring_manager_id
                        ?? $record->candidateApplication->requisition?->manager_id)
                    ->searchable()
                    ->required(),
            ])
            ->action(function (CandidateJoining $record, array $data): void {
                try {
                    $employee = app(EmployeeConversionService::class)->convert($record, auth()->user(), (int) $data['manager_id']);
                } catch (DomainException $e) {
                    Notification::make()->title('Candidate could not be converted')->body($e->getMessage())->danger()->persistent()->send();

                    throw new Halt;
                }

                Notification::make()->title("Converted to employee {$employee->employee_code}")->success()->send();
            });
    }

    /**
     * Current employees inside the converter's hierarchy (EmployeeConversionService re-checks).
     *
     * @return array<int, string>
     */
    private static function assignableManagers(): array
    {
        $user = auth()->user();
        $visible = $user instanceof User ? app(HierarchyService::class)->visibleEmployeeIdsFor($user) : collect();

        return Employee::query()
            ->where('status', EmployeeStatus::Active->value)
            ->when($visible !== null, fn ($query) => $query->whereIn('id', $visible))
            ->orderBy('first_name')
            ->limit(500)
            ->get()
            ->mapWithKeys(fn (Employee $employee) => [$employee->id => $employee->fullName().' ('.$employee->employee_code.')'])
            ->all();
    }

    /**
     * CandidateJoiningService/StageTransitionService enforce the joining rules as DomainException —
     * surface them as a notification and halt instead of rendering a 500 over the panel.
     *
     * @param  callable(CandidateJoiningService): mixed  $callback
     * @param  (callable(): bool)|null  $handOverNext  whether the hand-over to HumIQ comes next
     */
    private static function perform(callable $callback, string $successTitle, ?callable $handOverNext = null): void
    {
        try {
            $callback(app(CandidateJoiningService::class));
        } catch (DomainException $e) {
            Notification::make()
                ->title('Joining could not be updated')
                ->body($e->getMessage())
                ->danger()
                ->persistent()
                ->send();

            throw new Halt;
        }

        Notification::make()
            ->title($successTitle)
            ->body($handOverNext !== null && $handOverNext() ? 'Next: hand them over to HumIQ.' : null)
            ->success()
            ->send();
    }
}
