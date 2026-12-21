<?php

namespace App\Filament\Resources\InterviewScorecards\Tables;

use App\Filament\Actions\MasterDataLifecycleActions;
use App\Filament\Concerns\GuardsDomainExceptions;
use App\Models\InterviewScorecard;
use App\Services\InterviewRatings\InterviewRatingService;
use App\Services\InterviewRatings\InterviewScorecardService;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;

class InterviewScorecardsTable
{
    use GuardsDomainExceptions;

    public static function configure(Table $table): Table
    {
        return $table
            ->heading(function (): string {
                $passPercent = app(InterviewRatingService::class)->passPercent();

                return $passPercent > 0 ? "Pass mark: {$passPercent}%" : 'No pass mark set';
            })
            ->description(fn (): string => app(InterviewRatingService::class)->passPercent() > 0
                ? 'A candidate whose interview rating is below it cannot go ahead.'
                : 'Candidates are rated, but a low rating does not stop anyone yet.')
            ->defaultSort('sort_order')
            ->columns([
                TextColumn::make('name')
                    ->label('Round type')
                    ->description(fn (InterviewScorecard $record): ?string => $record->is_default ? 'Default: used when no round type is chosen' : null)
                    ->searchable()
                    ->sortable(),
                TextColumn::make('factors')
                    ->label('Rated on')
                    ->state(fn (InterviewScorecard $record): string => $record->factorSummary())
                    ->wrap(),
                TextColumn::make('weight')
                    ->label('Weightage in final rating')
                    ->sortable(),
                TextColumn::make('pass_percent')
                    ->label('Minimum')
                    ->suffix('%')
                    ->placeholder('—'),
                TextColumn::make('lifecycle_state')
                    ->label('Status')
                    ->badge()
                    ->state(fn (InterviewScorecard $record): string => $record->lifecycleState())
                    ->color(fn (string $state): string => match ($state) {
                        'Active' => 'success',
                        'Inactive' => 'warning',
                        default => 'gray',
                    }),
            ])
            ->filters([
                TrashedFilter::make(),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('makeDefault')
                    ->label('Make default')
                    ->icon('heroicon-o-check-badge')
                    ->color('gray')
                    ->requiresConfirmation()
                    ->modalDescription('Interviews scheduled without a round type will be rated on this one.')
                    ->visible(fn (InterviewScorecard $record): bool => ! $record->is_default && $record->is_active && ! $record->trashed() && (bool) auth()->user()?->can('update', $record))
                    ->action(function (InterviewScorecard $record): void {
                        self::guarded('Not changed', fn () => app(InterviewScorecardService::class)->makeDefault(auth()->user(), $record));

                        Notification::make()->title("{$record->name} is now the default")->success()->send();
                    }),
                ...MasterDataLifecycleActions::all(),
            ])
            ->toolbarActions([]);
    }
}
