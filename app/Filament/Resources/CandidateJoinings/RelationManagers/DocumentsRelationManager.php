<?php

namespace App\Filament\Resources\CandidateJoinings\RelationManagers;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Filament\Actions\OpenFileAction;
use App\Filament\Resources\Candidates\RelationManagers\DocumentsRelationManager as CandidateDocumentsRelationManager;
use App\Models\CandidateDocument;
use App\Services\Tenancy\TenantStorage;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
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
                    ->options(collect(DocumentStatus::cases())->mapWithKeys(fn (DocumentStatus $s) => [$s->value => $s->label()]))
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
        return $table
            ->recordTitleAttribute('document_type')
            ->columns([
                TextColumn::make('document_type')
                    ->badge()
                    ->formatStateUsing(fn (DocumentType $state) => $state->label()),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (DocumentStatus $state) => $state->label())
                    ->color(fn (DocumentStatus $state) => $state->color()),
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
                Action::make('verify')
                    ->label('Verify')
                    ->color('success')
                    ->icon('heroicon-o-check-badge')
                    ->visible(fn (CandidateDocument $record) => $record->status !== DocumentStatus::Verified)
                    ->action(function (CandidateDocument $record): void {
                        $record->update([
                            'status' => DocumentStatus::Verified,
                            'verified_by' => Filament::auth()->user()?->employee_id,
                            'verified_at' => now(),
                        ]);
                        Notification::make()->title('Document verified')->success()->send();
                    }),
                Action::make('rejectDocument')
                    ->label('Reject')
                    ->color('danger')
                    ->icon('heroicon-o-x-circle')
                    ->visible(fn (CandidateDocument $record) => $record->status !== DocumentStatus::Rejected)
                    ->requiresConfirmation()
                    ->action(fn (CandidateDocument $record) => $record->update(['status' => DocumentStatus::Rejected])),
                EditAction::make()
                    ->mutateFormDataUsing(fn (array $data): array => CandidateDocumentsRelationManager::stampVerification($data)),
            ])
            ->toolbarActions([]);
    }
}
