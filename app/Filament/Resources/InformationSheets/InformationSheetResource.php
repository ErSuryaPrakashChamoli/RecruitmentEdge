<?php

namespace App\Filament\Resources\InformationSheets;

use App\Filament\Resources\InformationSheets\Pages\ListInformationSheets;
use App\Filament\Resources\InformationSheets\Pages\ViewInformationSheet;
use App\Filament\Resources\InformationSheets\Schemas\InformationSheetInfolist;
use App\Filament\Resources\InformationSheets\Tables\InformationSheetsTable;
use App\Models\CandidateInformationSheet;
use App\Models\User;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * The forms candidates fill in themselves from a recruiter's link. Nothing is typed in here: InformationSheetLinks sends
 * them and InformationSheetService takes them in.
 */
class InformationSheetResource extends Resource
{
    protected static ?string $model = CandidateInformationSheet::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static string|UnitEnum|null $navigationGroup = 'Candidates & Screening';

    protected static ?int $navigationSort = 15;

    protected static ?string $navigationLabel = 'Information Forms';

    protected static ?string $modelLabel = 'information form';

    protected static ?string $recordTitleAttribute = 'full_name';

    /** The candidate is what people search for; their form is on their page. */
    protected static bool $isGloballySearchable = false;

    public static function infolist(Schema $schema): Schema
    {
        return InformationSheetInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return InformationSheetsTable::configure($table);
    }

    public static function getEloquentQuery(): Builder
    {
        /** @var User $user */
        $user = Filament::auth()->user();

        return parent::getEloquentQuery()->visibleTo($user);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListInformationSheets::route('/'),
            'view' => ViewInformationSheet::route('/{record}'),
        ];
    }
}
