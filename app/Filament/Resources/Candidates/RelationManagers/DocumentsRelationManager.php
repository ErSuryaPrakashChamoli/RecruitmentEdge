<?php

namespace App\Filament\Resources\Candidates\RelationManagers;

use App\Enums\DocumentCategory;
use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Filament\Actions\OpenFileAction;
use App\Filament\Concerns\GuardsDomainExceptions;
use App\Models\CandidateDocument;
use App\Models\User;
use App\Services\DocumentSorting;
use App\Services\JoiningVerificationService;
use App\Services\Tenancy\TenantStorage;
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
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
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
                CreateAction::make()
                    ->visible(fn (): bool => (bool) auth()->user()?->can('update', $this->getOwnerRecord()))
                    ->mutateFormDataUsing(fn (array $data): array => self::stampVerification($data)),
            ])
            ->recordActions([
                OpenFileAction::make('file_path'),
                self::sortAction(),
                self::verifyAction(),
                self::rejectAction(),
                EditAction::make()
                    ->mutateFormDataUsing(fn (array $data): array => self::stampVerification($data)),
                DeleteAction::make(),
            ])
            ->toolbarActions([]);
    }

    /**
     * The documents under what they prove, in the order they are reviewed, so that a missing kind is seen at once.
     */
    public static function grouped(Table $table): Table
    {
        $order = fn (): string => collect(DocumentType::cases())
            ->map(fn (DocumentType $type): string => "when '{$type->value}' then ".array_search($type->category(), DocumentCategory::cases(), true))
            ->implode(' ');

        return $table
            ->groups([
                Group::make('document_type')
                    ->label('Kind')
                    ->titlePrefixedWithLabel(false)
                    ->getKeyFromRecordUsing(fn (CandidateDocument $record): string => $record->document_type->category()->value)
                    ->getTitleFromRecordUsing(fn (CandidateDocument $record): string => $record->document_type->category()->label())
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
            ->formatStateUsing(fn (DocumentStatus $state, CandidateDocument $record): string => $record->sorted_at !== null ? 'Sorted' : $state->label())
            ->color(fn (DocumentStatus $state, CandidateDocument $record): string => $record->sorted_at !== null ? 'gray' : $state->color())
            ->description(fn (CandidateDocument $record): ?string => $record->rejection_reason);
    }

    /**
     * A document is refused with "Reject", which asks why and tells the candidate.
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
     * Also for a document HumIQ refused, which is marked rejected by itself: the candidate has not been told why yet.
     */
    public static function rejectAction(): Action
    {
        $isRefused = fn (CandidateDocument $record): bool => $record->status === DocumentStatus::Rejected;

        return Action::make('rejectDocument')
            ->label(fn (CandidateDocument $record): string => $isRefused($record) ? 'Ask for a new copy' : 'Reject')
            ->color('danger')
            ->icon('heroicon-o-x-circle')
            ->visible(fn (CandidateDocument $record): bool => $record->sorted_at === null && (! $isRefused($record) || blank($record->rejection_reason)) && (bool) auth()->user()?->can('update', $record))
            ->modalHeading(fn (CandidateDocument $record): string => $isRefused($record) ? 'Ask for a new copy' : 'Reject this document')
            ->modalDescription('Someone who is about to join is emailed the reason and can upload a new copy.')
            ->modalSubmitActionLabel(fn (CandidateDocument $record): string => $isRefused($record) ? 'Ask' : 'Reject')
            ->schema([
                Textarea::make('reason')
                    ->label('What is wrong with it?')
                    ->placeholder('For example: the photo is blurred, please scan it again')
                    ->helperText('The candidate reads this.')
                    ->required()
                    ->maxLength(300),
            ])
            ->action(function (CandidateDocument $record, array $data): void {
                $notAsked = self::guarded('Not rejected', fn (): ?string => app(JoiningVerificationService::class)->rejectDocument($record, self::actor(), $data['reason']));

                Notification::make()
                    ->title($notAsked === null ? 'New copy asked for' : 'Document rejected')
                    ->body($notAsked ?? 'We emailed the candidate the reason and a link to upload a new copy.')
                    ->status($notAsked === null ? 'success' : 'warning')
                    ->send();
            })
            ->after(fn (Component $livewire) => $livewire->dispatch(self::DOCUMENTS_CHECKED));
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
