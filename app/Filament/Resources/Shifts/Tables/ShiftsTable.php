<?php

namespace App\Filament\Resources\Shifts\Tables;

use App\Enums\ShiftType;
use App\Filament\Actions\MasterDataLifecycleActions;
use App\Models\Shift;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;

class ShiftsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('code')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('timing')
                    ->state(fn (Shift $record): ?string => $record->timingLabel())
                    ->placeholder('Timings not set'),
                TextColumn::make('full_day_minutes')
                    ->label('Full day')
                    ->formatStateUsing(fn (int $state): string => round($state / 60, 1).' h')
                    ->toggleable(),
                TextColumn::make('break_minutes')
                    ->label('Break')
                    ->suffix(' min')
                    ->toggleable(),
                TextColumn::make('lifecycle_state')
                    ->label('Status')
                    ->badge()
                    ->state(fn (Shift $record): string => $record->lifecycleState())
                    ->color(fn (string $state): string => match ($state) {
                        'Active' => 'success',
                        'Inactive' => 'warning',
                        default => 'gray',
                    }),
            ])
            ->filters([
                SelectFilter::make('type')
                    ->options(ShiftType::options()),
                TrashedFilter::make(),
            ])
            ->recordActions([
                EditAction::make(),
                ...MasterDataLifecycleActions::all(),
            ])
            // Phase 8.6: no bulk archive/restore/delete — each change needs its own reason and in-use check.
            ->toolbarActions([]);
    }
}
