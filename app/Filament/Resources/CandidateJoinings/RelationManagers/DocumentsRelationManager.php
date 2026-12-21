<?php

namespace App\Filament\Resources\CandidateJoinings\RelationManagers;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Filament\Actions\OpenFileAction;
use App\Filament\Resources\Candidates\RelationManagers\DocumentsRelationManager as CandidateDocumentsRelationManager;
use App\Models\CandidateDocument;
use App\Models\CandidateJoining;
use App\Services\Tenancy\TenantStorage;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * All the documents of the person who is to join, those they gave before the joining too: each of them has to be verified
 * before the hand-over. A document added here belongs to the joining.
 */
class DocumentsRelationManager extends RelationManager
{
    protected static string $relationship = 'documents';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('document_type')
                    ->options(collect(DocumentType::cases())->mapWithKeys(fn (DocumentType $t) => [$t->value => $t->label()]))
                    ->required(),
                Select::make('status')
                    ->options(fn (?CandidateDocument $record): array => CandidateDocumentsRelationManager::statusOptions($record))
                    ->default(DocumentStatus::Submitted->value)
                    ->required(),
                FileUpload::make('file_path')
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
        /** @var CandidateJoining $joining */
        $joining = $this->getOwnerRecord();

        return $table
            ->query(fn (): Builder => CandidateDocument::query()->where('candidate_id', $joining->candidateApplication?->candidate_id)->latest('id'))
            ->recordTitleAttribute('document_type')
            ->columns([
                TextColumn::make('document_type')
                    ->badge()
                    ->formatStateUsing(fn (DocumentType $state) => $state->label()),
                CandidateDocumentsRelationManager::statusColumn(),
                TextColumn::make('remarks')
                    ->wrap()
                    ->placeholder('—'),
                TextColumn::make('verifiedBy.first_name')
                    ->label('Verified By')
                    ->formatStateUsing(fn ($record) => $record->verifiedBy?->fullName() ?? '—'),
            ])
            ->headerActions([
                CreateAction::make()
                    ->mutateFormDataUsing(fn (array $data): array => CandidateDocumentsRelationManager::stampVerification($data)),
            ])
            ->recordActions([
                OpenFileAction::make('file_path'),
                CandidateDocumentsRelationManager::verifyAction(),
                CandidateDocumentsRelationManager::rejectAction(),
                EditAction::make()
                    ->mutateFormDataUsing(fn (array $data): array => CandidateDocumentsRelationManager::stampVerification($data)),
            ])
            ->toolbarActions([]);
    }
}
