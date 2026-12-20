<?php

namespace App\Filament\Resources\Locations\Schemas;

use App\Filament\Support\NameInput;
use App\Filament\Support\ProfileOptionSelect;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;

class LocationForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                NameInput::make('name')
                    ->words()
                    ->required(),
                // Phase 8.6 (D8.6-007): the code identifies the record in history — set once.
                TextInput::make('code')
                    ->required()
                    ->maxLength(50)
                    ->scopedUnique(ignoreRecord: true)
                    ->disabledOn('edit'),
                ...ProfileOptionSelect::place(),
                // Status changes after creation are the Deactivate/Activate/Archive actions (with a reason).
                Toggle::make('is_active')
                    ->label('Active')
                    ->required()
                    ->default(true)
                    ->visibleOn('create'),
            ]);
    }
}
