<?php

namespace App\Filament\Resources\CandidateApplications\Tables;

use App\Enums\ApplicationStatus;
use App\Enums\CandidateStage;
use App\Enums\JoiningStep;
use App\Enums\OfferStatus;
use App\Enums\OpeningStep;
use App\Enums\Priority;
use App\Enums\SalaryApprovalStatus;
use App\Filament\Exports\CandidateApplicationExporter;
use App\Filament\Resources\CandidateApplications\Actions\ApplicationActions;
use App\Filament\Resources\CandidateJoinings\Actions\RequestPreboardingAction;
use App\Filament\Resources\CandidateJoinings\CandidateJoiningResource;
use App\Filament\Resources\CandidateJoinings\Tables\CandidateJoiningsTable;
use App\Filament\Resources\Employees\EmployeeResource;
use App\Filament\Resources\InformationSheets\Actions\FormBeforeInterview;
use App\Filament\Resources\Interviews\Tables\InterviewsTable;
use App\Filament\Resources\JoiningAssetRequests\Actions\JoinerAssetActions;
use App\Filament\Resources\Offers\OfferResource;
use App\Filament\Resources\Offers\Tables\OffersTable;
use App\Filament\Resources\RecruitmentRequisitions\RecruitmentRequisitionResource;
use App\Filament\Support\CandidateActions;
use App\Filament\Support\InterviewRatings;
use App\Filament\Support\OpeningPlaces;
use App\Models\CandidateApplication;
use App\Models\CandidateJoining;
use App\Models\CandidateStageHistory;
use App\Models\Employee;
use App\Models\Interview;
use App\Models\Offer;
use App\Models\RecruitmentRejectionReason;
use App\Models\RecruitmentRequisition;
use App\Models\RequisitionPipelineStage;
use App\Services\ApplicationAssignmentService;
use App\Services\JoiningSteps;
use App\Services\OfferService;
use App\Services\Openings\RequisitionOpenings;
use App\Services\SalaryApprovals\SalaryApprovals;
use App\Services\StageTransitionService;
use Closure;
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
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Support\Collection;

class CandidateApplicationsTable
{
    private const array DECLINED_STEP = ['label' => 'Offer Declined', 'state' => 'declined'];

    /**
     * The choice in the move dialog that asks for one more interview round; every other choice is a stage.
     */
    public const string EXTRA_ROUND = 'extra_round';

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
                // Same words as on the candidates list: the page this opens is where the application is worked on.
                ViewAction::make()
                    ->label('Take action')
                    ->icon('heroicon-o-arrow-top-right-on-square'),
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
     * explicitly lists); once saved, the stage after it unlocks. After an interview the recruiter
     * chooses: another round, the final round, or no further round (owner, 2026-12-19).
     * StageTransitionService enforces the same rule for every caller. Users with pipeline.override may still override, with a reason,
     * audited.
     */
    public static function advanceStageAction(): Action
    {
        return Action::make('advanceStage')
            ->label('Move to next stage')
            ->icon('heroicon-o-arrow-right-circle')
            ->modalHeading(fn (CandidateApplication $record): string => 'Move '.($record->candidate?->full_name ?? 'candidate').' to the next stage')
            ->modalSubmitActionLabel('Save and move')
            ->modalSubmitAction(fn (Action $action, CandidateApplication $record): Action|false => self::canSubmitStageMove($record) ? $action : false)
            ->modalWidth('2xl')
            ->visible(fn (CandidateApplication $record): bool => $record->status === ApplicationStatus::Active
                && (bool) auth()->user()?->can('transitionStage', $record)
                && ! app(StageTransitionService::class)->isFinishedWithJoining($record))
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
        $transitions = app(StageTransitionService::class);
        $needsForm = $transitions->informationFormBlocker($record) !== null;
        $blocker = $transitions->interviewFeedbackBlocker($record);
        $ratingBlocker = $transitions->nextStageRatingBlocker($record);
        $openingBlocker = $blocker === null && $ratingBlocker === null ? $transitions->openingBlocker($record) : null;
        $offerBlocker = $blocker === null && $ratingBlocker === null && $openingBlocker === null ? $transitions->offerStageBlocker($record) : null;
        $offer = $offerBlocker !== null ? $record->offers()->latest('id')->first() : null;
        $joiningStep = $blocker === null && $ratingBlocker === null && $openingBlocker === null && $offerBlocker === null ? $transitions->joiningStep($record) : null;
        $choices = self::nextChoices($record);
        $journey = View::make('filament.components.stage-stepper')->viewData([
            'steps' => self::stageJourney($record),
            'choose' => count($choices) > 1,
            'waitsFor' => match (true) {
                $needsForm => 'the candidate\'s information form is received',
                $blocker !== null => 'the interview feedback is submitted',
                $ratingBlocker !== null => 'the interview rating is high enough',
                $openingBlocker !== null => 'an opening is free',
                $offerBlocker !== null => match ($offer?->status) {
                    OfferStatus::Released => 'the candidate accepts the offer',
                    OfferStatus::Draft, OfferStatus::Initiated => app(SalaryApprovals::class)->blocker($offer) !== null ? 'the salary is approved' : 'the offer is released to the candidate',
                    default => 'the offer is raised',
                },
                $joiningStep !== null => $joiningStep->waitsFor(),
                default => null,
            },
        ]);

        // No override for this one, so there is nothing to choose.
        if ($needsForm) {
            return [$journey, FormBeforeInterview::notice($record)];
        }

        if ($blocker !== null) {
            return [
                $journey,
                self::interviewFeedbackNotice($record, $blocker),
                ...($ratingBlocker === null && self::canOverrideStageMove($record) ? self::pipelineStageFields($record, mustOverride: true) : []),
            ];
        }

        // Nor for this one: someone authorised allows it first, which the notice leads to.
        if ($ratingBlocker !== null) {
            return [$journey, InterviewRatings::notice($record, $ratingBlocker)];
        }

        // Nor for this one: somebody has to leave an opening, or a manager raises their number.
        if ($openingBlocker !== null) {
            return [$journey, OpeningPlaces::notice($record, $openingBlocker)];
        }

        // No override for this one either: the offer itself moves the candidate on.
        if ($offerBlocker !== null) {
            return [$journey, self::offerNotice($record, $offer, $offerBlocker)];
        }

        // Nor for this one: the joining moves the candidate on, one step after the other.
        if ($joiningStep !== null) {
            return [$journey, self::joiningNotice($record, $joiningStep)];
        }

        if ($record->pipeline_stage_id !== null) {
            return [$journey, ...self::pipelineStageFields($record)];
        }

        return [
            $journey,
            Radio::make('stage')
                ->label(self::choiceLabel($choices))
                ->options(array_column($choices, 'label', 'key'))
                ->descriptions(self::choiceDescriptions($choices))
                ->default(count($choices) === 1 ? $choices[0]['key'] : null)
                ->required(),
            Textarea::make('remarks')
                ->placeholder('What happened at this step? (optional)')
                ->rows(2),
        ];
    }

    /**
     * What can be chosen next, without the stages only the offer leads to. At an interview stage each
     * further round says so (`round`), as it is the recruiter's decision whether it is held.
     *
     * @return list<array{key: int|string, label: string, round: bool}>
     */
    private static function nextChoices(CandidateApplication $record): array
    {
        $transitions = app(StageTransitionService::class);
        $extraRound = $transitions->extraRoundOnOffer($record);

        $stages = $record->pipeline_stage_id !== null
            ? $transitions->allowedNextStages($record)->reject(fn (RequisitionPipelineStage $stage): bool => $transitions->waitsForOffer($record, $stage->milestone) || $transitions->waitsForJoining($record, $stage->milestone))->map(fn (RequisitionPipelineStage $stage): array => [
                'key' => $stage->id,
                'label' => $stage->name,
                'round' => $stage->isInterviewRound(),
            ])
            : $transitions->allowedNextCanonicalStages($record)->map(fn (CandidateStage $stage): array => [
                'key' => $stage->value,
                'label' => $stage->label(),
                'round' => $stage->isInterviewStage(),
            ]);

        return [
            ...($extraRound !== null ? [['key' => self::EXTRA_ROUND, 'label' => "Another interview round ({$extraRound->label()})", 'round' => true]] : []),
            ...$stages->values()->all(),
        ];
    }

    /**
     * @param  list<array{key: int|string, label: string, round: bool}>  $choices
     */
    private static function choiceLabel(array $choices): string
    {
        return count($choices) > 1 ? 'What comes next?' : 'Next stage';
    }

    /**
     * Says what each choice commits to, where further interview rounds are optional.
     *
     * @param  list<array{key: int|string, label: string, round: bool}>  $choices
     * @return array<int|string, string>
     */
    private static function choiceDescriptions(array $choices): array
    {
        if (count($choices) < 2 || ! in_array(true, array_column($choices, 'round'), true)) {
            return [];
        }

        return array_column(array_map(fn (array $choice): array => [
            'key' => $choice['key'],
            'description' => $choice['round']
                ? 'This round is needed. The candidate moves on only after it is held and its feedback is submitted.'
                : 'No further interview round is needed.',
        ], $choices), 'description', 'key');
    }

    /**
     * False when the move waits for the information form, a higher interview rating, a free opening, the offer, a step of the joining, or interview feedback
     * this person cannot override, so there is nothing to save.
     */
    public static function canSubmitStageMove(CandidateApplication $record): bool
    {
        $transitions = app(StageTransitionService::class);

        return $transitions->informationFormBlocker($record) === null
            && $transitions->nextStageRatingBlocker($record) === null
            && $transitions->openingBlocker($record) === null
            && $transitions->offerStageBlocker($record) === null
            && $transitions->joiningStep($record) === null
            && (self::canOverrideStageMove($record) || $transitions->interviewFeedbackBlocker($record) === null);
    }

    /**
     * Only a configured pipeline has an override.
     */
    private static function canOverrideStageMove(CandidateApplication $record): bool
    {
        return $record->pipeline_stage_id !== null && (bool) auth()->user()?->can('pipeline.override');
    }

    /**
     * Says what the move is waiting for and leads to what settles it: the feedback form for the interviewer, giving the
     * interview to somebody else for whoever manages it (nobody else may give the feedback), or scheduling the interview
     * when none has been held.
     */
    private static function interviewFeedbackNotice(CandidateApplication $record, string $blocker): Callout
    {
        $interview = app(StageTransitionService::class)->interviewAwaitingFeedback($record);

        $isTheirs = $interview !== null && InterviewsTable::canAddFeedback($interview);

        $settle = match (true) {
            $isTheirs => Action::make('giveInterviewFeedback')
                ->label('Add feedback')
                ->url(fn (): string => CandidateActions::url('interviewAddFeedback', InterviewsTable::addFeedbackAction(), $interview)),
            $interview !== null => Action::make('changeInterviewer')
                ->label('Change interviewer')
                ->url(fn (): string => CandidateActions::url('interviewReschedule', InterviewsTable::rescheduleAction(), $interview))
                ->visible(fn (): bool => (bool) auth()->user()?->can('update', $interview)),
            default => Action::make('scheduleMissingInterview')
                ->label('Schedule interview')
                ->url(fn (): string => CandidateActions::url('scheduleInterview', ApplicationActions::scheduleInterview(), $record))
                ->visible(fn (): bool => (bool) auth()->user()?->can('create', Interview::class)),
        };

        $waitingFor = $interview !== null && ! $isTheirs
            ? " Only the interviewer can give it: {$interview->interviewer?->fullName()}. They are reminded; if they cannot, give the interview to somebody else."
            : '';

        return Callout::make($isTheirs ? 'Your interview feedback is needed first' : 'Interview feedback is needed first')
            ->description($blocker.$waitingFor)
            ->warning()
            ->actions([$settle->button()->size('sm')]);
    }

    /**
     * Where the offer stands and the button that takes it further: raise it, release it, or send its link again.
     */
    private static function offerNotice(CandidateApplication $record, ?Offer $offer, string $blocker): Callout
    {
        $user = auth()->user();

        if ($offer?->termsAreEditable() && ($offer->latestSalaryApproval() !== null || app(SalaryApprovals::class)->areNeeded())) {
            return self::salaryApprovalNotice($offer);
        }

        [$heading, $description] = match ($offer?->status) {
            OfferStatus::Released => ['Waiting for the candidate\'s answer', "Offer {$offer->offer_code} was released to the candidate".($offer->offer_expiry !== null ? " and is open until {$offer->offer_expiry->format('d M Y')}" : '').'. '
                .(filled($record->candidate?->email) ? "The link to accept or decline goes to {$record->candidate->email}." : 'The candidate has no email address, so no link was sent: add it to their record, then send the link.')
                .' This changes to Offer Accepted or Offer Declined by itself.'],
            OfferStatus::Initiated => ['Release the offer', "Offer {$offer->offer_code} is initiated. Releasing it emails the candidate a link to accept or decline it."],
            default => [$record->current_stage->order() < CandidateStage::Selected->order() ? 'Select the candidate first' : 'Raise the offer', app(RequisitionOpenings::class)->blocker($record, OpeningStep::Offered) ?? $blocker],
        };

        $settle = match ($offer?->status) {
            OfferStatus::Released => Action::make('sendTheOfferLink')
                ->label('Send link again')
                ->url(fn (): string => CandidateActions::url('offerSendOfferLink', OffersTable::sendOfferLinkAction(), $offer))
                ->visible(fn (): bool => (bool) $user?->can('update', $offer)),
            OfferStatus::Initiated => Action::make('releaseTheOffer')
                ->label('Release offer')
                ->url(fn (): string => CandidateActions::url('offerReleaseOffer', OffersTable::releaseAction(), $offer))
                ->visible(fn (): bool => (bool) $user?->can('view', $offer) && (bool) $user?->can('release', $offer)),
            OfferStatus::Draft => Action::make('openTheOffer')
                ->label('Open offer')
                ->url(fn (): string => OfferResource::getUrl('edit', ['record' => $offer]))
                ->visible(fn (): bool => (bool) $user?->can('update', $offer)),
            default => Action::make('raiseTheOffer')
                ->label('Raise offer')
                ->url(fn (): string => OfferResource::getUrl('create', ['application' => $record->getKey()]))
                ->visible(fn (): bool => app(OfferService::class)->canRaiseOffer($record) && (bool) $user?->can('create', Offer::class)),
        };

        return Callout::make($heading)
            ->description($description)
            ->info()
            ->actions([$settle->button()->size('sm')]);
    }

    /**
     * The step of the joining that comes next, and the button that takes it (owner, 2026-12-26).
     */
    private static function joiningNotice(CandidateApplication $record, JoiningStep $step): Callout
    {
        $joining = $record->joining()->first();
        $onboarding = ['joiningOnboardingDetails', CandidateJoiningsTable::onboardingDetailsAction(), 'Open onboarding details'];

        $target = match ($step) {
            JoiningStep::SendLink => ['joiningRequestPreboarding', RequestPreboardingAction::make(), 'Send preboarding link'],
            JoiningStep::Confirm => ['joiningConfirmJoining', CandidateJoiningsTable::confirmAction(), 'Confirm joining'],
            JoiningStep::AskAssets => ['joiningAskForAssets', JoinerAssetActions::askAction(), 'Ask for assets'],
            JoiningStep::Collect, JoiningStep::Verify => $onboarding,
            JoiningStep::Join => ['joiningMarkJoined', CandidateJoiningsTable::markJoinedAction(), 'Mark Joined'],
            JoiningStep::CompleteDocuments => ['joiningMarkDocumentsCompleted', CandidateJoiningsTable::markDocumentsCompletedAction(), 'Mark documents completed'],
            JoiningStep::CompleteOnboarding => ['joiningMarkOnboardingCompleted', CandidateJoiningsTable::markOnboardingCompletedAction(), 'Mark onboarding completed'],
            default => null,
        };

        $settle = match (true) {
            $step === JoiningStep::AddRecord => Action::make('addTheJoining')
                ->label('Add joining record')
                ->url(fn (): string => CandidateJoiningResource::getUrl('create'))
                ->visible(fn (): bool => (bool) auth()->user()?->can('create', CandidateJoining::class)),
            // Its page has the hand-over, or the request to somebody who may do it.
            in_array($step, [JoiningStep::HandOver, JoiningStep::WaitForAssets], true) => Action::make('openTheJoining')
                ->label('Open the joining')
                ->url(fn (): string => CandidateJoiningResource::getUrl('view', ['record' => $joining]))
                ->visible(fn (): bool => (bool) auth()->user()?->can('view', $joining)),
            $target !== null => Action::make('takeTheJoiningStep')
                ->label($target[2])
                ->url(fn (): string => CandidateActions::url($target[0], $target[1]->record($joining), $joining))
                ->visible(fn (): bool => (bool) auth()->user()?->can('update', $joining)),
            default => null,
        };

        return Callout::make($step->heading())
            ->description(app(JoiningSteps::class)->describe($record, $step))
            ->info()
            ->actions($settle !== null ? [$settle->button()->size('sm')] : []);
    }

    /**
     * The salary goes through the approvers before the offer goes to the candidate: where it is, and what comes next.
     */
    private static function salaryApprovalNotice(Offer $offer): Callout
    {
        $user = auth()->user();
        $status = $offer->latestSalaryApproval()?->status;
        $isWaiting = $status === SalaryApprovalStatus::Pending;

        return Callout::make(match ($status) {
            SalaryApprovalStatus::Pending => 'Waiting for the approval of the salary',
            SalaryApprovalStatus::Approved => 'The salary is approved',
            default => 'Send the salary for approval',
        })
            ->description($status === SalaryApprovalStatus::Approved
                ? "Release offer {$offer->offer_code}: the candidate gets an email with a link to accept or decline it."
                : (string) app(SalaryApprovals::class)->blocker($offer))
            ->info()
            ->actions([
                ($status === SalaryApprovalStatus::Approved
                    ? Action::make('releaseTheOffer')
                        ->label('Release offer')
                        ->url(fn (): string => CandidateActions::url('offerReleaseOffer', OffersTable::releaseAction(), $offer))
                        ->visible(fn (): bool => (bool) $user?->can('view', $offer) && (bool) $user?->can('release', $offer))
                    : Action::make('openTheOffer')
                        ->label($isWaiting ? 'Open offer' : 'Open offer to send it')
                        ->url(fn (): string => OfferResource::getUrl('edit', ['record' => $offer]))
                        ->visible(fn (): bool => (bool) $user?->can('update', $offer)))->button()->size('sm'),
            ]);
    }

    /**
     * @param  bool  $mustOverride  the normal move is not possible yet, so only an override can be saved
     * @return array<int, Component>
     */
    public static function pipelineStageFields(CandidateApplication $record, bool $mustOverride = false): array
    {
        $transitions = app(StageTransitionService::class);
        $canOverride = self::canOverrideStageMove($record);
        $choices = self::nextChoices($record);

        return [
            Radio::make('pipeline_stage_id')
                ->label(fn (Get $get): string => $get('override') ? 'Move to (override)' : self::choiceLabel($choices))
                ->options(fn (Get $get): array => $get('override')
                    ? $transitions->overridableStages($record)->pluck('name', 'id')->all()
                    : array_column($choices, 'label', 'key'))
                ->descriptions(fn (Get $get): array => $get('override') ? [] : self::choiceDescriptions($choices))
                ->default(count($choices) === 1 ? $choices[0]['key'] : null)
                ->visible(fn (Get $get): bool => ! $mustOverride || $get('override'))
                ->required(),
            Toggle::make('override')
                ->label('Override: skip to a later stage')
                ->helperText('Only for corrections. A reason is required and the override is audited.')
                ->visible($canOverride)
                ->accepted($mustOverride)
                ->validationMessages(['accepted' => 'Submit the interview feedback first, or turn on the override and give a reason.'])
                ->live(),
            Textarea::make('remarks')
                ->placeholder(fn (Get $get): string => $get('override') ? 'Why must this candidate skip stages?' : 'What happened at this step? (optional)')
                ->rows(2)
                ->visible(fn (Get $get): bool => ! $mustOverride || $get('override'))
                ->required(fn (Get $get): bool => (bool) $get('override')),
        ];
    }

    /**
     * Every stage of the application's journey with its state, for the stepper. Where the candidate declined the offer
     * and the application closed, Offer Accepted reads Offer Declined.
     *
     * @return list<array{label: string, state: string}>
     */
    public static function stageJourney(CandidateApplication $record): array
    {
        $transitions = app(StageTransitionService::class);
        $declined = self::declinedOffer($record);

        if ($record->pipeline_stage_id !== null) {
            $nextIds = $transitions->allowedNextStages($record)->pluck('id')->all();
            $currentOrder = $record->pipelineStage?->sort_order;
            $entered = self::enteredStages($record);

            return RequisitionPipelineStage::query()
                ->where('requisition_id', $record->requisition_id)
                ->current()
                ->get()
                ->map(fn (RequisitionPipelineStage $stage): array => $declined && $stage->milestone === CandidateStage::OfferAccepted ? self::DECLINED_STEP : [
                    'label' => $stage->name,
                    'state' => match (true) {
                        $stage->id === $record->pipeline_stage_id => 'current',
                        in_array($stage->id, $nextIds, true) => 'next',
                        $currentOrder !== null && $stage->sort_order < $currentOrder => $stage->isInterviewRound()
                            && self::wasLeftOut($entered, $stage->milestone, $stage->code) ? 'skipped' : 'done',
                        default => 'upcoming',
                    },
                ])
                ->values()
                ->all();
        }

        $next = $transitions->allowedNextCanonicalStages($record);
        $entered = self::enteredStages($record);

        return collect(CandidateStage::cases())
            ->map(fn (CandidateStage $stage): array => $declined && $stage === CandidateStage::OfferAccepted ? self::DECLINED_STEP : [
                'label' => $stage->label(),
                'state' => match (true) {
                    $stage === $record->current_stage => 'current',
                    $next->contains($stage) => 'next',
                    $stage->order() < $record->current_stage->order() => self::wasLeftOut($entered, $stage) ? 'skipped' : 'done',
                    default => 'upcoming',
                },
            ])
            ->all();
    }

    private static function declinedOffer(CandidateApplication $record): bool
    {
        return $record->status !== ApplicationStatus::Active
            && $record->current_stage->order() < CandidateStage::OfferAccepted->order()
            && $record->offers()->latest('id')->first()?->status === OfferStatus::Rejected;
    }

    /**
     * The stages the application was moved into, once it is past the first interview round; until
     * then no round can have been left out.
     *
     * @return Collection<int, CandidateStageHistory>
     */
    private static function enteredStages(CandidateApplication $record): Collection
    {
        return $record->current_stage->order() > CandidateStage::Interview1->order()
            ? $record->stageHistory()->pipelineStageEntries()->with('newPipelineStage:id,code')->get()->toBase()
            : collect();
    }

    /**
     * Whether the candidate was taken past this interview round without entering it. An application
     * that has no recorded moves (e.g. imported at a later stage) says nothing about its rounds.
     *
     * @param  Collection<int, CandidateStageHistory>  $entered
     */
    private static function wasLeftOut(Collection $entered, CandidateStage $milestone, ?string $pipelineStageCode = null): bool
    {
        return $entered->isNotEmpty()
            && in_array($milestone, [CandidateStage::Interview2, CandidateStage::FinalInterview], true)
            && ! $entered->contains(fn (CandidateStageHistory $entry): bool => $pipelineStageCode !== null && $entry->newPipelineStage !== null
                ? $entry->newPipelineStage->code === $pipelineStageCode
                : $entry->new_stage === $milestone);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function performStageMove(CandidateApplication $record, array $data): void
    {
        $actor = auth()->user()?->employee;
        $remarks = $data['remarks'] ?? null;
        $choice = $data['pipeline_stage_id'] ?? $data['stage'] ?? null;
        // A round that was just chosen still has to be scheduled: say so at once.
        $whatIsNeeded = fn (): ?string => app(StageTransitionService::class)->interviewFeedbackBlocker($record);

        if ($choice === self::EXTRA_ROUND) {
            self::performTransition(
                fn (StageTransitionService $service) => $service->addInterviewRound($record, $actor, $remarks),
                'Interview round added',
                $whatIsNeeded,
            );

            return;
        }

        if (filled($data['pipeline_stage_id'] ?? null)) {
            $target = RequisitionPipelineStage::query()->findOrFail($data['pipeline_stage_id']);

            self::performTransition(
                fn (StageTransitionService $service) => $service->moveToStage($record, $target, $actor, $remarks, (bool) ($data['override'] ?? false)),
                'Stage updated',
                $whatIsNeeded,
            );

            return;
        }

        self::performTransition(
            function (StageTransitionService $service) use ($record, $data, $actor, $remarks): void {
                // The dialog offers no stage while the form or feedback is missing, which can happen after it was opened.
                if (($blocker = $service->informationFormBlocker($record) ?? $service->interviewFeedbackBlocker($record)) !== null) {
                    throw new DomainException($blocker);
                }

                $service->advance($record, CandidateStage::from($data['stage']), $actor, $remarks);
            },
            'Stage updated',
            $whatIsNeeded,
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
     * @param  (Closure(): ?string)|null  $successBody  asked once the change is saved
     */
    public static function performTransition(callable $transition, string $successTitle, ?Closure $successBody = null): void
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

        Notification::make()->title($successTitle)->body($successBody !== null ? $successBody() : null)->success()->send();
    }
}
