<?php

namespace App\Filament\Resources\Offers\Tables;

use App\Enums\EmploymentType;
use App\Enums\OfferLetterTemplateFormat;
use App\Enums\OfferRevisionStatus;
use App\Enums\OfferStatus;
use App\Enums\SalaryApprovalStatus;
use App\Filament\Concerns\GuardsDomainExceptions;
use App\Filament\Exports\OfferExporter;
use App\Filament\Resources\Offers\Actions\SalaryApprovalActions;
use App\Filament\Resources\Offers\Schemas\OfferCompensationFields;
use App\Filament\Resources\Offers\Schemas\OfferLetterSelect;
use App\Filament\Resources\Offers\Schemas\OfferSalaryFields;
use App\Filament\Support\LetterDetailFields;
use App\Filament\Support\SalaryBreakupPanel;
use App\Models\AuditLog;
use App\Models\ConsultantCategory;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Location;
use App\Models\Offer;
use App\Models\OfferAcceptance;
use App\Models\OfferLetterTemplate;
use App\Models\OfferRevision;
use App\Models\RecruitmentRejectionReason;
use App\Models\SigningAuthority;
use App\Services\InformationSheets\InformationSheetLinks;
use App\Services\Metrics\MetricPeriod;
use App\Services\OfferCompensation;
use App\Services\OfferLetterDetails;
use App\Services\OfferLetterIssuanceService;
use App\Services\OfferLetterRenderer;
use App\Services\OfferResponseService;
use App\Services\OfferService;
use App\Services\Salary\OfferSalary;
use App\Services\Salary\SalaryBreakup;
use App\Services\SalaryApprovals\SalaryApprovals;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ExportAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class OffersTable
{
    use GuardsDomainExceptions;

    /**
     * The letter can be tailored until the offer is released; after that it changes only through a
     * revision (Phase 8.3).
     */
    private const LETTER_EDITABLE_STATUSES = [
        OfferStatus::Draft,
        OfferStatus::Initiated,
    ];

    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('offer_code')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('candidateApplication.candidate.full_name')
                    ->label('Candidate')
                    ->html()
                    ->formatStateUsing(fn ($record) => view('filament.tables.columns.person-name', [
                        'name' => $record->candidateApplication->candidate->full_name,
                        'subtitle' => $record->designation?->name,
                    ]))
                    ->searchable(),
                TextColumn::make('offered_ctc')
                    ->label('CTC per year')
                    ->visible(fn (): bool => (bool) auth()->user()?->can('compensation.view'))
                    ->money()
                    ->sortable(),
                TextColumn::make('offer_date')
                    ->date()
                    ->sortable(),
                TextColumn::make('offer_expiry')
                    ->label('Valid Until')
                    ->date()
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('expected_joining_date')
                    ->date(),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (OfferStatus $state) => $state->label())
                    ->color(fn (OfferStatus $state) => $state->color()),
                TextColumn::make('salary_approval')
                    ->label('Salary approval')
                    ->visible(fn (): bool => app(SalaryApprovals::class)->areNeeded())
                    ->state(fn (Offer $record): ?SalaryApprovalStatus => $record->latestSalaryApproval()?->status)
                    ->badge()
                    ->formatStateUsing(fn (SalaryApprovalStatus $state): string => $state->label())
                    ->color(fn (SalaryApprovalStatus $state): string => $state->color())
                    ->description(fn (Offer $record): ?string => ($step = $record->latestSalaryApproval()?->currentStep()) !== null ? "Level {$step->position}, {$step->name}" : null)
                    ->placeholder(fn (Offer $record): string => $record->termsAreEditable() ? 'Not sent yet' : '—'),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(collect(OfferStatus::cases())->mapWithKeys(fn (OfferStatus $s) => [$s->value => $s->label()])),
                Filter::make('ready_to_release')
                    ->label('Ready to release')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => app(SalaryApprovals::class)->readyToRelease($query)),
            ])
            ->recordActions([
                SalaryApprovalActions::send(),
                self::releaseAction(),
                self::sendOfferLinkAction(),
                self::copyOfferLinkAction(),
                self::changeStatusAction(),
                self::chooseOfferLetterAction(),
                self::customizeOfferLetterAction(),
                self::releaseRevisionAction(),
                self::requestRevisionAction(),
                self::downloadOfferLetterAction(),
                self::downloadSignedLetterAction(),
                self::makeSignedLetterAction(),
                SalaryApprovalActions::open(),
                SalaryApprovalActions::addProofs(),
                SalaryApprovalActions::takeBack(),
                EditAction::make()
                    ->hidden(fn (Offer $record): bool => $record->isLockedByApproval()),
            ])
            ->toolbarActions([
                ExportAction::make()
                    ->exporter(OfferExporter::class)
                    ->visible(fn (): bool => (bool) auth()->user()?->can('reports.export')),
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->emptyStateHeading('No offers yet')
            ->emptyStateDescription('Offers released to selected candidates will appear here.')
            ->emptyStateIcon('heroicon-o-document-text');
    }

    /**
     * Dedicated action for the higher-trust Released transition — only shown to users holding
     * `offers.release` (OfferPolicy::release), and, once the approvers agreed to the salary, to whoever manages the offer.
     * OfferService enforces the same rule server-side.
     */
    public static function releaseAction(): Action
    {
        return Action::make('releaseOffer')
            ->label('Release Offer')
            ->icon('heroicon-o-paper-airplane')
            ->color('warning')
            ->visible(fn (Offer $record): bool => app(SalaryApprovals::class)->letsRelease($record)
                && (bool) auth()->user()?->can('release', $record))
            ->requiresConfirmation()
            ->modalDescription(fn (Offer $record): string => (filled($record->candidateApplication->candidate->email)
                ? 'The candidate reads the offer through a private link, ticks that they agree to its terms and signs it there.'
                : 'The candidate has no email address, so no link can be sent. Add it to their record first.')
                .' From now on its terms change only through a revision.')
            ->modalWidth(Width::TwoExtraLarge)
            ->schema([
                ...self::whatGoesOut(),
                self::sendLinkChoice(),
                self::detailsChecked(),
                Textarea::make('remarks'),
            ])
            ->action(fn (Offer $record, array $data) => self::performStatusChange($record, OfferStatus::Released, $data));
    }

    /**
     * The link went out with the release; this sends it once more. The emailed link is never shown here, so that an
     * answer through it is the candidate's own (OfferResponseService); the one staff may have is copyOfferLinkAction().
     */
    public static function sendOfferLinkAction(): Action
    {
        return Action::make('sendOfferLink')
            ->label('Send offer link again')
            ->icon('heroicon-o-envelope')
            ->color('gray')
            ->visible(fn (Offer $record): bool => $record->status === OfferStatus::Released && (bool) auth()->user()?->can('update', $record))
            ->requiresConfirmation()
            ->modalHeading('Send the offer link again')
            ->modalDescription(fn (Offer $record): string => 'We email '.($record->candidateApplication->candidate->email ?: 'the candidate (no email address yet)').' the private link to read this offer and accept or decline it.')
            ->modalSubmitActionLabel('Send')
            ->action(function (Offer $record): void {
                self::guarded('Link not sent', fn () => app(OfferResponseService::class)->sendLink($record));

                Notification::make()->title('Offer link sent')->success()->send();
            });
    }

    /**
     * A link to send on by hand. The candidate can read the offer with it; before they answer, they are asked for a code
     * from their own email.
     */
    public static function copyOfferLinkAction(): Action
    {
        return Action::make('copyOfferLink')
            ->label('Copy offer link')
            ->icon('heroicon-o-link')
            ->color('gray')
            ->visible(fn (Offer $record): bool => $record->status === OfferStatus::Released && (bool) auth()->user()?->can('update', $record))
            ->modalHeading('Offer link for the candidate')
            ->modalDescription(fn (Offer $record): string => 'Send this link to the candidate only: whoever has it can read the offer. '.(app(OfferResponseService::class)->emailsCode($record)
                ? "Before the candidate accepts or declines, we email a code to {$record->candidateApplication->candidate->email}."
                : 'Email is not set up yet, so the page shows the code itself: whoever has the link can also accept or decline.'))
            ->fillForm(fn (Offer $record): array => ['link' => self::guarded('No link for this offer', fn (): string => app(OfferResponseService::class)->linkForStaff($record))])
            ->schema([
                TextInput::make('link')->label('Link')->readOnly()->dehydrated(false)->copyable(copyMessage: 'Link copied'),
            ])
            ->extraModalFooterActions([
                Action::make('whatsApp')
                    ->label('Share on WhatsApp')
                    ->icon('heroicon-m-chat-bubble-left-right')
                    ->url(fn (Offer $record): string => app(InformationSheetLinks::class)->whatsAppUrl(app(OfferResponseService::class)->message($record), $record->candidateApplication->candidate->mobile), shouldOpenInNewTab: true),
            ])
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }

    /**
     * The letter and the salary the candidate is about to get: the approved one, else worked out as the release itself does.
     *
     * @return array<int, Component>
     */
    private static function whatGoesOut(): array
    {
        $breakup = fn (Offer $record): ?SalaryBreakup => $record->latestSalaryApproval()?->status === SalaryApprovalStatus::Approved ? $record->breakup() : $record->shownBreakup(SalaryBreakup::fromArray(app(OfferSalary::class)->settle($record->only(OfferSalary::DEPENDS_ON), $record->candidateApplication, $record)['salary_breakup'] ?? null));

        $signedBy = fn (Offer $record): array => array_values(array_map(fn (SigningAuthority $person): string => $person->label(), array_filter(app(OfferLetterRenderer::class)->signatoriesOf($record))));

        return [
            TextEntry::make('letter')
                ->label('Offer letter')
                ->state(fn (Offer $record): string => app(OfferLetterRenderer::class)->letterName($record)),
            self::letterSaysEntry(),
            TextEntry::make('letter_blanks')
                ->label('Still blank in the letter')
                ->state(fn (Offer $record): string => implode(', ', app(OfferLetterDetails::class)->missing($record)))
                ->helperText(fn (Offer $record): string => ($record->isLockedByApproval() ? 'Use "Change approved salary", fill these in and send the salary for approval again.' : 'Open the offer and fill these in first.').' A letter with blanks is not sent.')
                ->color('danger')
                ->visible(fn (Offer $record): bool => app(OfferLetterDetails::class)->missing($record) !== []),
            TextEntry::make('letter_signed_by')
                ->label('Signed by')
                ->state($signedBy)
                ->listWithLineBreaks()
                ->helperText('The letter goes out with their signature.')
                ->visible(fn (Offer $record): bool => $signedBy($record) !== []),
            TextEntry::make('approved')
                ->label('Salary')
                ->state('Approved. It goes out exactly as approved.')
                ->visible(fn (Offer $record): bool => $record->latestSalaryApproval()?->status === SalaryApprovalStatus::Approved),
            SalaryBreakupPanel::make($breakup, 'This offer has no salary breakup.')
                ->visible(fn (): bool => (bool) auth()->user()?->can('compensation.view')),
        ];
    }

    /**
     * How the candidate gets the link to the offer: by email from RMS, or from whoever releases it, who copies it.
     */
    public static function sendLinkChoice(): Radio
    {
        return Radio::make('send_link')
            ->label('Send the candidate the link')
            ->options(fn (Offer|OfferRevision $record): array => [
                'email' => 'By email from RMS, to '.(($record instanceof OfferRevision ? $record->offer : $record)->candidateApplication->candidate->email ?: 'the candidate'),
                'myself' => 'I will send it myself: I copy the link after the release and send it on WhatsApp, by text or any other way',
            ])
            ->default('email')
            ->required()
            ->helperText('Either way the candidate opens the letter, ticks that they agree and signs it on the offer page. With a copied link they also give a code we email them.');
    }

    /**
     * Whether the candidate gets the link by email, as chosen when the offer was released.
     *
     * @param  array<string, mixed>  $data
     */
    public static function emailsLink(array $data): bool
    {
        return ($data['send_link'] ?? 'email') !== 'myself';
    }

    /**
     * Released without the email: whoever released it is reminded where the link is.
     */
    public static function linkToCopyNotice(): void
    {
        Notification::make()
            ->title('Now send the candidate the link')
            ->body('Use "Copy offer link" on this offer and send it on WhatsApp, by text or any other way. No email was sent.')
            ->info()
            ->persistent()
            ->send();
    }

    private static function letterSaysEntry(): TextEntry
    {
        return TextEntry::make('letter_says')
            ->label('What the letter says')
            ->state(self::letterSays(...))
            ->listWithLineBreaks()
            ->helperText(fn (Offer $record): string => $record->isLockedByApproval() ? 'Something wrong? Close this and use "Change approved salary": you can then put it right, and it needs approval again.' : 'Something wrong? Close this, open the offer and put it right first.');
    }

    /**
     * The tick that whoever releases the offer has checked what the letter says; it is not saved.
     */
    private static function detailsChecked(): Checkbox
    {
        return Checkbox::make('details_checked')
            ->label('I have checked what the letter says against the candidate\'s papers')
            ->accepted()
            ->validationMessages(['accepted' => 'Check what the letter says, then tick this.'])
            ->dehydrated(false);
    }

    /**
     * The details of the candidate and of the position as the letter will have them, to be checked before it goes out.
     *
     * @return array<int, string>
     */
    private static function letterSays(Offer $record): array
    {
        $says = app(OfferLetterRenderer::class)->mergeTagValues($record);
        $lines = [
            'Candidate' => $says['candidate_name'],
            'Email' => $says['candidate_email'],
            'Mobile' => $says['candidate_mobile'],
            'Address' => $says['candidate_address'],
            'Designation' => $says['designation'],
            'Department' => $says['department'],
            'Work location' => $says['work_location'],
            'Employment type' => $says['employment_type'],
            'Reporting to' => $says['reporting_manager'],
            'Joining date' => $says['expected_joining_date'],
            'Offer valid until' => $says['offer_valid_until'],
            ...auth()->user()?->can('compensation.view') ? ['Offered CTC' => $says['offered_ctc']] : [],
        ];

        // A detail the letter has no place for is left out, as is the address where RMS has none.
        return collect($lines)
            ->reject(fn (string $value): bool => in_array($value, [OfferLetterDetails::BLANK, '—', ''], true))
            ->map(fn (string $value, string $label): string => "{$label}: {$value}")
            ->values()
            ->all();
    }

    public static function changeStatusAction(): Action
    {
        $releasing = fn (Get $get): bool => $get('to_status') === OfferStatus::Released->value;

        return Action::make('changeStatus')
            ->label('Change Status')
            ->icon('heroicon-o-arrow-path')
            ->visible(fn (Offer $record): bool => app(OfferService::class)->allowedNextStatuses($record) !== []
                && (bool) auth()->user()?->canAny(['update', 'release'], $record))
            ->schema(fn (Offer $record) => [
                Select::make('to_status')
                    ->label('New Status')
                    ->options(self::statusOptionsFor($record))
                    ->live()
                    ->required(),
                Select::make('rejection_reason_id')
                    ->label('Rejection Reason')
                    ->options(fn (): array => RecruitmentRejectionReason::groupedActiveOptions())
                    ->searchable()
                    ->visible(fn (Get $get) => $get('to_status') === OfferStatus::Rejected->value)
                    ->required(fn (Get $get) => $get('to_status') === OfferStatus::Rejected->value),
                self::letterSaysEntry()->visible($releasing),
                self::sendLinkChoice()->visible($releasing),
                self::detailsChecked()->visible($releasing),
                Textarea::make('remarks'),
            ])
            ->action(fn (Offer $record, array $data) => self::performStatusChange($record, OfferStatus::from($data['to_status']), $data));
    }

    /**
     * The letter changes until the offer goes out, and no more once its salary is approved.
     */
    private static function letterMayChange(Offer $record): bool
    {
        return in_array($record->status, self::LETTER_EDITABLE_STATUSES, true) && ! $record->isLockedByApproval();
    }

    /**
     * Picks one of the approved letters for this candidate; the wording itself stays as it was made.
     */
    public static function chooseOfferLetterAction(): Action
    {
        return Action::make('chooseOfferLetter')
            ->label('Choose Offer Letter')
            ->icon('heroicon-o-document-check')
            ->color('gray')
            ->visible(fn (Offer $record): bool => blank($record->offer_letter_body)
                && self::letterMayChange($record)
                && (bool) auth()->user()?->can('update', $record))
            ->fillForm(fn (Offer $record): array => $record->only('offer_letter_template_id'))
            ->schema([OfferLetterSelect::make()])
            ->modalSubmitActionLabel('Save')
            ->action(function (Offer $record, array $data): void {
                static::guarded('Offer letter not saved', fn () => app(OfferService::class)->updateTerms($record, [
                    'offer_letter_template_id' => $data['offer_letter_template_id'] ?? null,
                ], auth()->user()));

                Notification::make()->title('Offer letter saved')->success()->send();
            });
    }

    /**
     * Tailors the letter for this one candidate: start from a template, then edit the wording. Merge
     * tags stay live, so later changes to the offer's salary or dates still flow into the PDF. Only for
     * who manages the offer letters (OfferPolicy::customizeLetter); everyone else chooses a letter instead.
     */
    public static function customizeOfferLetterAction(): Action
    {
        return Action::make('customizeOfferLetter')
            ->label('Customize Offer Letter')
            ->icon('heroicon-o-pencil-square')
            ->color('gray')
            ->visible(fn (Offer $record): bool => self::letterMayChange($record)
                && (bool) auth()->user()?->can('customizeLetter', $record))
            ->modalWidth('5xl')
            ->fillForm(function (Offer $record): array {
                $template = app(OfferLetterRenderer::class)->templateFor($record);
                $richTextTemplate = $template?->format === OfferLetterTemplateFormat::RichText ? $template : null;

                return [
                    'offer_letter_template_id' => $richTextTemplate?->getKey(),
                    'offer_letter_body' => filled($record->offer_letter_body) ? $record->offer_letter_body : $richTextTemplate?->body,
                ];
            })
            ->schema([
                Select::make('offer_letter_template_id')
                    ->label('Start from template')
                    ->options(fn (): array => OfferLetterTemplate::query()
                        ->where('is_active', true)
                        ->where('format', OfferLetterTemplateFormat::RichText)
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all())
                    ->helperText('Choosing a template replaces the letter below with that template\'s wording. A letter written here is used for this offer instead of any Word template.')
                    ->live()
                    ->afterStateUpdated(fn (Set $set, mixed $state) => $set('offer_letter_body', OfferLetterTemplate::query()->find($state)?->body)),
                RichEditor::make('offer_letter_body')
                    ->label('Letter')
                    ->mergeTags(OfferLetterRenderer::MERGE_TAGS)
                    ->helperText('Insert merge tags such as Candidate name or Offered CTC from the editor — they are filled from this offer when the PDF is generated.')
                    ->required(),
            ])
            ->action(function (Offer $record, array $data): void {
                static::guarded('Offer letter not saved', fn () => app(OfferService::class)->updateTerms($record, [
                    'offer_letter_template_id' => $data['offer_letter_template_id'] ?? null,
                    'offer_letter_body' => $data['offer_letter_body'],
                ], auth()->user()));

                Notification::make()->title('Offer letter saved')->success()->send();
            });
    }

    /**
     * Discards the offer's tailored wording so the letter follows its template again.
     */
    public static function resetOfferLetterAction(): Action
    {
        return Action::make('resetOfferLetter')
            ->label('Reset Letter to Template')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('gray')
            ->requiresConfirmation()
            ->modalDescription('This discards the wording customised for this offer; the letter will use its template again.')
            ->visible(fn (Offer $record): bool => filled($record->offer_letter_body)
                && self::letterMayChange($record)
                && (bool) auth()->user()?->can('customizeLetter', $record))
            ->action(function (Offer $record): void {
                static::guarded('Offer letter not reset', fn () => app(OfferService::class)->updateTerms($record, ['offer_letter_body' => null], auth()->user()));

                Notification::make()->title('Offer letter reset to template')->success()->send();
            });
    }

    /**
     * Phase 8.3: released terms are locked; a change is requested as a revision (with a reason) and
     * takes effect only when someone with offers.release releases it. Another salary goes to the approvers first, where
     * the administrator has set any.
     */
    public static function requestRevisionAction(): Action
    {
        return Action::make('requestRevision')
            ->label('Request revision')
            ->icon('heroicon-o-document-duplicate')
            ->color('warning')
            ->visible(fn (Offer $record): bool => $record->status === OfferStatus::Released && (bool) auth()->user()?->can('update', $record))
            ->modalWidth(Width::FiveExtraLarge)
            // The type stays the offer's: it only tells the letters and fields below which kind of offer this is.
            ->fillForm(fn (Offer $record): array => [...OfferRevision::termsOf($record), 'letter_type' => $record->letter_type?->value])
            ->schema(fn (): array => [
                Grid::make(['default' => 1, 'md' => 2])->schema([
                    Hidden::make('letter_type')->dehydrated(false),
                    Select::make('designation_id')->label('Designation')->options(fn () => Designation::query()->orderBy('name')->pluck('name', 'id'))->searchable()->live(),
                    Select::make('department_id')->label('Department')->options(fn () => Department::query()->orderBy('name')->pluck('name', 'id'))->searchable()->live()
                        ->placeholder(fn (Offer $record): string => 'As on the requisition: '.($record->candidateApplication?->requisition?->department?->name ?? 'none')),
                    Select::make('location_id')->label('Location')->options(fn () => Location::query()->orderBy('name')->pluck('name', 'id'))->searchable()->live(),
                    Select::make('employment_type')->label('Employment type')->options(EmploymentType::ofEmployees())->live()
                        ->hidden(fn (Offer $record): bool => $record->isConsultant())
                        ->placeholder(fn (Offer $record): string => 'As on the requisition: '.($record->candidateApplication?->requisition?->employment_type?->label() ?? 'none')),
                    Grid::make(['default' => 1, 'md' => 2])
                        ->columnSpanFull()
                        ->schema(OfferCompensationFields::make(revision: true)),
                    Select::make('consultant_category_id')
                        ->label('Category')
                        ->options(fn (Offer $record): array => ConsultantCategory::options($record->consultant_category_id))
                        ->required(fn (Offer $record): bool => ConsultantCategory::options($record->consultant_category_id) !== [])
                        ->searchable(),
                    DatePicker::make('offer_expiry')->label('Offer valid until'),
                    DatePicker::make('expected_joining_date')->live(),
                    Section::make('Salary breakup')
                        ->visible(fn (): bool => OfferSalaryFields::available())
                        ->columnSpanFull()
                        ->schema(OfferSalaryFields::make(revision: true)),
                    OfferLetterSelect::make()->columnSpanFull(),
                    ...LetterDetailFields::forOffer(revision: true),
                    Textarea::make('reason')->label('Reason for the revision')->required()->rows(2)->maxLength(255)->columnSpanFull(),
                ]),
            ])
            ->modalDescription(fn (): string => app(SalaryApprovals::class)->areNeeded()
                ? 'The released terms stay in force and on record until this revision is released. If the salary changes, it goes to the approvers first.'
                : 'The released terms stay in force and on record until this revision is released by someone with release permission.')
            ->action(function (Offer $record, array $data): void {
                $revision = self::guarded('Revision could not be requested', fn () => app(OfferService::class)->requestRevision($record, collect($data)->only(OfferRevision::TERMS)->all(), $data['reason'], auth()->user()));
                Notification::make()
                    ->title('Revision requested')
                    ->body($revision->status === OfferRevisionStatus::AwaitingApproval ? 'Its salary was sent for approval. Once approved, release the revision.' : 'It takes effect once released, with "Release revision" on the offer in the Offers list.')
                    ->success()
                    ->send();
            });
    }

    /**
     * Releases the waiting revision from the offer's own row (owner, 2026-12-26: under Revisions nobody found it). The
     * window names the revision it shows, so that another one requested meanwhile is never released unseen.
     */
    public static function releaseRevisionAction(): Action
    {
        return Action::make('releaseRevision')
            ->label('Release revision')
            ->icon('heroicon-o-paper-airplane')
            ->color('warning')
            ->visible(fn (Offer $record): bool => $record->status === OfferStatus::Released
                && $record->pendingRevision !== null
                && (bool) auth()->user()?->can('release', $record))
            ->requiresConfirmation()
            ->modalDescription('The revised terms replace the released terms; the earlier release stays on record as superseded.')
            ->modalWidth(Width::TwoExtraLarge)
            ->schema([
                Hidden::make('revision_id')->default(fn (Offer $record): ?int => $record->pendingRevision?->id),
                TextEntry::make('revision_valid_until')
                    ->label('Offer valid until')
                    ->state(fn (Offer $record): string => $record->pendingRevision?->offer_expiry?->toFormattedDateString() ?? 'No last date')
                    ->color(fn (Offer $record): ?string => self::hasLapsed($record->pendingRevision) ? 'danger' : null)
                    ->helperText(fn (Offer $record): ?string => self::hasLapsed($record->pendingRevision)
                        ? 'This date has passed, so the candidate could not open the offer. Cancel this revision under Revisions and request one with a new date.'
                        : null),
                TextEntry::make('revision_joining_date')
                    ->label('Expected joining date')
                    ->state(fn (Offer $record): string => $record->pendingRevision?->expected_joining_date?->toFormattedDateString() ?? '—'),
                TextEntry::make('revision_ctc')
                    ->label('CTC per year')
                    ->state(fn (Offer $record): string => OfferCompensation::money((float) $record->pendingRevision?->offered_ctc))
                    ->visible(fn (): bool => (bool) auth()->user()?->can('compensation.view')),
                TextEntry::make('revision_reason')
                    ->label('Reason for the revision')
                    ->state(fn (Offer $record): ?string => $record->pendingRevision?->reason),
                self::sendLinkChoice(),
                Textarea::make('remarks')->rows(2),
            ])
            ->action(function (Offer $record, array $data): void {
                $revision = self::guarded('Revision could not be released', fn (): OfferRevision => $record->revisions()->find($data['revision_id'] ?? null)
                    ?? throw new DomainException('This revision is no longer there. Reload the page and look again.'));

                self::performRevisionRelease($revision, $data);
            });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function performRevisionRelease(OfferRevision $revision, array $data): void
    {
        self::guarded('Revision could not be released', fn () => app(OfferService::class)->releaseRevision($revision, auth()->user(), $data['remarks'] ?? null, self::emailsLink($data)));

        Notification::make()->title('Revised offer released')->success()->send();

        if (! self::emailsLink($data)) {
            self::linkToCopyNotice();
        }
    }

    private static function hasLapsed(?OfferRevision $revision): bool
    {
        return $revision?->offer_expiry !== null && $revision->offer_expiry->toDateString() < MetricPeriod::now()->toDateString();
    }

    public static function downloadOfferLetterAction(): Action
    {
        return Action::make('downloadOfferLetter')
            ->label('Download Offer Letter')
            ->icon('heroicon-o-document-arrow-down')
            ->color('gray')
            // Phase 8.8 (SEC-88-15): the letter states the full CTC, so it needs compensation.view too.
            ->visible(fn (Offer $record): bool => (bool) auth()->user()?->can('view', $record) && (bool) auth()->user()?->can('compensation.view'))
            ->action(function (Offer $record): ?StreamedResponse {
                $record->loadMissing([
                    'candidateApplication.candidate',
                    'candidateApplication.requisition.department',
                    'candidateApplication.requisition.designation',
                    'candidateApplication.requisition.location',
                    'designation',
                    'location',
                    'offerLetterTemplate',
                ]);

                // Candidates always receive a PDF, whatever format the template is maintained in.
                // Phase 8.6 (D8.6-010): once released, the stored issued letter is returned as issued;
                // a letter regenerated from current data (never released, or released before 8.6)
                // is labelled as such.
                $letters = app(OfferLetterIssuanceService::class);

                // Phase 8.9 (P89-PERF-024): a released Word letter is converted to PDF in the background.
                if (($pending = $letters->pendingConversionFor($record)) !== null) {
                    $letters->hurry($pending);
                    Notification::make()->title('Offer letter being prepared')->body('The PDF for this release is being produced; it will be ready in a minute or two.')->warning()->send();

                    return null;
                }

                try {
                    ['pdf' => $pdf, 'issued' => $issued] = $letters->pdfFor($record);
                } catch (Throwable $e) {
                    report($e);
                    Notification::make()->title('Offer letter not made')->body('The PDF of this letter could not be made. The reason is in the server\'s log: ask your administrator to look there.')->danger()->persistent()->send();

                    return null;
                }

                if ($issued === null && $record->status !== OfferStatus::Draft && $record->status !== OfferStatus::Initiated) {
                    Notification::make()->title('Regenerated letter')->body('No issued letter is stored for this offer (released before letters were kept); this copy was generated from current data.')->warning()->send();
                }

                $name = ($issued !== null ? "offer-letter-{$record->offer_code}-r{$issued->revision}" : "offer-letter-{$record->offer_code}").'.pdf';

                // Phase 8.8 (SEC-88-13): who took a copy of the letter.
                AuditLog::record($record, 'offer_letter_downloaded', null, ['issued' => $issued !== null, 'revision' => $issued?->revision, 'format' => 'pdf']);

                return response()->streamDownload(function () use ($pdf): void {
                    echo $pdf;
                }, $name, ['Content-Type' => 'application/pdf']);
            });
    }

    /**
     * The copy of the letter with the candidate's signature, once they have accepted and signed it on the offer page.
     */
    public static function downloadSignedLetterAction(): Action
    {
        // Looked up for accepted offers only, so the list does not ask for every row.
        $acceptance = fn (Offer $record): ?OfferAcceptance => $record->status === OfferStatus::Accepted ? app(OfferResponseService::class)->acceptanceOf($record) : null;

        return Action::make('downloadSignedLetter')
            ->label('Download Signed Letter')
            ->icon('heroicon-o-pencil-square')
            ->color('gray')
            // Like the letter itself: it states the full CTC.
            ->visible(fn (Offer $record): bool => $acceptance($record)?->signed_letter_status === OfferAcceptance::READY
                && (bool) auth()->user()?->can('view', $record) && (bool) auth()->user()?->can('compensation.view'))
            ->action(function (Offer $record) use ($acceptance): ?StreamedResponse {
                $pdf = $acceptance($record)?->signedLetter();

                if ($pdf === null) {
                    Notification::make()->title('Signed letter not found')->body('The signed copy is missing or no longer matches what was signed. The issued letter is still there.')->danger()->send();

                    return null;
                }

                AuditLog::record($record, 'offer_letter_downloaded', null, ['signed_by_candidate' => true, 'revision' => $acceptance($record)->revision, 'format' => 'pdf']);

                return response()->streamDownload(function () use ($pdf): void {
                    echo $pdf;
                }, "signed-offer-letter-{$record->offer_code}.pdf", ['Content-Type' => 'application/pdf']);
            });
    }

    /**
     * Makes the copy with the candidate's signature where it is still missing: HumIQ gets that copy, so the hand-over
     * waits for it (owner, 2026-12-30).
     */
    public static function makeSignedLetterAction(): Action
    {
        $acceptance = fn (Offer $record): ?OfferAcceptance => $record->status === OfferStatus::Accepted ? app(OfferResponseService::class)->acceptanceOf($record) : null;

        return Action::make('makeSignedLetter')
            ->label('Make Signed Letter')
            ->icon('heroicon-o-arrow-path')
            ->color('gray')
            ->visible(fn (Offer $record): bool => (bool) $acceptance($record)?->awaitsSignedLetter()
                && (bool) auth()->user()?->can('view', $record) && (bool) auth()->user()?->can('compensation.view'))
            ->action(function (Offer $record) use ($acceptance): void {
                $signed = $acceptance($record);

                if ($signed !== null) {
                    app(OfferLetterIssuanceService::class)->signAgain($signed);
                }

                Notification::make()->title('Signed letter being made')->body('Open this page again in a minute, then use "Download Signed Letter".')->success()->send();
            });
    }

    /**
     * Released is only offered to users who may release (OfferPolicy::release), and where the approvers decide on the
     * salary, an offer goes on from there with "Send salary for approval" and "Release Offer" only.
     *
     * @return array<string, string>
     */
    public static function statusOptionsFor(Offer $record): array
    {
        $canRelease = (bool) auth()->user()?->can('release', $record);

        return collect(app(OfferService::class)->allowedNextStatuses($record))
            ->reject(fn (OfferStatus $s): bool => $s === OfferStatus::Released && ! $canRelease)
            ->reject(fn (OfferStatus $s): bool => in_array($s, [OfferStatus::Initiated, OfferStatus::Released], true) && app(SalaryApprovals::class)->areNeeded())
            ->mapWithKeys(fn (OfferStatus $s) => [$s->value => $s->label()])
            ->all();
    }

    /**
     * OfferService enforces the transition rules (allowed moves, release permission, rejection
     * reason) as DomainException — surface them as a notification and halt the action instead of
     * rendering a 500 over the panel.
     *
     * @param  array<string, mixed>  $data
     */
    public static function performStatusChange(Offer $record, OfferStatus $to, array $data): void
    {
        try {
            $to === OfferStatus::Released ? app(OfferService::class)->sendOut($record, auth()->user()?->employee, $data['remarks'] ?? null, self::emailsLink($data)) : app(OfferService::class)->moveTo(
                $record,
                $to,
                auth()->user()?->employee,
                $data['remarks'] ?? null,
                filled($data['rejection_reason_id'] ?? null)
                    ? RecruitmentRejectionReason::query()->find($data['rejection_reason_id'])
                    : null,
            );
        } catch (DomainException $e) {
            Notification::make()
                ->title('Offer status could not be changed')
                ->body($e->getMessage())
                ->danger()
                ->persistent()
                ->send();

            throw new Halt;
        }

        Notification::make()
            ->title($to === OfferStatus::Released ? 'Offer released' : 'Offer status updated')
            ->success()
            ->send();

        if ($to === OfferStatus::Released && ! self::emailsLink($data)) {
            self::linkToCopyNotice();
        }
    }
}
