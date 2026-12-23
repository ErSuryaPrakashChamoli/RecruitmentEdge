<?php

namespace App\Filament\Resources\OfferLetterTemplates\Tables;

use App\Enums\OfferLetterTemplateFormat;
use App\Enums\OfferLetterType;
use App\Filament\Resources\OfferLetterTemplates\Actions\OfferLetterTemplateActions;
use App\Models\OfferLetterTemplate;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class OfferLetterTemplatesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable()
                    ->description(fn (OfferLetterTemplate $record): ?string => $record->is_system ? 'Standard template — cannot be deleted' : null),
                TextColumn::make('letter_type')
                    ->label('Type')
                    ->badge()
                    ->formatStateUsing(fn (OfferLetterType $state): string => $state->label())
                    ->color(fn (OfferLetterType $state): string => $state === OfferLetterType::Consultant ? 'warning' : 'gray'),
                TextColumn::make('format')
                    ->badge()
                    ->color(fn (OfferLetterTemplateFormat $state): string => $state === OfferLetterTemplateFormat::Word ? 'info' : 'gray')
                    ->formatStateUsing(fn (OfferLetterTemplateFormat $state): string => $state === OfferLetterTemplateFormat::Word ? 'Word file' : 'Rich text'),
                TextColumn::make('used_for')
                    ->label('Used for')
                    ->wrap()
                    ->state(fn (OfferLetterTemplate $record): string => $record->positionsLabel() ?? ($record->is_default ? 'Every other position' : 'Picked by hand')),
                IconColumn::make('is_default')
                    ->label('Default')
                    ->boolean(),
                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean(),
                TextColumn::make('offers_count')
                    ->label('Offers using it')
                    ->counts('offers'),
                TextColumn::make('updated_at')
                    ->label('Last updated')
                    ->since()
                    ->sortable(),
            ])
            ->recordActions([
                OfferLetterTemplateActions::downloadWordFile(),
                OfferLetterTemplateActions::uploadWordFile(),
                EditAction::make(),
            ])
            ->toolbarActions([])
            ->emptyStateHeading('No offer letter templates yet')
            ->emptyStateDescription('Offers use the built-in letter until a template exists.')
            ->emptyStateIcon('heroicon-o-document-text');
    }
}
