<?php

namespace App\Filament\Resources\HireSeparations\Tables;

use App\Enums\HireSeparationAlert;
use App\Enums\HireSeparationSource;
use App\Enums\HireSeparationStatus;
use App\Models\HireSeparation;
use App\Services\Notices\StaffNotices;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class HireSeparationsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('alert')
                    ->label('Alert')
                    ->badge()
                    ->formatStateUsing(fn (HireSeparationAlert $state): string => $state->label())
                    ->color(fn (HireSeparationAlert $state): string => $state->color())
                    ->tooltip(fn (HireSeparation $record): string => $record->alert->description()),
                TextColumn::make('candidate.full_name')
                    ->label('Who left')
                    ->description(fn (HireSeparation $record): string => $record->reference)
                    ->searchable(),
                TextColumn::make('position')
                    ->label('Position')
                    ->state(fn (HireSeparation $record): string => StaffNotices::position($record->candidateApplication?->requisition)),
                TextColumn::make('candidateApplication.recruiter.first_name')
                    ->label('Recruiter')
                    ->formatStateUsing(fn (HireSeparation $record): string => $record->candidateApplication?->recruiter?->fullName() ?? '—'),
                TextColumn::make('joined_on')
                    ->label('Joined')
                    ->date()
                    ->sortable(),
                TextColumn::make('last_working_day')
                    ->label('Last working day')
                    ->date()
                    ->sortable(),
                TextColumn::make('days_served')
                    ->label('Days')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (HireSeparationStatus $state): string => $state->label())
                    ->color(fn (HireSeparationStatus $state): string => $state->color()),
                TextColumn::make('source')
                    ->label('Raised')
                    ->formatStateUsing(fn (HireSeparationSource $state): string => $state->label())
                    ->description(fn (HireSeparation $record): ?string => $record->raisedBy->name ?? $record->raised_by_name),
            ])
            ->filters([
                SelectFilter::make('alert')->label('Alert')->options(HireSeparationAlert::options()),
                SelectFilter::make('status')->label('Status')->options(HireSeparationStatus::options()),
                SelectFilter::make('source')->label('Raised')->options(collect(HireSeparationSource::cases())->mapWithKeys(fn (HireSeparationSource $case): array => [$case->value => $case->label()])->all()),
            ])
            ->recordActions([
                ViewAction::make(),
            ])
            ->emptyStateHeading('Nobody has left')
            ->emptyStateDescription('When a person who joined leaves, raise the separation here or on their joining. HumIQ\'s HR approves it, closes the employment and settles the full and final; an exit raised in HumIQ shows up here by itself.');
    }
}
