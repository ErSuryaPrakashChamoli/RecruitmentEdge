<?php

namespace App\Services\Salary;

/**
 * The arithmetic of each statutory rule for one month, as HumIQ's payroll does it (hcms StatutoryEngine), so the breakup
 * on the offer is what the payslip will say.
 */
final class StatutoryMath
{
    /**
     * How many months the income of a professional-tax slab covers.
     *
     * @var array<string, int>
     */
    private const array MONTHS_OF_BASIS = ['monthly' => 1, 'half_yearly' => 6, 'annual' => 12];

    /**
     * Wages under the Labour Codes: basic, dearness and retaining allowance, and at least half of all the pay.
     */
    public static function wages(float $core, float $total, StatutoryRule $rule): float
    {
        return round(max($core, $total * (1 - $rule->number('share', 0.5))), 2);
    }

    /**
     * PF of one month on these wages, to the nearest rupee.
     *
     * @return array{base: float, employee: float, employer: float, charges: float}
     */
    public static function providentFund(float $wages, StatutoryRule $rule, bool $upToCeiling): array
    {
        $base = $upToCeiling ? min($wages, $rule->number('wage_ceiling', $wages)) : $wages;
        $insured = min($wages, $rule->number('edli_wage_ceiling', $wages));

        return [
            'base' => $base,
            'employee' => round($base * $rule->number('employee_rate')),
            'employer' => round($base * $rule->number('employer_rate')),
            'charges' => round($insured * $rule->number('edli_rate')) + round($base * $rule->number('admin_rate')),
        ];
    }

    /**
     * The wages up to which somebody is covered by ESI.
     */
    public static function insuranceCeiling(StatutoryRule $rule, bool $withDisability): float
    {
        return $withDisability ? $rule->number('disability_wage_ceiling', $rule->number('wage_ceiling')) : $rule->number('wage_ceiling');
    }

    /**
     * ESI of one month for somebody it covers, each share rounded up. The lowest paid pay no share of their own.
     *
     * @param  float  $wages  the contributions go by
     * @param  float  $limited  the wages that decide whether the person is covered, and is one of the lowest paid
     * @return array{employee: float, employer: float}
     */
    public static function stateInsurance(float $wages, float $limited, StatutoryRule $rule): array
    {
        $daily = round($limited / max(1, $rule->number('daily_wage_divisor', 26)), 2);
        $exempt = $daily <= $rule->number('employee_exempt_daily_average_wage');

        return [
            'employee' => $exempt ? 0.0 : self::roundUp($wages * $rule->number('employee_rate')),
            'employer' => self::roundUp($wages * $rule->number('employer_rate')),
        ];
    }

    /**
     * What is set aside for gratuity in a month: 15 days' wages of 26 for each year.
     */
    public static function gratuity(float $wages, StatutoryRule $rule): float
    {
        return SalaryMonth::whole($wages * $rule->number('rate'));
    }

    /**
     * The statutory bonus of a month for somebody it is due to: a twelfth of the year's, less what is paid with the pay.
     *
     * @param  float  $paid  bonus paid every month already
     * @param  float|null  $percent  what the company pays; null for the least the law asks for
     */
    public static function bonus(float $wages, float $paid, StatutoryRule $rule, ?float $percent = null): float
    {
        if ($wages <= 0) {
            return 0.0;
        }

        $ceiling = $rule->number('calculation_ceiling');
        $year = max(round(($ceiling > 0 ? min($wages, $ceiling) : $wages) * 12 * self::bonusRate($rule, $percent), 2), $rule->number('minimum_amount'));

        return SalaryMonth::whole($year / 12 - $paid);
    }

    /**
     * The rate of the bonus: the company's percentage between the least and the most of the law, else the least. One typed to
     * two decimals stands for the rate of the law it rounds to (8.33% is a twelfth).
     */
    public static function bonusRate(StatutoryRule $rule, ?float $percent): float
    {
        $least = $rule->number('minimum_rate');
        $most = $rule->number('maximum_rate', $least);
        $rate = match ($percent !== null ? round($percent, 2) : null) {
            null, round($least * 100, 2) => $least,
            round($most * 100, 2) => $most,
            default => round($percent, 2) / 100,
        };

        return $rate < $least || $rate > $most ? $least : $rate;
    }

    /**
     * Professional tax month by month (1 = January), on what of one month's pay counts for it.
     *
     * @param  bool  $aboveExemptAge  the person is older than the age from which the state takes nothing on a small income
     * @return array<int, float>
     */
    public static function professionalTax(float $wages, StatutoryRule $rule, bool $woman, bool $aboveExemptAge = false): array
    {
        $parameters = $rule->parameters;
        $basis = self::MONTHS_OF_BASIS[$parameters['basis'] ?? 'monthly'] ?? 1;
        $due = isset($parameters['deduction_months']) ? array_map(intval(...), (array) $parameters['deduction_months']) : null;
        $exempt = (isset($parameters['min_annual_salary']) && $wages * 12 <= self::least($parameters['min_annual_salary']))
            || ($woman && isset($parameters['female_exempt_upto']) && $wages <= (float) $parameters['female_exempt_upto'])
            || ($aboveExemptAge && self::hasExemptAge($wages, $rule));
        $months = [];

        foreach (range(1, 12) as $month) {
            if ($exempt || ($due !== null && ! in_array($month, $due, true))) {
                $months[$month] = 0.0;

                continue;
            }

            $slabs = (array) ($parameters['month_slabs'][$month] ?? $parameters['slabs'] ?? []);
            [$upTo, $amount] = self::slab($slabs, round($wages * $basis, 2));
            $special = [2 => $parameters['february_amount'] ?? null, 3 => $parameters['march_amount'] ?? null][$month] ?? null;

            // Maharashtra and Karnataka take more in February, from the highest slab only.
            if ($basis === 1 && $special !== null && $upTo === null && $amount > 0) {
                $amount = (float) $special;
            }

            $months[$month] = $basis > 1 && $due === null ? round($amount / $basis, 2) : $amount;
        }

        return $months;
    }

    /**
     * Whether a state takes nothing from older people with this pay.
     */
    public static function hasExemptAge(float $wages, StatutoryRule $rule): bool
    {
        return isset($rule->parameters['exempt_above_age']) && $wages * 12 <= $rule->number('exempt_max_annual_income', INF);
    }

    /**
     * Labour welfare fund month by month (1 = January), on what of one month's pay counts for it: an amount, an amount by
     * band of pay, or a percentage.
     *
     * @return array<int, array{employee: float, employer: float}>
     */
    public static function labourWelfareFund(float $wages, StatutoryRule $rule): array
    {
        $parameters = $rule->parameters;
        $due = array_map(intval(...), (array) ($parameters['months'] ?? []));
        $isOutside = $wages <= 0 || $wages > $rule->number('wage_ceiling', INF) || $wages < $rule->number('wage_floor');
        $share = ['employee' => $rule->number('employee_amount'), 'employer' => $rule->number('employer_amount')];

        if (($parameters['slabs'] ?? []) !== []) {
            [, $employee, $employer] = array_pad(array_find((array) $parameters['slabs'], fn (array $band): bool => $band[0] === null || $wages <= (float) $band[0]) ?? [], 3, 0);
            $share = ['employee' => (float) $employee, 'employer' => (float) $employer];
        } elseif (isset($parameters['employee_rate'])) {
            $employee = min(round($wages * (float) $parameters['employee_rate'], 2), $rule->number('employee_cap', INF));
            $share = ['employee' => $employee, 'employer' => round($employee * $rule->number('employer_multiplier', 1), 2)];
        }

        return array_map(
            fn (int $month): array => ! $isOutside && in_array($month, $due, true) ? $share : ['employee' => 0.0, 'employer' => 0.0],
            array_combine(range(1, 12), range(1, 12)),
        );
    }

    /**
     * Income tax under the new regime on a year's salary of somebody resident in India with no other income: the standard
     * deduction, the slabs, the rebate and its marginal relief, the surcharge and its own, and the cess.
     */
    public static function incomeTax(float $salary, StatutoryRule $rule): float
    {
        $income = floor(max(0.0, round($salary, 2) - $rule->number('standard_deduction')) / 10) * 10;
        $slabs = (array) ($rule->parameters['slabs'] ?? []);
        $tax = self::bySlabs($slabs, $income);
        $free = $rule->number('rebate_upto');

        // Just above the limit of the rebate nobody pays more tax than the income above it.
        $tax = $income <= $free ? max(0.0, $tax - $rule->number('rebate_max')) : min($tax, $income - $free);

        $surcharges = (array) ($rule->parameters['surcharge'] ?? []);
        [, $rate] = self::slab($surcharges, $income);
        $withSurcharge = $tax * (1 + $rate);
        $threshold = max([0.0, ...array_filter(array_map(floatval(...), array_column($surcharges, 0)), fn (float $upTo): bool => $upTo > 0 && $upTo < $income)]);

        if ($rate > 0 && $threshold > 0) {
            $withSurcharge = min($withSurcharge, self::bySlabs($slabs, $threshold) * (1 + self::slab($surcharges, $threshold)[1]) + $income - $threshold);
        }

        return round($withSurcharge * (1 + $rule->number('cess_rate')));
    }

    /**
     * Each part of an income at the rate of its own slab.
     *
     * @param  array<int, array{0: float|int|null, 1: float|int}>  $slabs
     */
    private static function bySlabs(array $slabs, float $income): float
    {
        $tax = 0.0;
        $from = 0.0;

        foreach ($slabs as [$upTo, $rate]) {
            $tax += max(0.0, min($income, $upTo ?? INF) - $from) * (float) $rate;
            $from = (float) ($upTo ?? INF);
        }

        return $tax;
    }

    /**
     * The slab an income falls in: its upper end (null for the last one) and its amount.
     *
     * @param  array<int, array{0: float|int|null, 1: float|int}>  $slabs
     * @return array{float|null, float}
     */
    private static function slab(array $slabs, float $income): array
    {
        foreach ($slabs as [$upTo, $amount]) {
            if ($upTo === null || $income <= (float) $upTo) {
                return [$upTo === null ? null : (float) $upTo, (float) $amount];
            }
        }

        return [null, 0.0];
    }

    /**
     * Punjab's yearly limit differs by income-tax regime; the new one applies unless a person chooses otherwise.
     */
    private static function least(mixed $limit): float
    {
        return (float) (is_array($limit) ? $limit['new'] ?? reset($limit) : $limit);
    }

    /**
     * Up to the next rupee, without what floating point adds to a whole one (10,000 × 0.75% is 75, not 76).
     */
    private static function roundUp(float $amount): float
    {
        return ceil(round($amount, 6));
    }
}
