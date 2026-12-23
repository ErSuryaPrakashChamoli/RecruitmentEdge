<?php

namespace App\Filament\Resources\RecruiterIncentiveCalculations;

use App\Enums\IncentiveCalculationStatus;
use App\Filament\Resources\RecruiterIncentiveCalculations\Pages\ListRecruiterIncentiveCalculations;
use App\Filament\Resources\RecruiterIncentiveCalculations\Pages\ViewRecruiterIncentiveCalculation;
use App\Filament\Resources\RecruiterIncentiveCalculations\RelationManagers\AdjustmentsRelationManager;
use App\Filament\Resources\RecruiterIncentiveCalculations\RelationManagers\ApprovalsRelationManager;
use App\Filament\Resources\RecruiterIncentiveCalculations\RelationManagers\PaymentsRelationManager;
use App\Filament\Resources\RecruiterIncentiveCalculations\Schemas\RecruiterIncentiveCalculationForm;
use App\Filament\Resources\RecruiterIncentiveCalculations\Tables\RecruiterIncentiveCalculationsTable;
use App\Filament\Resources\RecruitmentIncentiveRules\RecruitmentIncentiveRuleResource;
use App\Models\RecruiterIncentiveCalculation;
use App\Models\User;
use App\Services\HierarchyService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * No create/edit pages: calculations come only from RecruiterIncentiveCalculator. This one
 * resource serves Calculations, Approval, and Statements from your nav list — filtering by status
 * and recruiter covers the "Statements" and "Approval" views without duplicating the table.
 */
class RecruiterIncentiveCalculationResource extends Resource
{
    protected static ?string $model = RecruiterIncentiveCalculation::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalculator;

    protected static string|UnitEnum|null $navigationGroup = 'Targets & Incentives';

    protected static ?int $navigationSort = 50;

    protected static ?string $navigationLabel = 'Incentive Calculations';

    protected static ?string $modelLabel = 'incentive calculation';

    public static function form(Schema $schema): Schema
    {
        return RecruiterIncentiveCalculationForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return RecruiterIncentiveCalculationsTable::configure($table);
    }

    /**
     * A transparent statement: who/what this is for, how the rule priced the occurrence (fixed rate,
     * or the slab matched on the recruiter's count / achievement % for the month), and the resulting
     * amount before/after adjustments. Adjustment-by-adjustment detail (including retroactive slab
     * top-ups) stays in the Adjustments relation manager tab.
     */
    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Recruiter & Candidate')
                ->columns(3)
                ->schema([
                    TextEntry::make('employee.first_name')->label('Recruiter')->formatStateUsing(fn ($record) => $record->employee->fullName()),
                    TextEntry::make('candidate.full_name')->label('Candidate'),
                    TextEntry::make('candidateApplication.application_code')->label('Application')->placeholder('—'),
                    TextEntry::make('period_start')->label('Period')->formatStateUsing(fn ($record) => $record->period_start->format('M Y')),
                ]),
            Section::make('Calculation')
                ->description(fn ($record): string => $record->hasPricingSnapshot()
                    ? 'How the rule priced this occurrence, exactly as applied, and the resulting amount.'
                    : 'Priced before pricing was recorded (Phase 8.6): the rule and slab shown are the current ones, which may have changed since.')
                ->columns(3)
                ->schema([
                    TextEntry::make('incentiveRule.name')
                        ->label('Rule')
                        ->state(fn ($record): string => $record->pricedRuleName())
                        ->url(fn ($record): ?string => $record->incentiveRule !== null && auth()->user()?->can('update', $record->incentiveRule)
                            ? RecruitmentIncentiveRuleResource::getUrl('edit', ['record' => $record->incentiveRule])
                            : null),
                    TextEntry::make('payout_type')
                        ->label('Payout Type')
                        ->state(fn ($record): string => $record->pricedPayoutLabel()),
                    TextEntry::make('slab_basis')
                        ->label('Slab Matched On')
                        ->state(fn ($record): ?string => $record->slabBasis() !== null ? $record->incentiveRule->formatSlabBasis($record->slabBasis()) : null)
                        ->placeholder('—'),
                    TextEntry::make('slab_band')
                        ->label('Slab Band')
                        ->state(fn ($record): ?string => $record->pricedBandLabel())
                        ->placeholder('—'),
                    TextEntry::make('slab_amount')->label('Slab Amount')->state(fn ($record): ?float => $record->pricedSlabAmount())->money()->placeholder('—'),
                    TextEntry::make('amount')->label('Calculated Amount')->money(),
                    TextEntry::make('effective_amount')->label('Effective Amount (after adjustments)')->state(fn ($record) => $record->effectiveAmount())->money(),
                ]),
            // Owner, 2026-12-22: what the hire's staying does to it (the rule's retention and attrition clauses).
            Section::make('Retention and attrition')
                ->visible(fn (RecruiterIncentiveCalculation $record): bool => $record->retention_due_at !== null
                    || $record->recovery_percent !== null
                    || $record->incentiveRule?->retentionSummary() !== null)
                ->columns(3)
                ->schema([
                    TextEntry::make('rule_terms')
                        ->label('Rule')
                        ->state(fn (RecruiterIncentiveCalculation $record): ?string => $record->incentiveRule?->retentionSummary())
                        ->placeholder('No retention period or attrition clause'),
                    TextEntry::make('retention_due_at')->label('Retention period ends')->date()->placeholder('—'),
                    TextEntry::make('hire_left')
                        ->label('Hire left')
                        ->state(fn (RecruiterIncentiveCalculation $record): ?string => $record->recovery_note
                            ?? (($waiting = $record->waitingSeparation()) !== null
                                ? "Separation {$waiting->reference} (left after {$waiting->days_served} days) is waiting for HumIQ's approval: the incentive is not approved or paid until then."
                                : null))
                        ->placeholder('Still employed, as far as RMS knows')
                        ->columnSpanFull(),
                    TextEntry::make('amount_to_recover')
                        ->label('To recover from the earner')
                        ->state(fn (RecruiterIncentiveCalculation $record): float => $record->amountToRecover())
                        ->money()
                        ->visible(fn (RecruiterIncentiveCalculation $record): bool => $record->amountToRecover() > 0),
                ]),
            Section::make('Status')
                ->schema([
                    TextEntry::make('status')->badge()->color(fn (IncentiveCalculationStatus $state) => $state->color()),
                ]),
        ]);
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        /** @var User $user */
        $user = Filament::auth()->user();

        $visibleIds = app(HierarchyService::class)->visibleEmployeeIdsFor($user);

        return $visibleIds === null ? $query : $query->whereIn('employee_id', $visibleIds);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getRelations(): array
    {
        return [
            ApprovalsRelationManager::class,
            AdjustmentsRelationManager::class,
            PaymentsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRecruiterIncentiveCalculations::route('/'),
            'view' => ViewRecruiterIncentiveCalculation::route('/{record}'),
        ];
    }
}
