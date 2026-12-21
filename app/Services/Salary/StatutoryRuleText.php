<?php

namespace App\Services\Salary;

use App\Enums\StatutoryItem;
use Carbon\CarbonImmutable;

/**
 * A statutory rule in one sentence, for the administrator's list.
 */
final class StatutoryRuleText
{
    public static function of(StatutoryRule $rule): string
    {
        $p = $rule->parameters;

        if (($p[StatutoryRules::LEVIED] ?? true) === false) {
            return 'Not levied in this state.';
        }

        return match ($rule->code) {
            StatutoryItem::ProvidentFund->value => 'Employee '.self::percent($p['employee_rate']).', company '.self::percent($p['employer_rate']).', on wages up to '.self::money($p['wage_ceiling']).' a month. Insurance '.self::percent($p['edli_rate'] ?? 0).' and administration '.self::percent($p['admin_rate'] ?? 0).' are paid by the company.',
            StatutoryItem::StateInsurance->value => 'Employee '.self::percent($p['employee_rate']).', company '.self::percent($p['employer_rate']).', for wages up to '.self::money($p['wage_ceiling']).' a month'.(isset($p['disability_wage_ceiling']) ? ' ('.self::money($p['disability_wage_ceiling']).' with a disability)' : '').'.',
            StatutoryItem::Gratuity->value => self::percent($p['rate']).' of wages (15 days of 26 for each year), due after '.(int) ($p['minimum_years'] ?? 5).' years, or '.(int) ($p['fixed_term_minimum_years'] ?? 1).' on a fixed term.',
            StatutoryItem::StatutoryBonus->value => self::percent($p['minimum_rate']).(isset($p['maximum_rate']) ? ' to '.self::percent($p['maximum_rate']) : '').' of Basic and dearness allowance, counted up to '.self::money($p['calculation_ceiling']).' a month, for people who get up to '.self::money($p['eligibility_ceiling']).'.',
            StatutoryRules::WAGES => 'Basic, dearness and retaining allowance, and never less than '.self::percent(1 - (float) $p['share']).' of the whole monthly pay.',
            StatutoryRules::INCOME_TAX => self::incomeTax($p),
            StatutoryItem::ProfessionalTax->value => self::professionalTax($p),
            StatutoryItem::LabourWelfareFund->value => self::labourWelfareFund($p),
            default => '',
        };
    }

    /**
     * @param  array<string, mixed>  $p
     */
    private static function incomeTax(array $p): string
    {
        $slabs = collect($p['slabs'])->map(fn (array $slab): string => ($slab[0] === null ? 'above' : 'up to '.self::money($slab[0])).' '.((float) $slab[1] > 0 ? self::percent($slab[1]) : 'nothing'));

        return 'New tax regime, yearly income '.$slabs->implode(', ').'. Standard deduction '.self::money($p['standard_deduction'])
            .'. Nothing is due on income up to '.self::money($p['rebate_upto']).'. Cess '.self::percent($p['cess_rate'])
            .(isset($p['surcharge']) ? ', surcharge above '.self::money($p['surcharge'][0][0]) : '').'. Shown as an estimate.';
    }

    /**
     * @param  array<string, mixed>  $p
     */
    private static function professionalTax(array $p): string
    {
        if (! isset($p['slabs'])) {
            return 'Levied, but its rates are not on record.';
        }

        $pay = ['half_yearly' => 'Half-yearly pay', 'annual' => 'Yearly pay'][$p['basis'] ?? 'monthly'] ?? 'Monthly pay';
        $slabs = collect($p['slabs'])->map(fn (array $slab): string => ($slab[0] === null ? 'above' : 'up to '.self::money($slab[0])).' '.((float) $slab[1] > 0 ? self::money($slab[1]) : 'nothing'));

        return implode('. ', array_filter([
            count($p['slabs']) === 1 ? self::money($p['slabs'][0][1]).' on any pay' : $pay.' '.$slabs->implode(', '),
            isset($p['february_amount']) ? self::money($p['february_amount']).' in February for the highest slab' : null,
            isset($p['march_amount']) ? self::money($p['march_amount']).' in March for the highest slab' : null,
            isset($p['deduction_months']) ? 'Taken in '.self::months($p['deduction_months']) : null,
            isset($p['female_exempt_upto']) ? 'Women pay nothing up to '.self::money($p['female_exempt_upto']) : null,
            isset($p['min_annual_salary']) ? 'Nothing up to '.self::money(is_array($p['min_annual_salary']) ? $p['min_annual_salary']['new'] : $p['min_annual_salary']).' a year' : null,
            isset($p['month_slabs']) ? 'Other amounts in '.self::months(array_keys($p['month_slabs'])) : null,
            isset($p['exempt_above_age']) ? "People above {$p['exempt_above_age']} pay nothing".(isset($p['exempt_max_annual_income']) ? ' up to '.self::money($p['exempt_max_annual_income']).' a year' : '') : null,
        ])).'.';
    }

    /**
     * @param  array<string, mixed>  $p
     */
    private static function labourWelfareFund(array $p): string
    {
        if (! isset($p['months'])) {
            return 'Paid, but its amounts are not on record.';
        }

        $amounts = match (true) {
            isset($p['slabs']) => collect($p['slabs'])->map(fn (array $band): string => ($band[0] === null ? 'Above' : 'Up to '.self::money($band[0])).' employee '.self::money($band[1]).' and company '.self::money($band[2]))->implode(', '),
            isset($p['employee_rate']) => 'Employee '.self::percent($p['employee_rate']).' of pay'.(isset($p['employee_cap']) ? ', at most '.self::money($p['employee_cap']) : '').', company '.(float) ($p['employer_multiplier'] ?? 1).' times that',
            default => 'Employee '.self::money($p['employee_amount'] ?? 0).', company '.self::money($p['employer_amount'] ?? 0),
        };

        return $amounts.', '.(count($p['months']) === 12 ? 'every month' : 'in '.self::months($p['months']))
            .(isset($p['wage_floor']) ? ', for pay from '.self::money($p['wage_floor']) : '').(isset($p['wage_ceiling']) ? ', for pay up to '.self::money($p['wage_ceiling']) : '').'.';
    }

    /**
     * @param  array<int, int|string>  $months
     */
    private static function months(array $months): string
    {
        return collect($months)->map(intval(...))->sort()->map(fn (int $month): string => CarbonImmutable::create(2026, $month)->format('F'))->join(', ', ' and ');
    }

    private static function percent(mixed $rate): string
    {
        return rtrim(rtrim(number_format((float) $rate * 100, 2), '0'), '.').'%';
    }

    private static function money(mixed $amount): string
    {
        return SalaryBreakupLines::money((float) $amount);
    }
}
