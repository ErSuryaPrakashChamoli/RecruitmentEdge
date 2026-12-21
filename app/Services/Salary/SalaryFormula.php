<?php

namespace App\Services\Salary;

use App\Enums\SalaryComponentType;
use Closure;
use DomainException;
use RuntimeException;

/**
 * What a formula in a salary structure can use, in one place for the check of a structure, the calculation and the guide on
 * the screen. The names are HumIQ's (FormulaVariables), so a formula reads the same in both. Besides these a formula uses
 * the other components by their key (basic, house_rent_allowance).
 */
final class SalaryFormula
{
    public const int LONGEST = 2000;

    /** The names a component that takes the rest of the CTC works from. */
    public const array OF_THE_CTC = ['ctc_annual', 'ctc_monthly', 'gross_monthly'];

    /**
     * Name => what it is and an example.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const array PAY = [
        'ctc_annual' => ['The CTC of a year', 'ctc_annual / 12'],
        'ctc_monthly' => ['A twelfth of the CTC', 'ctc_monthly * 50 / 100'],
        'gross_monthly' => ['The gross pay of a month: a twelfth of the CTC less all the company pays out of it: ESI and the welfare fund, and PF, gratuity and the statutory bonus where they are part of the CTC', 'min(basic * 0.50, gross_monthly - basic)'],
        'variable_target_annual' => ['The variable pay of a year, 0 when there is none', 'if(variable_target_annual > 0, 0, 2000)'],
        'pf_employer' => ['The company\'s PF of a month where it is part of the CTC, else 0', 'max(0, ctc_monthly - basic - pf_employer)'],
        'esi_employer' => ['The company\'s ESI of a month, 0 above the limit of wages', 'max(0, ctc_monthly - basic - esi_employer)'],
        'gratuity_ctc' => ['The gratuity of a month where it is part of the CTC, else 0', 'max(0, ctc_monthly - basic - gratuity_ctc)'],
    ];

    /**
     * About the month and the person, as numbers. An offer is for a full month at the start of the service, so it always has
     * the value given here; the payroll in HumIQ puts in the real one.
     *
     * @var array<string, array{0: string, 1: string, 2: float}> name => what it is, an example, the value on an offer
     */
    public const array MONTH = [
        'days_in_period' => ['Days in the month; 30 on an offer', 'basic / days_in_period', 30],
        'paid_days' => ['Days paid in the month; 30 on an offer', 'if(paid_days >= 20, 1500, 0)', 30],
        'lop_days' => ['Days lost without pay; 0 on an offer', 'if(lop_days == 0, 2000, 0)', 0],
        'overtime_hours' => ['Overtime in hours; 0 on an offer', 'overtime_hours * basic / 26 / 8 * 2', 0],
        'overtime_minutes' => ['Overtime in minutes; 0 on an offer', 'overtime_minutes / 60 * 250', 0],
        'years_of_service' => ['Years since joining; 0 on an offer', 'slab(years_of_service, 2, 0, 5, 1000, 2000)', 0],
    ];

    /**
     * About the position, as text. Compared without regard to capitals.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const array POSITION = [
        'designation' => ['Code of the designation', 'lookup(designation, "SM", 5000, "SE", 2500, 0)'],
        'department' => ['Code of the department', 'if(department == "SALES", 2000, 0)'],
        'employment_type' => ['permanent, contract, temporary or internship', 'if(employment_type == "internship", 0, 1600)'],
        'location' => ['Code of the work location', 'if(location == "HO", 1500, 0)'],
        'work_city' => ['City of the work location', 'if(work_city == "Mumbai", 3000, 1500)'],
        'work_state' => ['State of the work location; in India its code, as MH or KA', 'if(work_state == "KA", 500, 0)'],
        'company' => ['Code of the company in HumIQ', 'if(company == "DEMO", 1000, 0)'],
        'grade' => ['Code of the grade in HumIQ', 'lookup(grade, "G1", 1600, "G2", 2400, 3200)'],
        'level' => ['Code of the level in HumIQ', 'if(level == "L3", 3000, 0)'],
    ];

    /**
     * Names HumIQ's formulas have that nothing on an offer can answer.
     *
     * @var array<string, string>
     */
    private const array ONLY_IN_HUMIQ = [
        'grade_rank' => 'the rank of the grade, which HumIQ does not tell. Use grade instead',
        'employee_category' => 'the employee category, which is chosen only at the joining',
    ];

    /**
     * Function => how it is written, what it does and an example.
     *
     * @var array<string, array{0: string, 1: string, 2: string}>
     */
    public const array FUNCTIONS = [
        'min' => ['min(a, b, …)', 'The smallest value: a cap', 'min(basic * 0.12, 1800)'],
        'max' => ['max(a, b, …)', 'The largest value: at least this much', 'max(basic * 0.40, 15000)'],
        'clamp' => ['clamp(x, low, high)', 'x kept between low and high', 'clamp(basic * 0.50, 5000, 50000)'],
        'if' => ['if(condition, then, otherwise)', 'One of two values', 'if(basic > 50000, 3000, 1600)'],
        'in' => ['in(x, a, b, …)', '1 when x equals any of the values, else 0', 'if(in(designation, "SM", "RM"), 5000, 0)'],
        'between' => ['between(x, low, high)', '1 when x is from low to high, else 0', 'if(between(basic, 30000, 60000), 1000, 0)'],
        'lookup' => ['lookup(key, k1, v1, k2, v2, …, otherwise)', 'The value listed for the key', 'lookup(location, "HO", 1500, "PUNE", 2500, 1000)'],
        'slab' => ['slab(x, up_to1, v1, up_to2, v2, …, above)', 'The value of the first band x does not exceed', 'slab(basic, 25000, 1000, 50000, 2000, 3500)'],
        'round' => ['round(x, places)', 'Rounded to decimal places; -2 rounds to hundreds', 'round(basic * 0.4, -2)'],
        'round_to' => ['round_to(x, step)', 'Rounded to the nearest multiple of step', 'round_to(basic * 0.4, 50)'],
        'ceil_to' => ['ceil_to(x, step)', 'Rounded up to a multiple of step', 'ceil_to(basic * 0.5, 100)'],
        'floor_to' => ['floor_to(x, step)', 'Rounded down to a multiple of step', 'floor_to(basic * 0.5, 100)'],
        'floor' => ['floor(x)', 'Rounded down to a whole number', 'floor(basic * 0.4)'],
        'ceil' => ['ceil(x)', 'Rounded up to a whole number', 'ceil(basic * 0.4)'],
        'abs' => ['abs(x)', 'The value without its sign', 'abs(basic - 50000)'],
    ];

    /**
     * Names no component may have as its key.
     *
     * @return array<int, string>
     */
    public static function reserved(): array
    {
        return [...array_keys(self::PAY), ...array_keys(self::MONTH), ...array_keys(self::POSITION), ...array_keys(self::ONLY_IN_HUMIQ), ...array_keys(FormulaEngine::FUNCTIONS)];
    }

    /**
     * The pay figures known when a kind of component is worked out. The variable pay is known before the monthly pay; a
     * structure that adds the CTC up has no CTC to begin with.
     *
     * @return array<int, string>
     */
    public static function payFor(SalaryComponentType $type, bool $addsUp): array
    {
        return match (true) {
            $type === SalaryComponentType::Variable => $addsUp ? [] : ['ctc_annual', 'ctc_monthly'],
            ! $addsUp => array_keys(self::PAY),
            $type->isPaidMonthly() => ['variable_target_annual'],
            default => ['gross_monthly', 'variable_target_annual'],
        };
    }

    /**
     * Every name of POSITION with what is known about it; a formula compares an unknown one with an empty text.
     *
     * @param  array<string, string|null>  $known
     * @return array<string, string>
     */
    public static function position(array $known): array
    {
        return array_map(fn (string $name): string => (string) ($known[$name] ?? ''), array_combine(array_keys(self::POSITION), array_keys(self::POSITION)));
    }

    /**
     * What MONTH and POSITION come to on an offer.
     *
     * @param  array<string, string|null>  $position
     * @return array<string, float|string>
     */
    public static function onAnOffer(array $position): array
    {
        return [...array_map(fn (array $entry): float => (float) $entry[2], self::MONTH), ...self::position($position)];
    }

    /**
     * Everything a formula names.
     *
     * @return array<int, string>
     */
    public static function names(string $formula): array
    {
        return (new FormulaEngine)->variablesIn($formula);
    }

    /**
     * @param  array<string, mixed>  $component
     * @param  array<int, string>  $components  keys of the structure's components, without the variable pay
     *
     * @throws DomainException when the formula cannot be read or names something it cannot use
     */
    public static function check(array $component, array $components, bool $addsUp): void
    {
        $formula = (string) $component['formula'];
        $type = SalaryComponentType::from($component['type']);

        if (trim($formula) === '') {
            throw new DomainException("{$component['name']}: enter the formula.");
        }

        if (mb_strlen($formula) > self::LONGEST) {
            throw new DomainException("{$component['name']}: a formula can have up to ".self::LONGEST.' characters.');
        }

        try {
            (new FormulaEngine)->validate($formula);
        } catch (RuntimeException $e) {
            throw new DomainException("{$component['name']}: {$e->getMessage()}");
        }

        $usable = [...self::payFor($type, $addsUp), ...array_keys(self::MONTH), ...array_keys(self::POSITION), ...($type === SalaryComponentType::Variable ? [] : $components)];

        foreach (self::names($formula) as $name) {
            if (! in_array($name, $usable, true)) {
                throw new DomainException(match (true) {
                    isset(self::ONLY_IN_HUMIQ[$name]) => "{$component['name']}: a formula cannot use \"{$name}\", ".self::ONLY_IN_HUMIQ[$name].'.',
                    ! isset(self::PAY[$name]) && ! in_array($name, $components, true) => "{$component['name']}: there is no \"{$name}\" a formula can use.",
                    $type === SalaryComponentType::Variable => "{$component['name']}: variable pay is worked out before the monthly pay, so its formula cannot use \"{$name}\".",
                    default => "{$component['name']}: this structure adds the CTC up, so a formula cannot use \"{$name}\".",
                });
            }
        }
    }

    /**
     * @param  array<string, mixed>  $component
     * @param  array<string, float|string>|Closure(string): (float|string|null)  $values
     *
     * @throws DomainException when it does not come to an amount
     */
    public static function evaluate(array $component, array|Closure $values): float
    {
        try {
            return (new FormulaEngine)->evaluate((string) $component['formula'], $values);
        } catch (RuntimeException $e) {
            throw new DomainException("{$component['name']}: {$e->getMessage()}");
        }
    }
}
