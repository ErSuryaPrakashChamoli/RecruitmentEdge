<?php

namespace App\Filament\Resources\Candidates\RelationManagers;

use App\Enums\DocumentCategory;
use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Filament\Actions\OpenFileAction;
use App\Filament\Concerns\GuardsDomainExceptions;
use App\Http\Controllers\CandidateDocumentsZipController;
use App\Models\Candidate;
use App\Models\CandidateDocument;
use App\Models\User;
use App\Services\DocumentSorting;
use App\Services\JoiningVerificationService;
use App\Services\Tenancy\TenantStorage;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;
use Livewire\Component;

/**
 * Candidate-level documents (resume, ID proof, education, etc.) that can be collected before a
 * joining record exists. Documents added from a joining also appear here (read via candidate_id)
 * but stay governed by the joining — see CandidateDocumentPolicy. The joining's own documents table
 * shares the actions here.
 */
class DocumentsRelationManager extends RelationManager
{
    use GuardsDomainExceptions;

    /** Dispatched once a document was verified or rejected, for the page around the table. */
    public const string DOCUMENTS_CHECKED = 'documents-checked';

    protected static string $relationship = 'documents';

    protected static ?string $title = 'Documents';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('document_type')
                    ->options(fn (): array => DocumentCategory::typeOptions())
                    ->required(),
                Select::make('status')
                    ->options(fn (?CandidateDocument $record): array => self::statusOptions($record))
                    ->default(DocumentStatus::Submitted->value)
                    ->required(),
                FileUpload::make('file_path')
                    ->label('File')
                    ->disk('local')
                    ->visibility('private')
                    ->directory(fn (): string => TenantStorage::path('candidate-documents'))
                    ->acceptedFileTypes(CandidateDocument::STAFF_UPLOAD_MIME_TYPES)
                    ->maxSize(CandidateDocument::STAFF_UPLOAD_MAX_KB)
                    ->columnSpanFull(),
                Textarea::make('remarks')
                    ->columnSpanFull(),
            ]);
    }

    public function table(Table $table): Table
    {
        $candidate = function (): Candidate {
            /** @var Candidate $candidate */
            $candidate = $this->getOwnerRecord();

            return $candidate;
        };

        return self::grouped($table)
            ->recordTitleAttribute('document_type')
            ->columns([
                self::typeColumn(),
                self::statusColumn(),
                TextColumn::make('candidate_joining_id')
                    ->label('Added From')
                    ->state(fn (CandidateDocument $record): string => $record->candidate_joining_id !== null ? 'Joining' : 'Candidate'),
                TextColumn::make('remarks')
                    ->wrap()
                    ->placeholder('—'),
                TextColumn::make('verifiedBy.first_name')
                    ->label('Verified By')
                    ->formatStateUsing(fn (CandidateDocument $record) => $record->verifiedBy?->fullName() ?? '—'),
            ])
            ->headerActions([
                self::sendBackAction($candidate),
                self::downloadAllAction($candidate),
                CreateAction::make()
                    ->visible(fn (): bool => (bool) auth()->user()?->can('update', $this->getOwnerRecord()))
                    ->mutateFormDataUsing(fn (array $data): array => self::stampVerification($data)),
            ])
            ->recordActions([
                OpenFileAction::make('file_path', 'View'),
                OpenFileAction::download(),
                self::verifyAction(),
                self::notCorrectAction(),
                self::sortAction(),
                EditAction::make()
                    ->mutateFormDataUsing(fn (array $data): array => self::stampVerification($data)),
                DeleteAction::make(),
            ])
            ->toolbarActions([]);
    }

    /**
     * The documents under what they prove, in the order the candidate uploads them, so that a missing kind is seen at once.
     * What can be done with each stands beside it all the time, not only under the pointer: the recruiter goes through all
     * of them (owner, 2026-12-30).
     */
    public static function grouped(Table $table): Table
    {
        $order = fn (): string => collect(DocumentType::cases())
            ->map(fn (DocumentType $type): string => "when '{$type->value}' then ".array_search($type->category(), DocumentCategory::cases(), true))
            ->implode(' ');

        return $table
            ->recordActionsPosition(RecordActionsPosition::AfterColumns)
            ->recordClasses('re-row-actions-shown')
            ->groups([
                Group::make('document_type')
                    ->label('Kind')
                    ->titlePrefixedWithLabel(false)
                    ->getKeyFromRecordUsing(fn (CandidateDocument $record): string => $record->document_type->category()->value)
                    ->getTitleFromRecordUsing(fn (CandidateDocument $record): string => $record->document_type->category()->label())
                    ->getDescriptionFromRecordUsing(fn (CandidateDocument $record): ?string => match ($record->document_type->category()) {
                        DocumentCategory::Salary => 'Stays in RMS: never sent to HumIQ.',
                        DocumentCategory::Resume, DocumentCategory::Other => 'If a file here is a letter or a certificate, press "Sort": HumIQ gets it only under its own kind.',
                        default => null,
                    })
                    ->orderQueryUsing(fn (Builder $query, string $direction): Builder => $query->orderByRaw("case document_type {$order()} end ".($direction === 'desc' ? 'desc' : 'asc')))
                    ->collapsible(),
            ])
            ->defaultGroup('document_type')
            ->groupingSettingsHidden();
    }

    public static function typeColumn(): TextColumn
    {
        return TextColumn::make('document_type')
            ->label('Document')
            ->badge()
            ->formatStateUsing(fn (DocumentType $state) => $state->label())
            ->description(fn (CandidateDocument $record): string => implode(' · ', array_filter([$record->original_name, $record->created_at?->format('d M Y')])));
    }

    public static function statusColumn(): TextColumn
    {
        return TextColumn::make('status')
            ->badge()
            ->formatStateUsing(fn (DocumentStatus $state, CandidateDocument $record): string => match (true) {
                $record->sorted_at !== null => 'Sorted',
                $record->send_back_reason !== null => 'Not correct',
                $record->sent_back_at !== null => 'Sent back',
                default => $state->label(),
            })
            ->color(fn (DocumentStatus $state, CandidateDocument $record): string => match (true) {
                $record->sorted_at !== null => 'gray',
                $record->send_back_reason !== null => 'warning',
                default => $state->color(),
            })
            ->description(fn (CandidateDocument $record): ?string => $record->send_back_reason ?? $record->rejection_reason)
            ->wrap();
    }

    /**
     * A document is refused with "Not correct" and "Send back", which ask why and tell the candidate.
     *
     * @return array<string, string>
     */
    public static function statusOptions(?CandidateDocument $document): array
    {
        return collect(DocumentStatus::cases())
            ->reject(fn (DocumentStatus $status): bool => $status === DocumentStatus::Rejected && $document?->status !== DocumentStatus::Rejected)
            ->mapWithKeys(fn (DocumentStatus $status): array => [$status->value => $status->label()])
            ->all();
    }

    /**
     * Files an upload under what it really is, or takes the documents out of one PDF that holds them all.
     */
    public static function sortAction(): Action
    {
        return Action::make('sortDocument')
            ->label(fn (CandidateDocument $record): string => $record->document_type->isCatchAll() ? 'Sort documents' : 'Change type')
            ->color(fn (CandidateDocument $record): string => $record->document_type->isCatchAll() ? 'warning' : 'gray')
            ->icon('heroicon-o-rectangle-stack')
            ->visible(fn (CandidateDocument $record): bool => ($user = auth()->user()) instanceof User && DocumentSorting::maySort($user, $record))
            ->modalHeading('What does this file hold?')
            ->modalDescription(fn (CandidateDocument $record): string => strtolower(pathinfo((string) $record->file_path, PATHINFO_EXTENSION)) === 'pdf'
                ? 'Open the file first. One document: choose what it is. Several in one PDF: add a row for each with its pages, and each becomes a document of its own that you can open and verify. The original stays.'
                : 'Choose what it is. If it shows several documents, add a row for each. The original stays.')
            ->modalSubmitActionLabel('Save')
            ->fillForm(fn (CandidateDocument $record): array => ['parts' => [['document_type' => $record->document_type->isCatchAll() ? null : $record->document_type->value, 'from' => null, 'to' => null]]])
            ->schema(fn (CandidateDocument $record): array => [
                Repeater::make('parts')
                    ->hiddenLabel()
                    ->addActionLabel('Add another document')
                    ->reorderable(false)
                    ->minItems(1)
                    ->maxItems(15)
                    ->compact()
                    ->table([
                        TableColumn::make('Document')->markAsRequired(),
                        ...($isPdf = strtolower(pathinfo((string) $record->file_path, PATHINFO_EXTENSION)) === 'pdf') ? [TableColumn::make('From page'), TableColumn::make('To page')] : [],
                    ])
                    ->schema([
                        Select::make('document_type')->label('Document')->options(fn (): array => DocumentCategory::typeOptions())->required(),
                        ...($isPdf ? [
                            TextInput::make('from')->label('From page')->integer()->minValue(1)->placeholder('Whole file'),
                            TextInput::make('to')->label('To page')->integer()->minValue(1)->placeholder('Same page'),
                        ] : []),
                    ]),
            ])
            ->action(function (CandidateDocument $record, array $data): void {
                $sorted = self::guarded('Not sorted', fn (): Collection => app(DocumentSorting::class)->sort($record, self::actor(), array_values($data['parts'] ?? [])));

                Notification::make()
                    ->title($sorted->count() === 1 ? 'Filed as '.$sorted->first()->document_type->label() : "Sorted into {$sorted->count()} documents")
                    ->body('Now check and verify '.($sorted->count() === 1 ? 'it' : 'each of them').'.')
                    ->success()->send();
            })
            ->after(fn (Component $livewire) => $livewire->dispatch(self::DOCUMENTS_CHECKED));
    }

    public static function verifyAction(): Action
    {
        return Action::make('verify')
            ->label('Verify')
            ->color('success')
            ->icon('heroicon-o-check-badge')
            ->visible(fn (CandidateDocument $record): bool => $record->status !== DocumentStatus::Verified && $record->sorted_at === null && (bool) auth()->user()?->can('update', $record))
            ->action(function (CandidateDocument $record): void {
                self::guarded('Not verified', fn () => app(JoiningVerificationService::class)->verifyDocument($record, self::actor()));

                Notification::make()->title('Document verified')->success()->send();
            })
            ->after(fn (Component $livewire) => $livewire->dispatch(self::DOCUMENTS_CHECKED));
    }

    /**
     * Marks a document to be sent back with the others; the candidate hears of it with "Send back". Also for a document
     * HumIQ refused, which is marked rejected by itself: the candidate has not been told why yet.
     */
    public static function notCorrectAction(): Action
    {
        return Action::make('notCorrect')
            ->label(fn (CandidateDocument $record): string => $record->send_back_reason !== null ? 'Change reason' : 'Not correct')
            ->color('danger')
            ->icon('heroicon-o-x-circle')
            ->visible(fn (CandidateDocument $record): bool => $record->sorted_at === null && ($record->status !== DocumentStatus::Rejected || blank($record->rejection_reason)) && (bool) auth()->user()?->can('update', $record))
            ->modalHeading('What is wrong with this document?')
            ->modalDescription('It is kept with the others that are not correct. The candidate is asked for new copies of all of them at once, when you press "Send back".')
            ->modalSubmitActionLabel('Keep to send back')
            ->fillForm(fn (CandidateDocument $record): array => ['reason' => $record->send_back_reason])
            ->schema([
                Textarea::make('reason')
                    ->label('Reason')
                    ->placeholder('For example: the photo is blurred, please scan it again')
                    ->helperText('The candidate reads this.')
                    ->required()
                    ->maxLength(300),
            ])
            ->action(function (CandidateDocument $record, array $data): void {
                self::guarded('Not kept', fn () => app(JoiningVerificationService::class)->keepToSendBack($record, self::actor(), $data['reason']));

                Notification::make()->title('Kept to send back')->body('Check the other documents, then press "Send back".')->success()->send();
            })
            ->after(fn (Component $livewire) => $livewire->dispatch(self::DOCUMENTS_CHECKED));
    }

    /**
     * Asks the candidate for new copies of every document that is not correct, in one email.
     *
     * @param  Closure(): ?Candidate  $candidate  whose documents the table shows
     */
    public static function sendBackAction(Closure $candidate): Action
    {
        /** @return Collection<int, CandidateDocument> */
        $documents = fn (): Collection => ($person = $candidate()) === null ? new Collection
            : app(JoiningVerificationService::class)->toSendBack($person)->filter(fn (CandidateDocument $document): bool => (bool) auth()->user()?->can('update', $document));

        return Action::make('sendBack')
            ->label(fn (): string => 'Send back '.($count = $documents()->count()).' '.($count === 1 ? 'document' : 'documents'))
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('danger')
            ->visible(fn (): bool => $documents()->isNotEmpty())
            ->requiresConfirmation()
            ->modalHeading('Send back to the candidate')
            ->modalDescription(fn (): HtmlString => new HtmlString(
                e('The candidate gets one email and can upload a new copy of these documents:')
                .'<ul class="mt-2 list-disc ps-5 text-start">'
                .$documents()->map(fn (CandidateDocument $document): string => '<li>'.e("{$document->document_type->label()}: {$document->send_back_reason}").'</li>')->implode('')
                .'</ul>'
                .(($unchecked = self::unchecked($candidate())) > 0 ? '<p class="mt-3">'.e($unchecked === 1 ? 'One other document is not checked yet.' : "{$unchecked} other documents are not checked yet.").'</p>' : '')
            ))
            ->modalSubmitActionLabel('Send back')
            ->action(function (Component $livewire) use ($candidate): void {
                $person = $candidate();
                abort_if($person === null, 404);

                ['documents' => $sent, 'problem' => $problem] = self::guarded('Not sent back', fn (): array => app(JoiningVerificationService::class)->sendBack($person, self::actor()));

                Notification::make()
                    ->title($sent->count() === 1 ? 'Document sent back' : "{$sent->count()} documents sent back")
                    ->body($problem ?? 'We emailed the candidate what is wrong and a link to upload new copies.')
                    ->status($problem === null ? 'success' : 'warning')
                    ->send();

                $livewire->dispatch(self::DOCUMENTS_CHECKED);
            });
    }

    /**
     * Every document in one ZIP.
     *
     * @param  Closure(): ?Candidate  $candidate  whose documents the table shows
     */
    public static function downloadAllAction(Closure $candidate): Action
    {
        return Action::make('downloadAll')
            ->label('Download all')
            ->icon('heroicon-o-arrow-down-tray')
            ->color('gray')
            ->visible(fn (): bool => ($person = $candidate()) !== null && ($user = auth()->user()) instanceof User && CandidateDocumentsZipController::documentsFor($user, $person)->isNotEmpty())
            ->action(function (Component $livewire) use ($candidate): void {
                $person = $candidate();
                abort_if($person === null, 404);

                $livewire->js('window.location.assign('.Js::from(CandidateDocumentsZipController::url($person)).')');
            });
    }

    /**
     * How many of the documents on the list are neither verified nor found wrong, those that stay in RMS among them.
     */
    private static function unchecked(?Candidate $candidate): int
    {
        return $candidate === null ? 0 : CandidateDocument::query()->where('candidate_id', $candidate->id)->whereNotNull('file_path')->whereNull('send_back_reason')
            ->where(fn (Builder $query) => $query->whereNull('status')->orWhereNotIn('status', [DocumentStatus::Verified, DocumentStatus::Rejected]))->count();
    }

    private static function actor(): User
    {
        $actor = Filament::auth()->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    /**
     * Records who verified a document when it is saved with the Verified status.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function stampVerification(array $data): array
    {
        $data['status'] ??= DocumentStatus::Submitted->value;

        if (($data['status'] instanceof DocumentStatus ? $data['status'] : DocumentStatus::from($data['status'])) === DocumentStatus::Verified) {
            $data['verified_by'] = Filament::auth()->user()?->employee_id;
            $data['verified_at'] = now();
        }

        return $data;
    }
}
