<?php

namespace App\Filament\Resources\Candidates;

use App\Filament\Resources\Candidates\Pages\CreateCandidate;
use App\Filament\Resources\Candidates\Pages\EditCandidate;
use App\Filament\Resources\Candidates\Pages\ListCandidates;
use App\Filament\Resources\Candidates\Pages\ViewCandidate;
use App\Filament\Resources\Candidates\RelationManagers\ApplicationsRelationManager;
use App\Filament\Resources\Candidates\RelationManagers\DocumentsRelationManager;
use App\Filament\Resources\Candidates\RelationManagers\DuplicateMatchesRelationManager;
use App\Filament\Resources\Candidates\RelationManagers\TalentPoolsRelationManager;
use App\Filament\Resources\Candidates\Schemas\CandidateForm;
use App\Filament\Resources\Candidates\Schemas\CandidateInfolist;
use App\Filament\Resources\Candidates\Tables\CandidatesTable;
use App\Models\Candidate;
use App\Models\User;
use App\Services\CandidateSearchTerm;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use UnitEnum;

class CandidateResource extends Resource
{
    protected static ?string $model = Candidate::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedIdentification;

    protected static string|UnitEnum|null $navigationGroup = '2 · Candidates & Screening';

    protected static ?int $navigationSort = 10;

    protected static ?string $navigationLabel = 'Candidates';

    protected static ?string $recordTitleAttribute = 'full_name';

    public static function form(Schema $schema): Schema
    {
        return CandidateForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return CandidatesTable::configure($table);
    }

    public static function infolist(Schema $schema): Schema
    {
        return CandidateInfolist::configure($schema);
    }

    /**
     * A candidate isn't owned by one recruiter — scope by whether any of their applications'
     * recruiters fall in the viewer's hierarchy. See CandidatePolicy for the single-record check.
     */
    public static function getEloquentQuery(): Builder
    {
        /** @var User $user */
        $user = Filament::auth()->user();

        return parent::getEloquentQuery()->visibleTo($user);
    }

    public static function getRelations(): array
    {
        return [
            ApplicationsRelationManager::class,
            DocumentsRelationManager::class,
            DuplicateMatchesRelationManager::class,
            TalentPoolsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCandidates::route('/'),
            'create' => CreateCandidate::route('/create'),
            'view' => ViewCandidate::route('/{record}'),
            'edit' => EditCandidate::route('/{record}/edit'),
        ];
    }

    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return parent::getRecordRouteBindingEloquentQuery()
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }

    /**
     * Powers the panel's global search (Cmd/Ctrl+K) — inherits hierarchy scoping for free since it
     * builds on getEloquentQuery() by default (see getGlobalSearchEloquentQuery() below).
     *
     * @return array<int, string>
     */
    public static function getGloballySearchableAttributes(): array
    {
        return ['candidate_code', 'full_name', 'mobile', 'email'];
    }

    public static function getGlobalSearchResultTitle(Model $record): string
    {
        return $record->full_name;
    }

    /**
     * @return array<string, string>
     */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return [
            'Code' => $record->candidate_code,
            'Source' => $record->source?->name ?? '—',
        ];
    }

    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return parent::getGlobalSearchEloquentQuery()->with('source');
    }

    /**
     * Phase 8.9 (P89-PERF-003): a complete email, mobile number or candidate code is an exact,
     * indexed lookup (CandidateSearchTerm); any other term keeps Filament's substring search.
     */
    protected static function applyGlobalSearchAttributeConstraints(Builder $query, string $search): void
    {
        if (CandidateSearchTerm::applyExact($query, $search)) {
            return;
        }

        parent::applyGlobalSearchAttributeConstraints($query, $search);
    }
}
