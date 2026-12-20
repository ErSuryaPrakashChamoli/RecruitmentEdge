<?php

namespace App\Filament\Resources\Departments\Schemas;

use App\Filament\Support\NameInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;

class DepartmentForm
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
                // Status changes after creation are the Deactivate/Activate/Archive actions (with a reason).
                Toggle::make('is_active')
                    ->label('Active')
                    ->required()
                    ->default(true)
                    ->visibleOn('create'),
            ]);
    }
}
