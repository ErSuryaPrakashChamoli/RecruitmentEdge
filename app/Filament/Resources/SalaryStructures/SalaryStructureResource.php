<?php

namespace App\Filament\Resources\SalaryStructures;

use App\Filament\Resources\SalaryStructures\Pages\CreateSalaryStructure;
use App\Filament\Resources\SalaryStructures\Pages\EditSalaryStructure;
use App\Filament\Resources\SalaryStructures\Pages\ListSalaryStructures;
use App\Filament\Resources\SalaryStructures\Pages\ViewSalaryStructure;
use App\Filament\Resources\SalaryStructures\Schemas\SalaryStructureForm;
use App\Filament\Resources\SalaryStructures\Tables\SalaryStructuresTable;
use App\Models\SalaryStructure;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

class SalaryStructureResource extends Resource
{
    protected static ?string $model = SalaryStructure::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalculator;

    protected static string|UnitEnum|null $navigationGroup = 'Templates & Setup';

    protected static ?int $navigationSort = 22;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return SalaryStructureForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return SalaryStructuresTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSalaryStructures::route('/'),
            'create' => CreateSalaryStructure::route('/create'),
            'view' => ViewSalaryStructure::route('/{record}'),
            'edit' => EditSalaryStructure::route('/{record}/edit'),
        ];
    }
}
