<?php

namespace App\Filament\Resources\HireSeparations;

use App\Filament\Resources\HireSeparations\Pages\CreateHireSeparation;
use App\Filament\Resources\HireSeparations\Pages\ListHireSeparations;
use App\Filament\Resources\HireSeparations\Pages\ViewHireSeparation;
use App\Filament\Resources\HireSeparations\Schemas\HireSeparationForm;
use App\Filament\Resources\HireSeparations\Schemas\HireSeparationInfolist;
use App\Filament\Resources\HireSeparations\Tables\HireSeparationsTable;
use App\Models\CandidateApplication;
use App\Models\HireSeparation;
use App\Models\User;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Separations of hires (owner, 2026-12-22): people who joined through RMS and have left, raised here (and sent to
 * HumIQ for approval) or in HumIQ. Scoped like applications: the recruiter's line and the hiring manager's line.
 */
class HireSeparationResource extends Resource
{
    protected static ?string $model = HireSeparation::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowRightStartOnRectangle;

    protected static string|UnitEnum|null $navigationGroup = 'Offer, Joining & Handover';

    protected static ?int $navigationSort = 30;

    protected static ?string $navigationLabel = 'Separations';

    protected static ?string $modelLabel = 'separation';

    protected static ?string $slug = 'hire-separations';

    public static function form(Schema $schema): Schema
    {
        return HireSeparationForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return HireSeparationInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return HireSeparationsTable::configure($table);
    }

    public static function getEloquentQuery(): Builder
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return parent::getEloquentQuery()->whereRaw('1 = 0');
        }

        return parent::getEloquentQuery()
            ->with(['candidate', 'candidateApplication.requisition', 'candidateApplication.recruiter', 'raisedBy'])
            ->whereIn('candidate_application_id', CandidateApplication::query()->visibleTo($user)->select('candidate_applications.id'));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListHireSeparations::route('/'),
            'create' => CreateHireSeparation::route('/create'),
            'view' => ViewHireSeparation::route('/{record}'),
        ];
    }
}
