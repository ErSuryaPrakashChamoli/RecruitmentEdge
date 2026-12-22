<?php

namespace App\Filament\Resources\Candidates\RelationManagers;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Filament\Actions\OpenFileAction;
use App\Filament\Concerns\GuardsDomainExceptions;
use App\Models\CandidateDocument;
use App\Models\User;
use App\Services\JoiningVerificationService;
use App\Services\Tenancy\TenantStorage;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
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
                    ->options(collect(DocumentType::cases())->mapWithKeys(fn (DocumentType $t) => [$t->value => $t->label()]))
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
        return $table
            ->recordTitleAttribute('document_type')
            ->columns([
                TextColumn::make('document_type')
                    ->badge()
                    ->formatStateUsing(fn (DocumentType $state) => $state->label()),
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
                self::verifyAction(),
                self::rejectAction(),
                EditAction::make()
                    ->mutateFormDataUsing(fn (array $data): array => self::stampVerification($data)),
                DeleteAction::make(),
            ])
            ->toolbarActions([]);
    }

    public static function statusColumn(): TextColumn
    {
        return TextColumn::make('status')
            ->badge()
            ->formatStateUsing(fn (DocumentStatus $state) => $state->label())
            ->color(fn (DocumentStatus $state) => $state->color())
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

    public static function verifyAction(): Action
    {
        return Action::make('verify')
            ->label('Verify')
            ->color('success')
            ->icon('heroicon-o-check-badge')
            ->visible(fn (CandidateDocument $record): bool => $record->status !== DocumentStatus::Verified && (bool) auth()->user()?->can('update', $record))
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
            ->visible(fn (CandidateDocument $record): bool => (! $isRefused($record) || blank($record->rejection_reason)) && (bool) auth()->user()?->can('update', $record))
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
