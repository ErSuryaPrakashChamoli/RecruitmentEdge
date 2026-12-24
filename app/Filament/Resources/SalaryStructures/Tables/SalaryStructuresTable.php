<?php

namespace App\Filament\Resources\SalaryStructures\Tables;

use App\Enums\PayBasis;
use App\Enums\StatutoryItem;
use App\Models\SalaryStructure;
use App\Services\ClientRegion;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class SalaryStructuresTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('pay_basis')
                    ->label('Pay')
                    ->badge()
                    ->formatStateUsing(fn (PayBasis $state): string => $state->label())
                    ->color(fn (PayBasis $state): string => $state === PayBasis::Commission ? 'warning' : 'gray'),
                TextColumn::make('used_for')
                    ->label('Used for')
                    ->wrap()
                    ->state(fn (SalaryStructure $record): string => $record->positionsLabel() ?? ($record->is_default ? 'Every other position' : 'Picked by hand')),
                TextColumn::make('made_of')
                    ->label('Made of')
                    ->wrap()
                    ->state(fn (SalaryStructure $record): string => implode(', ', array_column($record->components, 'name'))),
                TextColumn::make('given')
                    ->label('Statutory items')
                    ->badge()
                    ->color('gray')
                    ->visible(fn (): bool => ClientRegion::isIndia())
                    ->state(fn (SalaryStructure $record): array => array_values(array_map(
                        fn (StatutoryItem $item): string => $item->shortLabel(),
                        array_filter(StatutoryItem::cases(), fn (StatutoryItem $item): bool => $record->statutory[$item->value]['on'] ?? false),
                    )))
                    ->placeholder('None'),
                IconColumn::make('is_default')
                    ->label('Default')
                    ->boolean(),
                IconColumn::make('is_active')
                    ->label('In use')
                    ->boolean(),
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([])
            ->emptyStateHeading('No salary structure yet')
            ->emptyStateDescription('Add one and every offer works out its salary breakup from the CTC.')
            ->emptyStateIcon('heroicon-o-calculator');
    }
}
