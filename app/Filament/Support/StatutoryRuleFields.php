<?php

namespace App\Filament\Support;

use App\Enums\StatutoryItem;
use App\Services\Salary\StatutoryRules;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;

/**
 * The figures of a statutory rule as an administrator types them: percentages instead of fractions, slabs row by row.
 * state() turns a rule into the form, parameters() turns the form back into a rule.
 */
class StatutoryRuleFields
{
    /**
     * The rates typed as a percentage, by rule.
     *
     * @var array<string, array<string, string>>
     */
    private const array RATES = [
        'pf' => ['employee_rate' => 'Employee', 'employer_rate' => 'Company', 'edli_rate' => 'Insurance (EDLI)', 'admin_rate' => 'Administration'],
        'esi' => ['employee_rate' => 'Employee', 'employer_rate' => 'Company'],
        'gratuity' => ['rate' => 'Of monthly wages'],
        'bonus' => ['minimum_rate' => 'At least, of the wages', 'maximum_rate' => 'At most, of the wages'],
        StatutoryRules::WAGES => ['share' => 'Allowances may be at most'],
        StatutoryRules::INCOME_TAX => ['cess_rate' => 'Health and education cess'],
        'lwf' => ['employee_rate' => 'Employee'],
    ];

    /**
     * @var array<string, array<string, string>>
     */
    private const array AMOUNTS = [
        'pf' => ['wage_ceiling' => 'Wage limit a month', 'edli_wage_ceiling' => 'Wage limit for insurance'],
        'esi' => ['wage_ceiling' => 'Wage limit a month', 'disability_wage_ceiling' => 'Wage limit with a disability', 'employee_exempt_daily_average_wage' => 'No own share up to, a day'],
        'bonus' => ['eligibility_ceiling' => 'Due on wages up to', 'calculation_ceiling' => 'Counted on wages up to', 'minimum_amount' => 'At least, a year'],
        StatutoryRules::INCOME_TAX => ['standard_deduction' => 'Standard deduction a year', 'rebate_upto' => 'Nothing due on income up to', 'rebate_max' => 'Rebate at most'],
    ];

    /**
     * @return array<int, Component>
     */
    public static function make(string $code): array
    {
        return match ($code) {
            StatutoryItem::ProfessionalTax->value => self::professionalTax(),
            StatutoryItem::LabourWelfareFund->value => self::labourWelfareFund(),
            default => [Grid::make(['default' => 1, 'md' => 2])->schema([
                ...array_map(fn (string $rate, string $label): TextInput => self::percent($rate, $label)->required(), array_keys(self::RATES[$code]), self::RATES[$code]),
                ...array_map(fn (string $amount, string $label): AmountInput => AmountInput::make($amount)->label($label)->minValue(0)->required(), array_keys(self::AMOUNTS[$code] ?? []), self::AMOUNTS[$code] ?? []),
                ...($code === StatutoryRules::INCOME_TAX ? [self::slabFields('slabs', 'Slabs of the new tax regime, on a year\'s income', byRate: true)->columnSpanFull()] : []),
            ])],
        };
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    public static function state(string $code, array $parameters, bool $levied): array
    {
        $state = [...$parameters, 'levied' => $levied];

        foreach (array_keys(self::RATES[$code] ?? []) as $rate) {
            $state[$rate] = isset($parameters[$rate]) ? round((float) $parameters[$rate] * 100, 4) : null;
        }

        if ($code === StatutoryRules::INCOME_TAX) {
            $state['slabs'] = self::rows(array_map(fn (array $slab): array => [$slab[0], round((float) $slab[1] * 100, 4)], $parameters['slabs'] ?? [[null, null]]));
        }

        if ($code === StatutoryItem::ProfessionalTax->value) {
            $special = (array) ($parameters['month_slabs'] ?? []);
            $state['basis'] = $parameters['basis'] ?? 'monthly';
            $state['slabs'] = self::rows($parameters['slabs'] ?? [[null, null]]);
            $state['special_month'] = array_key_first($special);
            $state['special_slabs'] = self::rows(reset($special) ?: [[null, null]]);
            $state['min_annual_salary'] = is_array($parameters['min_annual_salary'] ?? null) ? $parameters['min_annual_salary']['new'] : $parameters['min_annual_salary'] ?? null;
        }

        if ($code === StatutoryItem::LabourWelfareFund->value) {
            $state['by'] = match (true) {
                isset($parameters['slabs']) => 'bands',
                isset($parameters['employee_rate']) => 'percent',
                default => 'amount',
            };
            $state['bands'] = array_map(fn (array $band): array => ['up_to' => $band[0], 'employee' => $band[1] ?? 0, 'employer' => $band[2] ?? 0], array_values((array) ($parameters['slabs'] ?? [[null, null, null]])));
        }

        return $state;
    }

    /**
     * @param  array<string, mixed>  $data  what was typed
     * @param  array<string, mixed>  $current  the rule so far: what the form does not ask for, or nobody changed, is carried over
     * @return array<string, mixed>
     */
    public static function parameters(string $code, array $data, array $current): array
    {
        $filled = fn (array $fields): array => array_map(floatval(...), array_filter(array_intersect_key($data, array_flip($fields)), is_numeric(...)));
        $rates = $filled(array_keys(self::RATES[$code] ?? []));

        foreach ($rates as $rate => $percent) {
            // One nobody touched keeps its own value: a twelfth, not the 8.3333% it is shown as.
            $rates[$rate] = is_numeric($current[$rate] ?? null) && round((float) $current[$rate] * 100, 4) === $percent ? (float) $current[$rate] : round($percent / 100, 8);
        }

        if ($code === StatutoryItem::ProfessionalTax->value) {
            if (! ($data['levied'] ?? true)) {
                return [StatutoryRules::LEVIED => false];
            }

            return array_filter([
                StatutoryRules::LEVIED => true,
                'basis' => $data['basis'] ?? 'monthly',
                'slabs' => self::slabs($data['slabs'] ?? []),
                'month_slabs' => filled($data['special_month'] ?? null) ? [(int) $data['special_month'] => self::slabs($data['special_slabs'] ?? [])] : null,
                'deduction_months' => array_map(intval(...), $data['deduction_months'] ?? []) ?: null,
                ...$filled(['february_amount', 'march_amount', 'female_exempt_upto', 'min_annual_salary', 'exempt_above_age', ...(filled($data['exempt_above_age'] ?? null) ? ['exempt_max_annual_income'] : [])]),
            ], fn (mixed $value): bool => $value !== null);
        }

        if ($code === StatutoryItem::LabourWelfareFund->value) {
            if (! ($data['levied'] ?? true)) {
                return [StatutoryRules::LEVIED => false];
            }

            return [
                StatutoryRules::LEVIED => true,
                'months' => array_map(intval(...), $data['months'] ?? []),
                ...match ($data['by'] ?? 'amount') {
                    'percent' => [...$rates, ...$filled(['employee_cap', 'employer_multiplier'])],
                    'bands' => ['slabs' => array_map(fn (array $band): array => [is_numeric($band['up_to'] ?? null) ? (float) $band['up_to'] : null, (float) ($band['employee'] ?? 0), (float) ($band['employer'] ?? 0)], array_values($data['bands'] ?? []))],
                    default => $filled(['employee_amount', 'employer_amount']),
                },
                ...$filled(['wage_floor', 'wage_ceiling']),
            ];
        }

        return [
            ...$current,
            ...$rates,
            ...$filled(array_keys(self::AMOUNTS[$code] ?? [])),
            ...($code === StatutoryRules::INCOME_TAX ? ['slabs' => array_map(fn (array $slab): array => [$slab[0], round($slab[1] / 100, 8)], self::slabs($data['slabs'] ?? []))] : []),
        ];
    }

    /**
     * @return array<int, Component>
     */
    private static function professionalTax(): array
    {
        $levied = fn (Get $get): bool => (bool) $get('levied');

        return [
            Toggle::make('levied')->label('This state levies professional tax')->live(),
            Grid::make(['default' => 1, 'md' => 2])->visible($levied)->schema([
                Select::make('basis')
                    ->label('The slabs are for the pay of')
                    ->options(['monthly' => 'A month', 'half_yearly' => 'Half a year', 'annual' => 'A year'])
                    ->selectablePlaceholder(false)
                    ->required()
                    ->live(),
                Select::make('deduction_months')->label('Taken in')->options(self::monthOptions())->multiple()->placeholder('Every month'),
                self::slabFields('slabs', 'Slabs')->columnSpanFull(),
                AmountInput::make('february_amount')->label('February amount for the highest slab')->minValue(0)->placeholder('Same as other months')->visible(fn (Get $get): bool => $get('basis') === 'monthly'),
                AmountInput::make('march_amount')->label('March amount for the highest slab')->minValue(0)->placeholder('Same as other months')->visible(fn (Get $get): bool => $get('basis') === 'monthly'),
                AmountInput::make('female_exempt_upto')->label('Women pay nothing up to')->minValue(0)->placeholder('No exemption'),
                AmountInput::make('min_annual_salary')->label('Nothing up to a yearly pay of')->minValue(0)->placeholder('No limit'),
                TextInput::make('exempt_above_age')->label('Nothing from people older than')->integer()->minValue(18)->maxValue(100)->suffix('years')->placeholder('No exemption')->live(onBlur: true),
                AmountInput::make('exempt_max_annual_income')->label('Only while they earn up to, a year')->minValue(0)->placeholder('Any pay')->visible(fn (Get $get): bool => filled($get('exempt_above_age'))),
                Select::make('special_month')->label('A month with other slabs')->options(self::monthOptions())->placeholder('None')->live(),
                self::slabFields('special_slabs', 'Slabs in that month')->columnSpanFull()->visible(fn (Get $get): bool => filled($get('special_month'))),
            ]),
        ];
    }

    /**
     * @return array<int, Component>
     */
    private static function labourWelfareFund(): array
    {
        $by = fn (string $way): Closure => fn (Get $get): bool => $get('by') === $way;

        return [
            Toggle::make('levied')->label('This state has a labour welfare fund paid through payroll')->live(),
            Grid::make(['default' => 1, 'md' => 2])->visible(fn (Get $get): bool => (bool) $get('levied'))->schema([
                Select::make('months')->label('Paid in')->options(self::monthOptions())->multiple()->required(),
                Select::make('by')->label('Worked out as')->options(['amount' => 'A fixed amount', 'bands' => 'An amount by band of pay', 'percent' => 'A percentage of the pay'])->selectablePlaceholder(false)->required()->live(),
                AmountInput::make('employee_amount')->label('Employee pays')->minValue(0)->required()->visible($by('amount')),
                AmountInput::make('employer_amount')->label('Company pays')->minValue(0)->required()->visible($by('amount')),
                self::percent('employee_rate', 'Employee')->required()->visible($by('percent')),
                AmountInput::make('employee_cap')->label('Employee pays at most')->minValue(0)->visible($by('percent')),
                TextInput::make('employer_multiplier')->label('Company pays, times the employee\'s share')->numeric()->minValue(0)->required()->visible($by('percent')),
                Repeater::make('bands')
                    ->label('Bands of monthly pay')
                    ->helperText('From the lowest to the highest. Leave "Up to" empty in the last row: it means "and above".')
                    ->addActionLabel('Add a band')
                    ->reorderable(false)
                    ->minItems(1)
                    ->table([TableColumn::make('Up to'), TableColumn::make('Employee pays')->markAsRequired(), TableColumn::make('Company pays')->markAsRequired()])
                    ->compact()
                    ->columnSpanFull()
                    ->visible($by('bands'))
                    ->schema([
                        AmountInput::make('up_to')->label('Up to')->minValue(0)->placeholder('And above'),
                        AmountInput::make('employee')->label('Employee pays')->minValue(0)->required(),
                        AmountInput::make('employer')->label('Company pays')->minValue(0)->required(),
                    ]),
                AmountInput::make('wage_floor')->label('Only for pay from')->minValue(0)->placeholder('Everyone'),
                AmountInput::make('wage_ceiling')->label('Only for pay up to')->minValue(0)->placeholder('Everyone'),
            ]),
        ];
    }

    private static function slabFields(string $name, string $label, bool $byRate = false): Repeater
    {
        return Repeater::make($name)
            ->label($label)
            ->helperText('From the lowest to the highest. Leave "Up to" empty in the last row: it means "and above".')
            ->addActionLabel('Add a slab')
            ->reorderable(false)
            ->minItems(1)
            ->table([TableColumn::make('Up to'), TableColumn::make($byRate ? 'Rate' : 'Tax')->markAsRequired()])
            ->compact()
            ->schema([
                AmountInput::make('up_to')->label('Up to')->minValue(0)->placeholder('And above'),
                $byRate ? self::percent('amount', 'Rate')->required() : AmountInput::make('amount')->label('Tax')->minValue(0)->required(),
            ]);
    }

    private static function percent(string $name, string $label): TextInput
    {
        return TextInput::make($name)->label($label)->numeric()->minValue(0)->maxValue(100)->suffix('%');
    }

    /**
     * @param  array<int, array{0: float|int|null, 1: float|int|null}>  $slabs
     * @return array<int, array{up_to: float|int|null, amount: float|int|null}>
     */
    private static function rows(array $slabs): array
    {
        return array_map(fn (array $slab): array => ['up_to' => $slab[0], 'amount' => $slab[1]], array_values($slabs));
    }

    /**
     * @param  array<int|string, array{up_to?: mixed, amount?: mixed}>  $rows
     * @return array<int, array{0: float|null, 1: float}>
     */
    private static function slabs(array $rows): array
    {
        return array_map(fn (array $row): array => [is_numeric($row['up_to'] ?? null) ? (float) $row['up_to'] : null, (float) ($row['amount'] ?? 0)], array_values($rows));
    }

    /**
     * @return array<int, string>
     */
    private static function monthOptions(): array
    {
        return collect(range(1, 12))->mapWithKeys(fn (int $month): array => [$month => CarbonImmutable::create(2026, $month)->format('F')])->all();
    }
}
