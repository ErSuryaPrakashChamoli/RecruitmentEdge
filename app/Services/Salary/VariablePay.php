<?php

namespace App\Services\Salary;

use App\Enums\SalaryCalculation;
use App\Enums\SalaryComponentType;

/**
 * The variable pay a salary structure gives a CTC. A structure without such a component says nothing about it, and the
 * variable pay is then typed on the offer.
 */
final class VariablePay
{
    /**
     * The amount a year of each variable component, or null when the structure has none.
     *
     * @param  array<int, array<string, mixed>>  $components  SalaryStructure::$components
     * @param  array<string, float>  $typed  amounts typed for this person, by component key
     * @param  array<string, string|null>  $position  about the position, for formulas (SalaryFormula::POSITION)
     * @return array<string, float>|null
     */
    public static function of(array $components, float $ctc, array $typed = [], array $position = []): ?array
    {
        $amounts = [];

        foreach ($components as $component) {
            if ($component['type'] !== SalaryComponentType::Variable->value) {
                continue;
            }

            $amounts[$component['key']] = ($component['editable'] ?? false) && isset($typed[$component['key']])
                ? SalaryMonth::whole($typed[$component['key']])
                : self::amount($component, $ctc, $position);
        }

        return $amounts === [] ? null : $amounts;
    }

    /**
     * @param  array<string, mixed>  $component
     * @param  array<string, string|null>  $position
     */
    private static function amount(array $component, float $ctc, array $position): float
    {
        $amount = match (SalaryCalculation::from($component['calculation'])) {
            SalaryCalculation::PercentOfCtc => $ctc * (float) $component['value'] / 100,
            SalaryCalculation::Fixed => (float) $component['value'],
            SalaryCalculation::Formula => SalaryFormula::evaluate($component, ['ctc_annual' => $ctc, 'ctc_monthly' => round($ctc / 12, 2), ...SalaryFormula::onAnOffer($position)]),
            default => 0.0,
        };
        $amount = isset($component['minimum']) ? max($amount, (float) $component['minimum']) : $amount;
        $amount = isset($component['maximum']) ? min($amount, (float) $component['maximum']) : $amount;

        return SalaryMonth::whole($amount);
    }
}
