<?php

namespace App\Filament\Resources\RecruitmentCosts\Schemas;

use App\Enums\RecruitmentCostStatus;
use App\Enums\RecruitmentCostType;
use App\Filament\Support\ActiveMasterDataOptions;
use App\Filament\Support\AmountInput;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class RecruitmentCostForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('cost_type')
                    ->options(collect(RecruitmentCostType::cases())->mapWithKeys(fn (RecruitmentCostType $t) => [$t->value => $t->label()]))
                    ->required(),
                Select::make('campaign_id')
                    ->label('Recruitment campaign')
                    ->relationship('recruitmentCampaign', 'name')
                    ->searchable()
                    ->preload(),
                TextInput::make('campaign')
                    ->label('Campaign note (optional)'),
                AmountInput::make('amount')
                    ->required(),
                Select::make('status')
                    ->options(collect(RecruitmentCostStatus::cases())->mapWithKeys(fn (RecruitmentCostStatus $s) => [$s->value => $s->label()]))
                    ->default(RecruitmentCostStatus::Draft)
                    ->required(),
                DatePicker::make('incurred_on')
                    ->default(now())
                    ->required(),
                Select::make('source_id')
                    ->label('Source (optional)')
                    ->relationship('source', 'name', ActiveMasterDataOptions::scope('source_id'))
                    ->searchable()
                    ->preload(),
                Select::make('requisition_id')
                    ->label('Requisition (optional)')
                    ->relationship('requisition', 'code')
                    ->searchable()
                    ->preload(),
                Select::make('department_id')
                    ->label('Department (optional)')
                    ->relationship('department', 'name', ActiveMasterDataOptions::scope('department_id'))
                    ->searchable()
                    ->preload(),
                Select::make('location_id')
                    ->label('Location (optional)')
                    ->relationship('location', 'name', ActiveMasterDataOptions::scope('location_id'))
                    ->searchable()
                    ->preload(),
                Textarea::make('remarks')
                    ->columnSpanFull(),
            ]);
    }
}
