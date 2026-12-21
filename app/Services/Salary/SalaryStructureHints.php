<?php

namespace App\Services\Salary;

use App\Enums\SalaryCalculation;
use App\Enums\SalaryComponentCategory;
use App\Services\ClientRegion;

/**
 * What an administrator should look at while they try a structure, as HumIQ's structure builder says it. None of it stops the
 * structure from being saved, and it is not repeated on every offer.
 */
final class SalaryStructureHints
{
    /** What gross_monthly leaves out already. */
    private const array NOT_IN_GROSS = ['pf_employer', 'esi_employer', 'gratuity_ctc'];

    /**
     * @param  array<int, array<string, mixed>>  $components  SalaryStructure::$components
     * @return array<int, string>
     */
    public static function of(array $components, SalaryBreakup $breakup): array
    {
        $hints = [];

        foreach ($components as $component) {
            $names = $component['calculation'] === SalaryCalculation::Formula->value ? SalaryFormula::names((string) $component['formula']) : [];
            $twice = array_values(array_intersect(self::NOT_IN_GROSS, $names));

            if (in_array('gross_monthly', $names, true) && $twice !== []) {
                $hints[] = "The formula of {$component['name']} takes ".implode(', ', $twice).' off gross_monthly, which leaves '.(count($twice) === 1 ? 'it' : 'them').' out already, so it counts twice.';
            }
        }

        $wages = array_column(array_filter($components, fn (array $component): bool => in_array($component['category'], [SalaryComponentCategory::Basic->value, SalaryComponentCategory::DearnessAllowance->value], true)), 'key');
        $gross = $breakup->gross()['monthly'];
        $share = $gross > 0 ? round(array_sum(array_map(fn (array $row): float => in_array($row['key'], $wages, true) ? (float) $row['monthly'] : 0.0, $breakup->rowsOf(SalaryBreakup::EARNING))) / $gross * 100, 1) : 100.0;

        // Allowances above this part of the pay are wages all the same.
        $allowed = ClientRegion::isIndia() ? app(StatutoryRules::class)->for(StatutoryRules::WAGES, null, $breakup->on)?->number('share', 0.5) * 100 : null;

        if ($allowed !== null && $share < 100 - $allowed) {
            $hints[] = "Basic with dearness allowance is {$share}% of the gross pay. Under the Labour Codes allowances above {$allowed}% of the pay count as wages, so PF, ESI and gratuity cost more than on Basic alone.";
        }

        return $hints;
    }
}
