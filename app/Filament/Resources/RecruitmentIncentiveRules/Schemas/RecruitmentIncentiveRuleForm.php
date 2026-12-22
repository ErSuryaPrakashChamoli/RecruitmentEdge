<?php

namespace App\Filament\Resources\RecruitmentIncentiveRules\Schemas;

use App\Enums\EmploymentType;
use App\Enums\IncentivePayoutType;
use App\Enums\IncentiveSlabUpgradeMode;
use App\Enums\IncentiveTriggerEvent;
use App\Enums\TargetMetric;
use App\Filament\Support\ActiveMasterDataOptions;
use App\Filament\Support\AmountInput;
use App\Models\Employee;
use App\Models\RecruitmentIncentiveRule;
use Closure;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class RecruitmentIncentiveRuleForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                TextInput::make('name')
                    ->required()
                    ->maxLength(255),
                Section::make('Trigger')
                    ->disabled(fn (?RecruitmentIncentiveRule $record): bool => (bool) $record?->isUsed())
                    ->description(fn (?RecruitmentIncentiveRule $record): ?string => $record?->isUsed() ? 'Locked: this rule has priced incentives. End it and create a new rule for new terms.' : null)
                    ->columns(2)
                    ->schema([
                        Select::make('trigger_event')
                            ->options(collect(IncentiveTriggerEvent::cases())->mapWithKeys(fn (IncentiveTriggerEvent $e) => [$e->value => $e->label()]))
                            ->required()
                            ->helperText('Only "On Joining" rules are calculated automatically today; other triggers require the manual "Calculate Incentives" action.'),
                    ]),
                Section::make('Payout')
                    ->disabled(fn (?RecruitmentIncentiveRule $record): bool => (bool) $record?->isUsed())
                    ->description(fn (?RecruitmentIncentiveRule $record): ?string => $record?->isUsed() ? 'Locked: this rule has priced incentives. End it and create a new rule for new terms.' : null)
                    ->description('How much each occurrence of the trigger (for example, each joining) pays. Slab rates are added in the Slabs table below once the rule is saved.')
                    ->columns(2)
                    ->schema([
                        Radio::make('payout_type')
                            ->label('Payout type')
                            ->options(collect(IncentivePayoutType::cases())->mapWithKeys(fn (IncentivePayoutType $type) => [$type->value => $type->label()]))
                            ->descriptions(collect(IncentivePayoutType::cases())->mapWithKeys(fn (IncentivePayoutType $type) => [$type->value => $type->description()]))
                            ->default(IncentivePayoutType::SlabByAchievement->value)
                            ->required()
                            ->live(),
                        Radio::make('slab_upgrade_mode')
                            ->label('When a higher slab is reached, pay the higher rate on')
                            ->options(collect(IncentiveSlabUpgradeMode::cases())->mapWithKeys(fn (IncentiveSlabUpgradeMode $mode) => [$mode->value => $mode->label()]))
                            ->descriptions(collect(IncentiveSlabUpgradeMode::cases())->mapWithKeys(fn (IncentiveSlabUpgradeMode $mode) => [$mode->value => $mode->description()]))
                            ->default(IncentiveSlabUpgradeMode::Incremental->value)
                            ->required(fn (Get $get): bool => self::payoutType($get)?->usesSlabs() ?? false)
                            ->visible(fn (Get $get): bool => self::payoutType($get)?->usesSlabs() ?? false),
                        AmountInput::make('fixed_amount')
                            ->label('Amount per occurrence')
                            ->minValue(0.01)
                            ->required(fn (Get $get): bool => self::payoutType($get) === IncentivePayoutType::Fixed)
                            ->visible(fn (Get $get): bool => self::payoutType($get) === IncentivePayoutType::Fixed),
                        Select::make('achievement_metric')
                            ->label('Achievement metric')
                            ->options(collect(TargetMetric::cases())->mapWithKeys(fn (TargetMetric $m) => [$m->value => $m->label()]))
                            ->helperText('Slabs are matched against the recruiter\'s achievement % on this metric for the month.')
                            ->required(fn (Get $get): bool => self::payoutType($get) === IncentivePayoutType::SlabByAchievement)
                            ->visible(fn (Get $get): bool => self::payoutType($get) === IncentivePayoutType::SlabByAchievement),
                    ]),
                self::retentionAndAttrition(),
                Section::make('Scope')
                    ->disabled(fn (?RecruitmentIncentiveRule $record): bool => (bool) $record?->isUsed())
                    ->description(fn (?RecruitmentIncentiveRule $record): ?string => $record?->isUsed() ? 'Locked: this rule has priced incentives. End it and create a new rule for new terms.' : null)
                    ->description('Leave every field blank to apply this rule to everyone.')
                    ->columns(3)
                    ->schema([
                        Select::make('employee_id')
                            ->label('Recruiter')
                            ->relationship('employee', 'first_name')
                            ->getOptionLabelFromRecordUsing(fn (Employee $record) => $record->fullName())
                            ->searchable()
                            ->preload(),
                        Select::make('department_id')
                            ->relationship('department', 'name', ActiveMasterDataOptions::scope('department_id'))
                            ->searchable()
                            ->preload(),
                        Select::make('designation_id')
                            ->relationship('designation', 'name', ActiveMasterDataOptions::scope('designation_id'))
                            ->searchable()
                            ->preload(),
                        Select::make('location_id')
                            ->relationship('location', 'name', ActiveMasterDataOptions::scope('location_id'))
                            ->helperText('Matched against the recruiter\'s own location.')
                            ->searchable()
                            ->preload(),
                        Select::make('employment_type')
                            ->options(collect(EmploymentType::cases())->mapWithKeys(fn (EmploymentType $t) => [$t->value => $t->label()])),
                    ]),
                Section::make('Effective Period')
                    ->columns(2)
                    ->schema([
                        DatePicker::make('effective_from')
                            ->disabled(fn (?RecruitmentIncentiveRule $record): bool => (bool) $record?->isUsed())
                            ->default(now())
                            ->required(),
                        DatePicker::make('effective_to')
                            ->afterOrEqual('effective_from'),
                    ]),
                Toggle::make('is_active')
                    ->label('Active')
                    ->default(true)
                    ->required(),
            ]);
    }

    /**
     * Owner, 2026-12-22: besides how many joinings, what the hire's staying is worth. The retention period holds the
     * incentive and takes it all back from a hire who leaves inside it; attrition clauses take a share back from a
     * hire who leaves later, even once paid. Applied when the separation is confirmed (RMS, or HumIQ's approval) and
     * given back if it is withdrawn; see IncentiveAttritionService.
     */
    private static function retentionAndAttrition(): Section
    {
        return Section::make('Retention and attrition')
            ->disabled(fn (?RecruitmentIncentiveRule $record): bool => (bool) $record?->isUsed())
            ->description(fn (?RecruitmentIncentiveRule $record): string => $record?->isUsed()
                ? 'Locked: this rule has priced incentives. End it and create a new rule for new terms.'
                : 'What happens to the incentive when the hire leaves. It applies once the separation is recorded in RMS or approved in HumIQ, and is given back if the separation is withdrawn.')
            ->columns(1)
            ->schema([
                TextInput::make('retention_days')
                    ->label('Retention period (days)')
                    ->integer()
                    ->minValue(1)
                    ->maxValue(3650)
                    ->live(onBlur: true)
                    ->helperText('The incentive waits in "Calculated" until the hire has worked this many days. A hire who leaves earlier earns nothing: the whole incentive is taken back. Leave blank for no retention period.'),
                Repeater::make('attrition_clauses')
                    ->label('Attrition clauses')
                    ->helperText('After the retention period. A hire who leaves before completing the days given takes back this share of the incentive, even once it was paid (the payer is told what to recover). The shortest period the hire did not complete applies.')
                    ->addActionLabel('Add an attrition clause')
                    ->reorderable(false)
                    ->defaultItems(0)
                    ->table([TableColumn::make('Leaves before completing (days)')->markAsRequired(), TableColumn::make('Take back')->markAsRequired()])
                    ->compact()
                    ->schema([
                        TextInput::make('days')->label('Leaves before completing (days)')->integer()->minValue(1)->maxValue(3650)->required(),
                        TextInput::make('percent')->label('Take back')->numeric()->minValue(0.01)->maxValue(100)->suffix('%')->required(),
                    ])
                    ->rules([
                        fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                            $violation = RecruitmentIncentiveRule::attritionClauseViolation(filled($get('retention_days')) ? (int) $get('retention_days') : null, $value);

                            if ($violation !== null) {
                                $fail($violation);
                            }
                        },
                    ]),
            ]);
    }

    /**
     * The form state holds either the enum (a loaded record) or its raw value (a user's choice).
     */
    private static function payoutType(Get $get): ?IncentivePayoutType
    {
        $state = $get('payout_type');

        return $state instanceof IncentivePayoutType ? $state : IncentivePayoutType::tryFrom((string) $state);
    }
}
