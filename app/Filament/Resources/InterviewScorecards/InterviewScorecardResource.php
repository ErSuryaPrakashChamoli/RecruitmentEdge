<?php

namespace App\Filament\Resources\InterviewScorecards;

use App\Filament\Resources\InterviewScorecards\Pages\CreateInterviewScorecard;
use App\Filament\Resources\InterviewScorecards\Pages\EditInterviewScorecard;
use App\Filament\Resources\InterviewScorecards\Pages\ListInterviewScorecards;
use App\Filament\Resources\InterviewScorecards\Pages\ViewInterviewScorecard;
use App\Filament\Resources\InterviewScorecards\Schemas\InterviewScorecardForm;
use App\Filament\Resources\InterviewScorecards\Tables\InterviewScorecardsTable;
use App\Models\InterviewScorecard;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use UnitEnum;

/**
 * Interview Ratings: the kinds of interview rounds, what each is rated on with which weightage, and the pass mark.
 * Saved through InterviewScorecardService.
 */
class InterviewScorecardResource extends Resource
{
    protected static ?string $model = InterviewScorecard::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedStar;

    protected static string|UnitEnum|null $navigationGroup = 'Templates & Setup';

    protected static ?int $navigationSort = 75;

    protected static ?string $navigationLabel = 'Interview Ratings';

    protected static ?string $breadcrumb = 'Interview Ratings';

    protected static ?string $modelLabel = 'round type';

    protected static ?string $slug = 'interview-ratings';

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return InterviewScorecardForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return InterviewScorecardsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListInterviewScorecards::route('/'),
            'create' => CreateInterviewScorecard::route('/create'),
            'view' => ViewInterviewScorecard::route('/{record}'),
            'edit' => EditInterviewScorecard::route('/{record}/edit'),
        ];
    }

    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return parent::getRecordRouteBindingEloquentQuery()
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }
}
