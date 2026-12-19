<?php

namespace App\Filament\Resources\RecruitmentRejectionReasons\Schemas;

use App\Enums\RejectionCategory;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;

class RecruitmentRejectionReasonForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->required()
                    ->maxLength(255),
                // Phase 8.6 (D8.6-007): the code identifies the record in history — set once.
                TextInput::make('code')
                    ->required()
                    ->maxLength(50)
                    ->scopedUnique(ignoreRecord: true)
                    ->disabledOn('edit'),
                Select::make('category')
                    ->options(collect(RejectionCategory::cases())->mapWithKeys(fn (RejectionCategory $c) => [$c->value => $c->label()]))
                    ->default(RejectionCategory::General)
                    ->required(),
                // Status changes after creation are the Deactivate/Activate/Archive actions (with a reason).
                Toggle::make('is_active')
                    ->label('Active')
                    ->required()
                    ->default(true)
                    ->visibleOn('create'),
            ]);
    }
}
