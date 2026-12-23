<?php

namespace App\Filament\Resources\RecruiterIncentiveCalculations\Tables;

use App\Enums\IncentiveBeneficiary;
use App\Enums\IncentiveCalculationStatus;
use App\Filament\Exports\RecruiterIncentiveCalculationExporter;
use App\Filament\Resources\RecruiterIncentiveCalculations\Actions\IncentiveLifecycleActions;
use App\Filament\Support\AmountInput;
use App\Models\RecruiterIncentiveCalculation;
use App\Models\RecruitmentIncentiveRule;
use App\Services\IncentiveApprovalService;
use Filament\Actions\Action;
use Filament\Actions\ExportAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class RecruiterIncentiveCalculationsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withAdjustmentTotal())
            ->columns([
                TextColumn::make('employee.first_name')
                    ->label('Payee')
                    ->formatStateUsing(fn ($record) => $record->employee->fullName())
                    ->searchable(['first_name', 'last_name']),
                TextColumn::make('beneficiary_type')
                    ->label('Type')
                    ->badge()
                    ->color(fn (IncentiveBeneficiary $state): string => $state === IncentiveBeneficiary::EmployeeReferrer ? 'info' : 'gray')
                    ->formatStateUsing(fn (IncentiveBeneficiary $state): string => $state->label()),
                TextColumn::make('candidate.full_name')
                    ->label('Candidate')
                    ->searchable(),
                TextColumn::make('incentiveRule.name')
                    ->label('Rule')
                    ->searchable(),
                TextColumn::make('period_start')
                    ->label('Period')
                    ->formatStateUsing(fn ($record) => $record->period_start->format('M Y')),
                TextColumn::make('achievement')
                    ->formatStateUsing(fn (?string $state) => $state !== null ? number_format((float) $state, 1).'%' : '—'),
                TextColumn::make('amount')
                    ->money(),
                TextColumn::make('effective_amount')
                    ->label('Effective')
                    ->state(fn (RecruiterIncentiveCalculation $record) => $record->effectiveAmount())
                    ->money(),
                TextColumn::make('recovery_percent')
                    ->label('Hire left')
                    ->formatStateUsing(fn (?string $state): string => RecruitmentIncentiveRule::formatPercent((float) $state).'% taken back')
                    ->color('danger')
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (IncentiveCalculationStatus $state) => $state->label())
                    ->color(fn (IncentiveCalculationStatus $state) => $state->color()),
            ])
            ->defaultSort('calculated_at', 'desc')
            ->filters([
                SelectFilter::make('beneficiary_type')
                    ->label('Type')
                    ->options(IncentiveBeneficiary::options()),
                SelectFilter::make('status')
                    ->options(collect(IncentiveCalculationStatus::cases())->mapWithKeys(fn (IncentiveCalculationStatus $s) => [$s->value => $s->label()])),
            ])
            ->recordActions([
                ViewAction::make(),
                ...IncentiveLifecycleActions::make(),
                self::adjustAction(),
            ])
            ->toolbarActions([
                // Phase 8.8 (SEC-88-15): the export carries incentive amounts — pay needs compensation.view.
                ExportAction::make()
                    ->exporter(RecruiterIncentiveCalculationExporter::class)
                    ->visible(fn (): bool => (bool) auth()->user()?->can('reports.export') && (bool) auth()->user()?->can('compensation.view')), ])
            ->emptyStateHeading('No incentive calculations yet')
            ->emptyStateDescription('Calculations are generated automatically when a candidate joins.')
            ->emptyStateIcon('heroicon-o-banknotes');
    }

    private static function adjustAction(): Action
    {
        return Action::make('adjust')
            ->label('Adjust')
            ->color('warning')
            ->icon('heroicon-o-pencil-square')
            ->visible(fn (RecruiterIncentiveCalculation $record): bool => (bool) auth()->user()?->can('adjust', $record))
            ->schema([
                AmountInput::make('amount_delta')
                    ->label('Amount Change (+/-)')
                    ->required(),
                Textarea::make('reason')
                    ->required(),
            ])
            ->action(function (RecruiterIncentiveCalculation $record, array $data): void {
                app(IncentiveApprovalService::class)->adjust($record, (float) $data['amount_delta'], $data['reason'], auth()->user()?->employee);
                Notification::make()->title('Adjustment recorded')->success()->send();
            });
    }
}
