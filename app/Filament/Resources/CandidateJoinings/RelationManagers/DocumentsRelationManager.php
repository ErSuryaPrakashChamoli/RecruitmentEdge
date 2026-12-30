<?php

namespace App\Filament\Resources\CandidateJoinings\RelationManagers;

use App\Enums\DocumentCategory;
use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Filament\Actions\OpenFileAction;
use App\Filament\Resources\Candidates\RelationManagers\DocumentsRelationManager as CandidateDocumentsRelationManager;
use App\Models\Candidate;
use App\Models\CandidateDocument;
use App\Models\CandidateJoining;
use App\Services\CandidateOnboardingService;
use App\Services\OnboardingSections;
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
                    ->options(fn (): array => DocumentCategory::typeOptions())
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
        $candidate = fn (): ?Candidate => $joining->candidateApplication?->candidate;

        return CandidateDocumentsRelationManager::grouped($table)
            ->description(fn (): ?string => self::stillMissing($joining))
            // No order of its own: it would come before the groups. Newest first within each is the default of every list.
            ->query(fn (): Builder => CandidateDocument::query()->where('candidate_id', $joining->candidateApplication?->candidate_id))
            ->recordTitleAttribute('document_type')
            ->columns([
                CandidateDocumentsRelationManager::typeColumn(),
                CandidateDocumentsRelationManager::statusColumn(),
                TextColumn::make('remarks')
                    ->wrap()
                    ->placeholder('—'),
                TextColumn::make('verifiedBy.first_name')
                    ->label('Verified By')
                    ->formatStateUsing(fn ($record) => $record->verifiedBy?->fullName() ?? '—'),
            ])
            ->headerActions([
                CandidateDocumentsRelationManager::sendBackAction($candidate),
                CandidateDocumentsRelationManager::downloadAllAction($candidate),
                CreateAction::make()
                    ->mutateFormDataUsing(fn (array $data): array => CandidateDocumentsRelationManager::stampVerification($data)),
            ])
            ->recordActions([
                OpenFileAction::make('file_path', 'View'),
                OpenFileAction::download(),
                CandidateDocumentsRelationManager::verifyAction(),
                CandidateDocumentsRelationManager::notCorrectAction(),
                CandidateDocumentsRelationManager::sortAction(),
                EditAction::make()
                    ->mutateFormDataUsing(fn (array $data): array => CandidateDocumentsRelationManager::stampVerification($data)),
            ])
            ->toolbarActions([]);
    }

    /**
     * What was sent back and has not come again, what the candidate has not given yet, and that this may be inside a file
     * nobody has sorted.
     */
    private static function stillMissing(CandidateJoining $joining): ?string
    {
        $candidate = $joining->candidateApplication?->candidate;
        $onboarding = app(CandidateOnboardingService::class);
        $missing = $candidate !== null && in_array(OnboardingSections::DOCUMENTS, $onboarding->requiredSections(), true)
            ? $onboarding->missing($candidate, [OnboardingSections::DOCUMENTS])[OnboardingSections::DOCUMENTS] ?? []
            : [];

        $awaited = $candidate !== null ? $onboarding->awaitedCopies($candidate) : [];
        $missing = array_diff($missing, array_map(fn (DocumentType $type): string => $type->category()->label(), $awaited));

        return implode(' ', array_filter([
            $awaited !== [] ? CandidateOnboardingService::awaitedLine($awaited) : null,
            $missing !== [] ? 'Still missing: '.implode(', ', $missing).'.' : null,
            $missing !== [] && $onboarding->filesToSort($joining) > 0
                ? 'They may be inside a file sent as "Resume" or "Other": open it, then use "Sort documents".' : null,
        ])) ?: null;
    }
}
