<?php

namespace App\Filament\Resources\CandidateApplications\Tables;

use App\Enums\ApplicationStatus;
use App\Enums\CandidateStage;
use App\Enums\Priority;
use App\Filament\Exports\CandidateApplicationExporter;
use App\Filament\Resources\Employees\EmployeeResource;
use App\Filament\Resources\Offers\OfferResource;
use App\Filament\Resources\RecruitmentRequisitions\RecruitmentRequisitionResource;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\Offer;
use App\Models\RecruitmentRejectionReason;
use App\Models\RecruitmentRequisition;
use App\Models\RequisitionPipelineStage;
use App\Services\ApplicationAssignmentService;
use App\Services\OfferService;
use App\Services\StageTransitionService;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ExportAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;

class CandidateApplicationsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('application_code')
                    ->label('Application')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('candidate.full_name')
                    ->label('Candidate')
                    ->html()
                    ->formatStateUsing(fn ($record) => view('filament.tables.columns.person-name', [
                        'name' => $record->candidate->full_name,
                        'subtitle' => $record->candidate->mobile,
                    ]))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('requisition.code')
                    ->label('Requisition')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('recruiter.first_name')
                    ->label('Recruiter')
                    ->formatStateUsing(fn ($record) => $record->recruiter->fullName())
                    ->searchable(['first_name', 'last_name']),
                TextColumn::make('current_stage')
                    ->badge()
                    ->formatStateUsing(fn (CandidateStage $state) => $state->label())
                    ->color(fn (CandidateStage $state) => $state->color()),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (ApplicationStatus $state) => $state->label())
                    ->color(fn (ApplicationStatus $state) => $state->color()),
                TextColumn::make('priority')
                    ->badge()
                    ->formatStateUsing(fn (Priority $state) => $state->label())
                    ->color(fn (Priority $state) => $state->color()),
                TextColumn::make('next_followup_at')
                    ->label('Next Follow-up')
                    ->date()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('current_stage')
                    ->options(collect(CandidateStage::cases())->mapWithKeys(fn (CandidateStage $s) => [$s->value => $s->label()])),
                SelectFilter::make('status')
                    ->options(collect(ApplicationStatus::cases())->mapWithKeys(fn (ApplicationStatus $s) => [$s->value => $s->label()])),
                SelectFilter::make('requisition')
                    ->relationship('requisition', 'code'),
                SelectFilter::make('recruiter')
                    ->relationship('recruiter', 'first_name')
                    ->searchable(),
                TrashedFilter::make(),
            ])
            ->recordActions([
                ViewAction::make(),
                self::raiseOfferAction()
                    ->button()
                    ->size('sm'),
                self::advanceStageAction(),
                self::rejectAction(),
                self::dropoutAction(),
                self::holdAction(),
                self::reactivateAction(),
                self::moveToRequisitionAction(),
                self::reassignRecruiterAction(),
                EditAction::make(),
            ])
            ->toolbarActions([
                ExportAction::make()
                    ->exporter(CandidateApplicationExporter::class)
                    ->visible(fn (): bool => (bool) auth()->user()?->can('reports.export')),
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                    ForceDeleteBulkAction::make(),
                    RestoreBulkAction::make(),
                ]),
            ])
            ->emptyStateHeading('No applications found')
            ->emptyStateDescription('Try changing your filters, or add a new candidate to a requisition to create one.')
            ->emptyStateIcon('heroicon-o-queue-list');
    }

    /**
     * Opens the offer form with this application already selected, so an offer is raised from the
     * candidate being looked at rather than by picking an application code from memory. Offered only
     * where OfferService allows an offer (Selected, active, no other open offer — Phase 8.3).
     */
    public static function raiseOfferAction(): Action
    {
        return Action::make('raiseOffer')
            ->label('Raise Offer')
            ->color('success')
            ->icon('heroicon-o-document-plus')
            ->url(fn (CandidateApplication $record): string => OfferResource::getUrl('create', ['application' => $record->getKey()]))
            ->visible(fn (CandidateApplication $record): bool => app(OfferService::class)->canRaiseOffer($record)
                && (bool) auth()->user()?->can('create', Offer::class));
    }

    /**
     * "Move to next stage" — a wizard step, never a free choice (owner, 2026-12-18): the modal shows
     * the whole journey and offers only the next stage (or the next stages the current stage
     * explicitly lists); once saved, the stage after it unlocks. StageTransitionService enforces the
     * same rule for every caller. Users with pipeline.override may still override, with a reason,
     * audited.
     */
    public static function advanceStageAction(): Action
    {
        return Action::make('advanceStage')
            ->label('Move to next stage')
            ->icon('heroicon-o-arrow-right-circle')
            ->modalHeading(fn (CandidateApplication $record): string => 'Move '.($record->candidate?->full_name ?? 'candidate').' to the next stage')
            ->modalSubmitActionLabel('Save and move')
            ->modalWidth('2xl')
            ->visible(fn (CandidateApplication $record): bool => $record->status === ApplicationStatus::Active
                && (bool) auth()->user()?->can('transitionStage', $record))
            ->schema(fn (CandidateApplication $record): array => self::stageMoveFields($record))
            ->action(fn (CandidateApplication $record, array $data) => self::performStageMove($record, $data));
    }

    /**
     * The stepper and the next-step choice, for configured pipelines and the canonical stage list.
     *
     * @return array<int, Component>
     */
    public static function stageMoveFields(CandidateApplication $record): array
    {
        $journey = View::make('filament.components.stage-stepper')
            ->viewData(['steps' => self::stageJourney($record)]);

        if ($record->pipeline_stage_id !== null) {
            return [$journey, ...self::pipelineStageFields($record)];
        }

        $next = app(StageTransitionService::class)->nextCanonicalStage($record);

        return [
            $journey,
            Radio::make('stage')
                ->label('Next stage')
                ->options($next !== null ? [$next->value => $next->label()] : [])
                ->default($next?->value)
                ->required(),
            Textarea::make('remarks')
                ->placeholder('What happened at this step? (optional)')
                ->rows(2),
        ];
    }

    /**
     * @return array<int, Component>
     */
    public static function pipelineStageFields(CandidateApplication $record): array
    {
        $transitions = app(StageTransitionService::class);
        $canOverride = (bool) auth()->user()?->can('pipeline.override');
        $next = $transitions->allowedNextStages($record);

        return [
            Radio::make('pipeline_stage_id')
                ->label(fn (Get $get): string => $get('override') ? 'Move to (override)' : 'Next stage')
                ->options(fn (Get $get): array => ($get('override') ? $transitions->overridableStages($record) : $next)
                    ->mapWithKeys(fn (RequisitionPipelineStage $stage) => [$stage->id => $stage->name])
                    ->all())
                ->default($next->count() === 1 ? $next->first()->id : null)
                ->required(),
            Toggle::make('override')
                ->label('Override: skip to a later stage')
                ->helperText('Only for corrections. A reason is required and the override is audited.')
                ->visible($canOverride)
                ->live(),
            Textarea::make('remarks')
                ->placeholder(fn (Get $get): string => $get('override') ? 'Why must this candidate skip stages?' : 'What happened at this step? (optional)')
                ->rows(2)
                ->required(fn (Get $get): bool => (bool) $get('override')),
        ];
    }

    /**
     * Every stage of the application's journey with its state, for the stepper.
     *
     * @return list<array{label: string, state: string}>
     */
    public static function stageJourney(CandidateApplication $record): array
    {
        $transitions = app(StageTransitionService::class);

        if ($record->pipeline_stage_id !== null) {
            $nextIds = $transitions->allowedNextStages($record)->pluck('id')->all();
            $currentOrder = $record->pipelineStage?->sort_order;

            return RequisitionPipelineStage::query()
                ->where('requisition_id', $record->requisition_id)
                ->current()
                ->get()
                ->map(fn (RequisitionPipelineStage $stage): array => [
                    'label' => $stage->name,
                    'state' => match (true) {
                        $stage->id === $record->pipeline_stage_id => 'current',
                        in_array($stage->id, $nextIds, true) => 'next',
                        $currentOrder !== null && $stage->sort_order < $currentOrder => 'done',
                        default => 'upcoming',
                    },
                ])
                ->values()
                ->all();
        }

        $next = $transitions->nextCanonicalStage($record);

        return collect(CandidateStage::cases())
            ->map(fn (CandidateStage $stage): array => [
                'label' => $stage->label(),
                'state' => match (true) {
                    $stage === $record->current_stage => 'current',
                    $stage === $next => 'next',
                    $stage->order() < $record->current_stage->order() => 'done',
                    default => 'upcoming',
                },
            ])
            ->all();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function performStageMove(CandidateApplication $record, array $data): void
    {
        $actor = auth()->user()?->employee;
        $remarks = $data['remarks'] ?? null;

        if (filled($data['pipeline_stage_id'] ?? null)) {
            $target = RequisitionPipelineStage::query()->findOrFail($data['pipeline_stage_id']);

            self::performTransition(
                fn (StageTransitionService $service) => $service->moveToStage($record, $target, $actor, $remarks, (bool) ($data['override'] ?? false)),
                'Stage updated',
            );

            return;
        }

        self::performTransition(
            fn (StageTransitionService $service) => $service->advance($record, CandidateStage::from($data['stage']), $actor, $remarks),
            'Stage updated',
        );
    }

    /**
     * Phase 8.3: moving an application to another requisition is explicit and reasoned — the edit
     * form no longer changes the requisition (ApplicationAssignmentService enforces the rules).
     */
    public static function moveToRequisitionAction(): Action
    {
        return Action::make('moveToRequisition')
            ->label('Move to requisition')
            ->icon('heroicon-o-arrows-right-left')
            ->color('gray')
            ->visible(fn (CandidateApplication $record): bool => $record->status === ApplicationStatus::Active
                && (bool) auth()->user()?->can('move', $record))
            ->schema(fn (CandidateApplication $record): array => [
                Select::make('requisition_id')
                    ->label('Destination requisition')
                    ->options(fn (): array => RecruitmentRequisitionResource::applicationTargetQuery()
                        ->whereKeyNot($record->requisition_id)
                        ->orderBy('code')
                        ->pluck('code', 'id')
                        ->all())
                    ->searchable()
                    ->required(),
                Textarea::make('reason')->required()->rows(2)->maxLength(255),
            ])
            ->modalDescription('The application keeps its stage and history; open interviews, offers and a joining must be resolved first. The move is audited.')
            ->action(fn (CandidateApplication $record, array $data) => self::performAssignment(
                fn (ApplicationAssignmentService $service) => $service->moveToRequisition($record, RecruitmentRequisition::query()->findOrFail($data['requisition_id']), auth()->user(), $data['reason']),
                'Application moved',
            ));
    }

    public static function reassignRecruiterAction(): Action
    {
        return Action::make('reassignRecruiter')
            ->label('Reassign recruiter')
            ->icon('heroicon-o-user-group')
            ->color('gray')
            ->visible(fn (CandidateApplication $record): bool => (bool) auth()->user()?->can('reassign', $record))
            ->schema([
                Select::make('recruiter_id')
                    ->label('New recruiter')
                    ->options(fn (): array => EmployeeResource::getEloquentQuery()->orderBy('first_name')->get()->mapWithKeys(fn (Employee $employee) => [$employee->id => $employee->fullName()])->all())
                    ->searchable()
                    ->required(),
                Textarea::make('reason')->rows(2)->maxLength(255),
            ])
            ->action(fn (CandidateApplication $record, array $data) => self::performAssignment(
                fn (ApplicationAssignmentService $service) => $service->reassignRecruiter($record, Employee::query()->findOrFail($data['recruiter_id']), auth()->user(), $data['reason'] ?? null),
                'Recruiter reassigned',
            ));
    }

    public static function performAssignment(callable $change, string $successTitle): void
    {
        try {
            $change(app(ApplicationAssignmentService::class));
        } catch (DomainException $e) {
            Notification::make()->title('Application could not be updated')->body($e->getMessage())->danger()->persistent()->send();

            throw new Halt;
        }

        Notification::make()->title($successTitle)->success()->send();
    }

    public static function rejectAction(): Action
    {
        return Action::make('reject')
            ->label('Reject')
            ->color('danger')
            ->icon('heroicon-o-x-circle')
            ->visible(fn (CandidateApplication $record): bool => $record->status === ApplicationStatus::Active
                && (bool) auth()->user()?->can('update', $record))
            ->schema([
                self::reasonSelect('rejection_reason_id'),
                Textarea::make('remarks'),
            ])
            ->action(fn (CandidateApplication $record, array $data) => self::performTransition(
                fn (StageTransitionService $service) => $service->reject(
                    $record,
                    RecruitmentRejectionReason::query()->findOrFail($data['rejection_reason_id']),
                    auth()->user()?->employee,
                    $data['remarks'] ?? null,
                ),
                'Application rejected',
            ));
    }

    public static function dropoutAction(): Action
    {
        return Action::make('dropout')
            ->label('Dropout')
            ->color('danger')
            ->icon('heroicon-o-arrow-uturn-left')
            ->visible(fn (CandidateApplication $record): bool => $record->status === ApplicationStatus::Active
                && (bool) auth()->user()?->can('update', $record))
            ->schema([
                self::reasonSelect('dropout_reason_id'),
                Textarea::make('remarks'),
            ])
            ->action(fn (CandidateApplication $record, array $data) => self::performTransition(
                fn (StageTransitionService $service) => $service->dropout(
                    $record,
                    RecruitmentRejectionReason::query()->findOrFail($data['dropout_reason_id']),
                    auth()->user()?->employee,
                    $data['remarks'] ?? null,
                ),
                'Application marked as dropout',
            ));
    }

    public static function holdAction(): Action
    {
        return Action::make('hold')
            ->label('Put On Hold')
            ->color('warning')
            ->icon('heroicon-o-pause-circle')
            ->visible(fn (CandidateApplication $record): bool => $record->status === ApplicationStatus::Active
                && (bool) auth()->user()?->can('update', $record))
            ->schema([
                Textarea::make('remarks')
                    ->required(),
            ])
            ->action(fn (CandidateApplication $record, array $data) => self::performTransition(
                fn (StageTransitionService $service) => $service->hold(
                    $record,
                    auth()->user()?->employee,
                    $data['remarks'],
                ),
                'Application put on hold',
            ));
    }

    public static function reactivateAction(): Action
    {
        return Action::make('reactivate')
            ->label('Reactivate')
            ->color('gray')
            ->icon('heroicon-o-arrow-path')
            ->visible(fn (CandidateApplication $record): bool => $record->status !== ApplicationStatus::Active
                && (bool) auth()->user()?->can('update', $record))
            ->modalSubmitActionLabel('Reactivate')
            ->schema([
                Textarea::make('remarks'),
            ])
            ->action(fn (CandidateApplication $record, array $data) => self::performTransition(
                fn (StageTransitionService $service) => $service->reactivate(
                    $record,
                    auth()->user()?->employee,
                    $data['remarks'] ?? null,
                ),
                'Application reactivated',
            ));
    }

    /**
     * Rejection/dropout reason picker: only active reasons, grouped by RejectionCategory.
     * StageTransitionService re-checks that the chosen reason is still active.
     */
    public static function reasonSelect(string $name): Select
    {
        return Select::make($name)
            ->label('Reason')
            ->options(fn (): array => RecruitmentRejectionReason::groupedActiveOptions())
            ->required()
            ->searchable();
    }

    /**
     * StageTransitionService enforces the state machine for every write path, so its guards
     * arrive here as DomainException. Surface them as a notification and halt the action — an
     * uncaught one renders a 500 error page over the panel.
     *
     * @param  callable(StageTransitionService): mixed  $transition
     */
    public static function performTransition(callable $transition, string $successTitle): void
    {
        try {
            $transition(app(StageTransitionService::class));
        } catch (DomainException $e) {
            Notification::make()
                ->title('Application could not be updated')
                ->body($e->getMessage())
                ->danger()
                ->persistent()
                ->send();

            throw new Halt;
        }

        Notification::make()->title($successTitle)->success()->send();
    }
}
