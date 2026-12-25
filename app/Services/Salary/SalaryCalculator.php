<?php

namespace App\Services\Salary;

use App\Enums\SalaryCalculation;
use App\Enums\SalaryComponentType;
use App\Enums\SalaryCount;
use App\Enums\StatutoryItem;
use App\Enums\StatutoryRuleCheck;
use App\Services\ClientCurrency;
use Carbon\CarbonImmutable;
use DomainException;

/**
 * Works out the breakup of a yearly CTC with a salary structure and the statutory rules in force on a date.
 *
 * How each component is worked out, and from what, is the administrator's choice (SalaryCalculation); nothing about the
 * split is decided here. The amounts of a month are HumIQ's (SalaryMonth), so the offer and the payroll agree; a year is
 * twelve such months. Because every amount is a whole rupee, the year can differ from the CTC by a few rupees, as there.
 *
 * What is part of the CTC (owner, 2026-12-21): the company's ESI and its welfare fund always; its PF with the administration
 * and insurance charges, gratuity, the statutory bonus and the variable pay as the structure says; a component unless the
 * administrator has it paid on top. Owner, 2026-12-22: the charges can be over the CTC on their own, the PF still in it.
 *
 * A structure in which nothing is worked out from the CTC goes the other way (SalaryStructureDefinition::addsUp): the earnings are
 * what the administrator and the person who makes the offer say, and the CTC is the sum of all its parts.
 */
final class SalaryCalculator
{
    public const string NO_AMOUNTS = 'No amounts are typed yet. The CTC is added up from them.';

    /**
     * How the warning about each statutory item left out against the law starts, by StatutoryItem value.
     *
     * @var array<string, string>
     */
    public const array LEFT_OUT = [
        'pf' => 'PF is left out.',
        'esi' => 'ESI is left out.',
        'gratuity' => 'Gratuity is left out of the breakup.',
        'bonus' => 'The statutory bonus is left out.',
        'pt' => 'Professional tax is left out.',
        'lwf' => 'The labour welfare fund is left out.',
    ];

    public function __construct(private readonly StatutoryRules $rules) {}

    /**
     * @throws DomainException when the CTC cannot be split this way
     */
    public function breakup(SalaryTerms $terms): SalaryBreakup
    {
        $addsUp = SalaryStructureDefinition::addsUp($terms->components);
        $variableInside = SalaryStructureDefinition::variableIsInsideCtc($terms->statutory);

        if (! $addsUp && $variableInside && $terms->ctc - $terms->variable <= 0) {
            throw new DomainException('All of the CTC is variable pay, so there is no monthly pay to break up.');
        }

        $warnings = [];
        [$month, $fund, $setAside] = $this->settled($terms, $this->welfareFundRule($terms, $warnings));
        $gross = $month->gross();

        if ($gross <= 0) {
            throw new DomainException($addsUp
                ? self::NO_AMOUNTS
                : 'This CTC is too low for the structure: what the company itself pays out of it leaves no monthly pay.');
        }

        $rows = [...$this->components($terms, $month), ...$this->companyShares($terms, $month, $fund, $setAside), ...$this->variablePay($terms, $variableInside)];
        $inside = array_filter($rows, fn (array $row): bool => in_array($row['group'], [SalaryBreakup::EARNING, SalaryBreakup::COMPANY], true) && ! ($row['over_ctc'] ?? false));
        $variableOfTheCtc = $variableInside ? $terms->variable : 0.0;
        $rows = [...$rows, ...$this->deductions($terms, $month, $fund, $warnings)];

        if (($tax = $this->incomeTax($terms, $month->wagesFor(SalaryCount::IncomeTax) * 12)) !== null) {
            $rows[] = $tax;
        }

        foreach ($this->componentsOf($terms, SalaryComponentType::Input->value) as $component) {
            $typed = $terms->amounts[$component['key']] ?? 0.0;
            $rows[] = ['group' => SalaryBreakup::FIGURE, 'key' => $component['key'], 'label' => $component['name'], 'monthly' => $typed, 'yearly' => $typed, 'note' => null];
        }

        return new SalaryBreakup(
            ctc: $addsUp ? (float) array_sum(array_column($inside, 'yearly')) + $variableOfTheCtc : $terms->ctc,
            variable: $terms->variable,
            rows: array_values(array_filter($rows, fn (array $row): bool => $row['yearly'] != 0 || $row['group'] === SalaryBreakup::TAX)),
            wages: $month->wages,
            esiWages: $month->esiLimitWages,
            state: $terms->inIndia ? $terms->state : null,
            on: $terms->on,
            variableInCtc: $variableInside,
            warnings: array_values(array_filter([
                ...$this->notTyped($terms, $addsUp),
                ...($addsUp ? [] : [$this->offTheCtc($terms, (float) array_sum(array_column($inside, 'monthly')) + $variableOfTheCtc / 12)]),
                ...$this->belowZero($terms, $month),
                ...$warnings,
                ...$this->leftOutAgainstTheLaw($terms, $month),
            ])),
            leftOut: array_values(array_filter($terms->leftOut, fn (string $item): bool => ($item = StatutoryItem::tryFrom($item)) !== null && $terms->offers($item))),
            notGiven: $terms->notGiven(),
            taxInLetter: (bool) ($terms->statutory[StatutoryRules::INCOME_TAX]['in_letter'] ?? false),
            taxedWages: $month->wagesFor(SalaryCount::ProfessionalTax),
        );
    }

    /**
     * What is paid to the person every month and what the company pays for them, in the CTC or on top of it. A component that
     * is left out of the gross pay is not paid out with the salary, so it stands with what the company pays.
     *
     * @return array<int, array{group: string, key: string, label: string, monthly: float|null, yearly: float, note: string|null, over_ctc?: true}>
     */
    private function components(SalaryTerms $terms, SalaryMonth $month): array
    {
        $rows = [SalaryBreakup::EARNING => [], SalaryBreakup::COMPANY => [], SalaryBreakup::OVER_CTC => []];

        foreach ($terms->components as $component) {
            $type = SalaryComponentType::from($component['type']);

            if (! $type->isPaidMonthly() && $type !== SalaryComponentType::Benefit) {
                continue;
            }

            $isInside = SalaryStructureDefinition::countsFor($component, SalaryCount::Ctc);
            $group = match (true) {
                SalaryStructureDefinition::countsFor($component, SalaryCount::Gross) => SalaryBreakup::EARNING,
                $isInside => SalaryBreakup::COMPANY,
                default => SalaryBreakup::OVER_CTC,
            };
            $isPaidOnTop = $group === SalaryBreakup::EARNING && ! $isInside;
            $amount = $month->amounts[$component['key']];
            $note = array_filter([$this->workedOut($component, $terms, $amount), $isPaidOnTop ? 'paid on top of the CTC' : null]);

            $rows[$group][] = [
                ...$this->row($group, $component['key'], $component['name'], $amount, $note !== [] ? ucfirst(implode(', ', $note)) : null),
                ...($isPaidOnTop ? ['over_ctc' => true] : []),
            ];
        }

        return array_merge(...array_values($rows));
    }

    /**
     * The variable pay, one row for each component the structure has for it, else the one amount typed on the offer.
     *
     * @return array<int, array{group: string, key: string, label: string, monthly: float|null, yearly: float, note: string|null}>
     */
    private function variablePay(SalaryTerms $terms, bool $isInsideCtc): array
    {
        $paid = $isInsideCtc ? 'paid on performance' : 'yearly target, paid on performance';
        $row = fn (string $key, string $label, float $yearly, ?string $note): array => ['group' => SalaryBreakup::VARIABLE, 'key' => $key, 'label' => $label, 'monthly' => null, 'yearly' => $yearly, 'note' => ucfirst(implode(', ', array_filter([$note, $paid])))];
        $parts = VariablePay::of($terms->components, $terms->ctc, $terms->amounts, $terms->position);

        if ($parts === null) {
            return $terms->variable > 0 ? [$row('variable', 'Variable pay', $terms->variable, null)] : [];
        }

        $components = array_column($terms->components, null, 'key');

        return array_map(fn (string $key): array => $row($key, $components[$key]['name'], $parts[$key], $this->workedOut($components[$key], $terms, $parts[$key])), array_keys($parts));
    }

    /**
     * The income tax a full year of this pay comes to, also when that is nothing. An estimate: variable pay is taxed when
     * it is paid, and what a person earns or declares elsewhere is not known here.
     *
     * @return array{group: string, key: string, label: string, monthly: float|null, yearly: float, note: string|null}|null
     */
    private function incomeTax(SalaryTerms $terms, float $yearlyPay): ?array
    {
        $rule = $terms->inIndia ? $this->rules->for(StatutoryRules::INCOME_TAX, null, $terms->on) : null;

        if ($rule === null) {
            return null;
        }

        $tax = StatutoryMath::incomeTax($yearlyPay, $rule);

        return [
            'group' => SalaryBreakup::TAX,
            'key' => 'income_tax',
            'label' => 'Income tax, estimate',
            'monthly' => round($tax / 12),
            'yearly' => $tax,
            'note' => $tax > 0
                ? 'New tax regime, for a full year at this pay'.($terms->variable > 0 ? ' without the variable pay' : '')
                : 'None up to '.self::money($rule->number('rebate_upto') + $rule->number('standard_deduction')).' a year under the new tax regime',
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function componentsOf(SalaryTerms $terms, string $type): array
    {
        return array_filter($terms->components, fn (array $component): bool => $component['type'] === $type);
    }

    /**
     * The month with the company's share of the welfare fund taken out of the CTC: a twelfth of the year's, rounded up so that
     * twelve months cover it, as in HumIQ. In some states the share follows the pay, which is less by it, so it is worked out
     * again until the CTC has enough set aside for it.
     *
     * @return array{0: SalaryMonth, 1: array<int, array{employee: float, employer: float}>, 2: float} the month, the fund month by month (empty without one), and what is set aside of it each month
     */
    private function settled(SalaryTerms $terms, ?StatutoryRule $fundRule): array
    {
        $needed = 0.0;

        do {
            $setAside = $needed;
            $month = new SalaryMonth($terms, $this->rules, $setAside);
            $fund = $fundRule !== null ? StatutoryMath::labourWelfareFund($month->wagesFor(SalaryCount::LabourWelfareFund), $fundRule) : [];
            $needed = ceil(round(array_sum(array_column($fund, 'employer')) / 12, 4));
        } while ($needed > $setAside);

        return [$month, $fund, $setAside];
    }

    /**
     * The rows of the company's statutory share, part of the CTC or over it.
     *
     * @param  array<int, array{employee: float, employer: float}>  $fund
     * @param  float  $setAside  of the fund, each month
     * @return array<int, array{group: string, key: string, label: string, monthly: float|null, yearly: float, note: string|null}>
     */
    private function companyShares(SalaryTerms $terms, SalaryMonth $month, array $fund, float $setAside): array
    {
        $rows = [];
        $group = fn (StatutoryItem $item): string => $terms->isInsideCtc($item) ? SalaryBreakup::COMPANY : SalaryBreakup::OVER_CTC;

        if ($terms->gives(StatutoryItem::ProvidentFund)) {
            $rule = $this->rules->countryRule(StatutoryItem::ProvidentFund, $terms->on);
            $share = StatutoryMath::providentFund($month->pfWages, $rule, $terms->pfStopsAtCeiling());
            $rows[] = $this->row($group(StatutoryItem::ProvidentFund), 'pf_employer', 'PF, company\'s share', $month->pf, self::percent($rule->number('employer_rate')).' of '.self::money($share['base']));
            $rows[] = $this->row($terms->chargesInsideCtc() ? SalaryBreakup::COMPANY : SalaryBreakup::OVER_CTC, 'pf_charges', 'PF administration and insurance', $month->pfCharges);
        }

        // Just above the limit HumIQ can have taken it out of the CTC already, without anything due from the person.
        if ($month->esiEmployer > 0) {
            $rate = $this->rules->countryRule(StatutoryItem::StateInsurance, $terms->on)->number('employer_rate');
            $rows[] = $this->row(SalaryBreakup::COMPANY, 'esi_employer', 'ESI, company\'s share', $month->esiEmployer, self::percent($rate).' of '.self::money($month->esiWages));
        }

        if ($terms->gives(StatutoryItem::Gratuity)) {
            $rate = $this->rules->countryRule(StatutoryItem::Gratuity, $terms->on)->number('rate');
            $rows[] = $this->row($group(StatutoryItem::Gratuity), 'gratuity', 'Gratuity', $month->gratuity, self::percent($rate).' of '.self::money($month->wages).', paid on leaving as the law says');
        }

        if ($fund !== []) {
            $share = $this->byMonth(SalaryBreakup::COMPANY, 'lwf_employer', 'Labour welfare fund, company\'s share', array_map(fn (array $share): float => $share['employer'], $fund));
            $rows[] = [...$share, 'monthly' => $setAside > 0 ? $setAside : null, 'yearly' => $setAside * 12, 'note' => $share['note'] !== null ? "Set aside monthly: {$share['note']}" : null];
        }

        if ($month->bonus > 0) {
            $rows[] = $this->row($group(StatutoryItem::StatutoryBonus), 'bonus', 'Statutory bonus', $month->bonus, ($terms->isInsideCtc(StatutoryItem::StatutoryBonus) ? 'Set aside monthly, paid once a year as the law says' : 'Paid once a year, as the law says')
                .($month->bonusPaid > 0 ? ', less what is paid every month' : ''));
        }

        return $rows;
    }

    /**
     * @param  array<int, array{employee: float, employer: float}>  $fund
     * @param  array<int, string>  $warnings
     * @return array<int, array{group: string, key: string, label: string, monthly: float|null, yearly: float, note: string|null}>
     */
    private function deductions(SalaryTerms $terms, SalaryMonth $month, array $fund, array &$warnings): array
    {
        $rows = [];

        if ($terms->gives(StatutoryItem::ProvidentFund)) {
            $rule = $this->rules->countryRule(StatutoryItem::ProvidentFund, $terms->on);
            $share = StatutoryMath::providentFund($month->pfWages, $rule, $terms->pfStopsAtCeiling());
            $rows[] = $this->row(SalaryBreakup::DEDUCTION, 'pf_employee', 'PF, own share', $share['employee'], self::percent($rule->number('employee_rate')).' of '.self::money($share['base']));
        }

        if ($month->hasEsi) {
            $rate = $this->rules->countryRule(StatutoryItem::StateInsurance, $terms->on)->number('employee_rate');
            $rows[] = $this->row(SalaryBreakup::DEDUCTION, 'esi_employee', 'ESI, own share', $month->esiEmployee, self::percent($rate).' of '.self::money($month->esiWages));
        }

        if ($this->levied(StatutoryItem::ProfessionalTax, $terms)) {
            $rule = $this->rules->for(StatutoryItem::ProfessionalTax, $terms->state, $terms->on);

            if ($rule === null || ! isset($rule->parameters['slabs'])) {
                $warnings[] = IndianStates::name($terms->state).' levies professional tax, but its rates are not on record. An administrator can add them under Statutory Rules.';
            } else {
                $warnings = [...$warnings, ...$this->notConfirmed($rule, 'professional tax')];
                $rows[] = $this->byMonth(SalaryBreakup::DEDUCTION, 'pt', 'Professional tax', StatutoryMath::professionalTax($month->wagesFor(SalaryCount::ProfessionalTax), $rule, $terms->woman, $terms->aboveExemptAge));
            }
        }

        if ($fund !== []) {
            $rows[] = $this->byMonth(SalaryBreakup::DEDUCTION, 'lwf_employee', 'Labour welfare fund', array_map(fn (array $share): float => $share['employee'], $fund));
        }

        foreach ($this->componentsOf($terms, SalaryComponentType::Deduction->value) as $component) {
            $amount = $month->amounts[$component['key']];
            $rows[] = $this->row(SalaryBreakup::DEDUCTION, $component['key'], $component['name'], $amount, $this->workedOut($component, $terms, $amount));
        }

        return $rows;
    }

    /**
     * The amounts of the labour welfare fund; null when the state has none, they are not on record or it is left out.
     *
     * @param  array<int, string>  $warnings
     */
    private function welfareFundRule(SalaryTerms $terms, array &$warnings): ?StatutoryRule
    {
        if ($terms->state === null && ($terms->gives(StatutoryItem::ProfessionalTax) || $terms->gives(StatutoryItem::LabourWelfareFund))) {
            $warnings[] = 'The state of the work location is not known, so professional tax and the labour welfare fund are not worked out. Set the state on the location.';
        }

        if (! $this->levied(StatutoryItem::LabourWelfareFund, $terms)) {
            return null;
        }

        $rule = $this->rules->for(StatutoryItem::LabourWelfareFund, $terms->state, $terms->on);

        if ($rule === null || ! isset($rule->parameters['months'])) {
            $warnings[] = IndianStates::name($terms->state).' has a labour welfare fund, but its amounts are not on record. An administrator can add them under Statutory Rules.';

            return null;
        }

        $warnings = [...$warnings, ...$this->notConfirmed($rule, 'labour welfare fund')];

        return $rule;
    }

    /**
     * Figures nobody could settle are used, but never silently.
     *
     * @return array<int, string>
     */
    private function notConfirmed(StatutoryRule $rule, string $item): array
    {
        return $rule->check === StatutoryRuleCheck::NotConfirmed
            ? ['The '.$item.' figures for '.IndianStates::name($rule->state).' are not confirmed. An administrator can see why, and correct them, under Statutory Rules.']
            : [];
    }

    /**
     * What the administrator leaves to be typed on each offer and nobody has yet: every amount where the CTC is added up from
     * them, and always the figures the formulas read.
     *
     * @return array<int, string>
     */
    private function notTyped(SalaryTerms $terms, bool $addsUp): array
    {
        $open = array_filter($terms->components, fn (array $component): bool => $component['calculation'] === SalaryCalculation::PerOffer->value && ! isset($terms->amounts[$component['key']])
            && ($addsUp || $component['type'] === SalaryComponentType::Input->value));

        return array_values(array_map(fn (array $component): string => $component['type'] === SalaryComponentType::Input->value
            ? "{$component['name']} is typed on each offer and is not yet, so the formulas read it as 0."
            : "{$component['name']} is typed on each offer and has no amount yet.", $open));
    }

    /**
     * Components that ask for more than the CTC has are paid in full all the same, and a formula may leave some of it, so
     * both are said.
     */
    private function offTheCtc(SalaryTerms $terms, float $inside): ?string
    {
        $month = round($terms->ctc / 12, 2);
        $more = round($inside - $month, 2);

        return match (true) {
            $more >= 1 => 'This comes to '.self::money(round($inside)).' a month, '.self::money(round($more)).' more than the CTC. Raise the CTC, or lower a percentage or an amount in the salary structure.',
            $more <= -1 => 'This comes to '.self::money(round($inside)).' a month, '.self::money(round(-$more)).' less than the CTC. Let one component take the rest of the CTC in the salary structure.',
            default => null,
        };
    }

    /**
     * @return array<int, string>
     */
    private function belowZero(SalaryTerms $terms, SalaryMonth $month): array
    {
        $names = array_column($terms->components, 'name', 'key');

        return array_map(fn (string $key): string => "The formula of {$names[$key]} comes to less than zero here, so it is paid as 0.", $month->belowZero);
    }

    /**
     * Whether a warning says that a statutory item is left out against the law (self::LEFT_OUT).
     */
    public static function saysLeftOut(string $warning): bool
    {
        return array_any(self::LEFT_OUT, fn (string $opening): bool => str_starts_with($warning, $opening));
    }

    /**
     * What the law would ask for although it was left out for this person. Said, never stopped. Nothing for a consultant:
     * no employee, so the wage laws do not reach their fees (owner, 2026-12-25).
     *
     * @return array<int, string>
     */
    private function leftOutAgainstTheLaw(SalaryTerms $terms, SalaryMonth $month): array
    {
        if ($terms->consultant) {
            return [];
        }

        $said = [];

        foreach (StatutoryItem::cases() as $item) {
            if (! $terms->inIndia || $terms->gives($item)) {
                continue;
            }

            $rule = $item->isByState() ? null : $this->rules->countryRule($item, $terms->on);
            $state = IndianStates::name($terms->state);

            $said[] = match ($item) {
                StatutoryItem::ProvidentFund => $month->pfWages <= $rule->number('wage_ceiling') ? self::LEFT_OUT['pf'].' By law it is compulsory on wages up to '.self::money($rule->number('wage_ceiling')).' a month in a company it applies to (20 or more people).' : null,
                StatutoryItem::StateInsurance => $month->esiLimitWages <= StatutoryMath::insuranceCeiling($rule, $terms->withDisability) ? self::LEFT_OUT['esi'].' By law it covers wages up to '.self::money(StatutoryMath::insuranceCeiling($rule, $terms->withDisability)).' a month where the scheme runs (10 or more people).' : null,
                StatutoryItem::Gratuity => $terms->offers($item) ? self::LEFT_OUT['gratuity'].' The law still asks for it after '.(int) $rule->number('minimum_years', 5).' years of service ('.(int) $rule->number('fixed_term_minimum_years', 1).' on a fixed term).' : null,
                StatutoryItem::StatutoryBonus => $terms->offers($item) && $month->bonusWages <= $rule->number('eligibility_ceiling') ? self::LEFT_OUT['bonus'].' By law it is due every year on wages up to '.self::money($rule->number('eligibility_ceiling')).' a month.' : null,
                StatutoryItem::ProfessionalTax => $this->rules->levies($item, $terms->state, $terms->on) && ($tax = $this->rules->for($item, $terms->state, $terms->on)) !== null && array_sum(StatutoryMath::professionalTax($month->wagesFor(SalaryCount::ProfessionalTax), $tax, $terms->woman, $terms->aboveExemptAge)) > 0 ? self::LEFT_OUT['pt']." {$state} levies it on this pay." : null,
                StatutoryItem::LabourWelfareFund => $this->rules->levies($item, $terms->state, $terms->on) ? self::LEFT_OUT['lwf']." {$state} asks for it." : null,
            };
        }

        return array_values(array_filter($said));
    }

    private function levied(StatutoryItem $item, SalaryTerms $terms): bool
    {
        return $terms->gives($item) && $terms->state !== null && $this->rules->levies($item, $terms->state, $terms->on);
    }

    /**
     * @return array{group: string, key: string, label: string, monthly: float|null, yearly: float, note: string|null}
     */
    private function row(string $group, string $key, string $label, float $monthly, ?string $note = null): array
    {
        return ['group' => $group, 'key' => $key, 'label' => $label, 'monthly' => $monthly, 'yearly' => $monthly * 12, 'note' => $note];
    }

    /**
     * A row whose amount is not the same every month: the usual one, the exact year, and the other months in words.
     *
     * @param  array<int, float>  $months
     * @return array{group: string, key: string, label: string, monthly: float|null, yearly: float, note: string|null}
     */
    private function byMonth(string $group, string $key, string $label, array $months): array
    {
        $count = array_count_values(array_map(fn (float $amount): string => (string) $amount, $months));
        arsort($count);
        $usual = (float) array_key_first($count);
        $others = [];

        foreach ($months as $month => $amount) {
            if ($amount !== $usual) {
                $others[(string) $amount][] = CarbonImmutable::create(2026, $month)->format('F');
            }
        }

        $notes = array_map(fn (string|int $amount, array $names): string => self::money((float) $amount).' in '.collect($names)->join(', ', ' and '), array_keys($others), $others);

        return [
            'group' => $group,
            'key' => $key,
            'label' => $label,
            'monthly' => $usual > 0 ? round($usual) : null,
            'yearly' => round(array_sum($months)),
            'note' => $notes !== [] ? implode(', ', $notes) : null,
        ];
    }

    /**
     * "50% of CTC", "40% of Basic + Dearness allowance"; nothing for a fixed amount, a formula, the rest, an amount typed for this
     * person, or one that a least or a most decided instead of the percentage.
     *
     * @param  array<string, mixed>  $component
     */
    private function workedOut(array $component, SalaryTerms $terms, float $amount): ?string
    {
        $calculation = SalaryCalculation::from($component['calculation']);
        $typed = ($component['editable'] ?? false) && isset($terms->amounts[$component['key']]);
        $bounds = array_map(floatval(...), array_filter([$component['minimum'] ?? null, $component['maximum'] ?? null], is_numeric(...)));

        if (! $calculation->isPercent() || $typed || in_array($amount, $bounds, true)) {
            return null;
        }

        $names = array_column($terms->components, 'name', 'key');
        // As in HumIQ the variable pay is taken out of the rest only, not of the gross pay a percentage is taken from.
        $isBeforeVariable = $calculation === SalaryCalculation::PercentOfGross && $terms->variable > 0 && SalaryStructureDefinition::variableIsInsideCtc($terms->statutory);

        return self::percent((float) $component['value'] / 100).' of '.($calculation->base() ?? implode(' + ', array_map(fn (string $key): string => $names[$key], $component['of']))).($isBeforeVariable ? ' before the variable pay is taken out' : '');
    }

    private static function percent(float $rate): string
    {
        return rtrim(rtrim(number_format($rate * 100, 2), '0'), '.').'%';
    }

    private static function money(float $amount): string
    {
        return ClientCurrency::format($amount, floor($amount) === $amount ? 0 : 2);
    }
}
