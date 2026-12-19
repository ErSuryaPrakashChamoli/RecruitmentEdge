<?php

namespace App\Filament\Resources\Shifts\Schemas;

use App\Enums\ShiftType;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class ShiftForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->placeholder('e.g. General Shift')
                    ->required()
                    ->maxLength(255),
                // Phase 8.6 (D8.6-007): the code identifies the record in history — set once.
                TextInput::make('code')
                    ->placeholder('e.g. GEN')
                    ->helperText('Use the same code as the shift has in HumIQ.')
                    ->required()
                    ->maxLength(32)
                    ->alphaDash()
                    ->scopedUnique(ignoreRecord: true)
                    ->disabledOn('edit'),
                Select::make('type')
                    ->options(ShiftType::options())
                    ->default(ShiftType::Fixed->value)
                    ->selectablePlaceholder(false)
                    ->required()
                    ->live()
                    ->columnSpanFull(),
                TimePicker::make('start_time')
                    ->label('Starts at')
                    ->required()
                    ->visible(self::isFixed(...)),
                TimePicker::make('end_time')
                    ->label('Ends at')
                    ->helperText('An end before the start is on the next day.')
                    ->required()
                    ->visible(self::isFixed(...)),
                TextInput::make('full_day_minutes')
                    ->label('Full day (minutes)')
                    ->integer()
                    ->minValue(1)
                    ->maxValue(1440)
                    ->default(480)
                    ->required(),
                TextInput::make('break_minutes')
                    ->label('Break (minutes)')
                    ->integer()
                    ->minValue(0)
                    ->maxValue(720)
                    ->default(60)
                    ->required(),
                // Status changes after creation are the Deactivate/Activate/Archive actions (with a reason).
                Toggle::make('is_active')
                    ->label('Active')
                    ->required()
                    ->default(true)
                    ->visibleOn('create'),
            ]);
    }

    private static function isFixed(Get $get): bool
    {
        $type = $get('type');

        return ($type instanceof ShiftType ? $type : ShiftType::tryFrom((string) $type)) !== ShiftType::Flexible;
    }
}
