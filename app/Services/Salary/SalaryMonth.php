<?php

namespace App\Services\Salary;

use App\Enums\SalaryCalculation;
use App\Enums\SalaryComponentCategory;
use App\Enums\SalaryComponentType;
use App\Enums\StatutoryItem;
use Closure;
use DomainException;

/**
 * One month of a salary, worked out as HumIQ does it (hcms StructureFormulas::preview), step by step, so that the offer
 * says what the payslip will pay. Owner, 2026-12-20: HumIQ's rules are the right ones. Change this only after HumIQ
 * changed, and prove it with SalaryMatchesHumiqTest, whose figures come from HumIQ's own code.
 *
 * - A month is a twelfth of the whole CTC. The variable pay comes off the monthly pay only where a formula takes it off.
 * - Every component is a whole rupee, read by the ones after it. None is cut down when the CTC does not stretch to it.
 * - All the company pays by law comes out of the CTC: PF, the PF administration and insurance charges, ESI and the welfare
 *   fund. What the formula of the component that takes the rest does not name itself comes off that component.
 * - Two of them are a choice of the structure, there as here (owner, 2026-12-21): the company's PF with its charges can be
 *   paid over the CTC, then nothing comes off and formulas read it as 0; and the statutory bonus can be part of it, then a
 *   twelfth of the year's bonus comes off like the charges. The bonus goes by Basic and DA alone, as HumIQ's bonus runs.
 * - These amounts and the gratuity depend on the pay and the pay on them, so all are worked out in turns until none changes.
 *   Where rounding makes one take turns for ever, the higher amount stays, so the CTC is never exceeded. One that stayed
 *   while the others still moved goes back to what is due when the month holds with it.
 * - ESI and the statutory bonus are worked out as if due, and dropped when the pay that leaves is above their limit.
 * - The welfare fund is given from outside (SalaryCalculator::settled). It is nothing for a state without one.
 */
final class SalaryMonth
{
    private const int TURNS = 60;

    /** What the company pays by law, with its name in formulas. The charges and the bonus have none administrators can use. */
    private const array SHARES = ['pf' => 'pf_employer', 'charges' => 'pf_charges', 'esi' => 'esi_employer', 'bonus' => 'bonus'];

    /** The shares nobody is owed above a limit of wages. */
    private const array LIMITED = ['esi', 'bonus'];

    /** What a component counts as to be wages for the statutory bonus. */
    private const array BONUS_WAGES = [SalaryComponentCategory::Basic->value, SalaryComponentCategory::DearnessAllowance->value];

    /** @var array<string, float> what each component comes to, by key; the deductions too */
    public private(set) array $amounts = [];

    /** The company's share of PF. */
    public private(set) float $pf = 0.0;

    /** The PF administration and insurance (EDLI) charges. */
    public private(set) float $pfCharges = 0.0;

    public private(set) float $pfWages = 0.0;

    public private(set) bool $hasEsi = false;

    public private(set) float $esiEmployer = 0.0;

    public private(set) float $esiEmployee = 0.0;

    public private(set) float $esiWages = 0.0;

    public private(set) float $gratuity = 0.0;

    /** The statutory bonus to set aside for the month; nothing above its limit of wages. */
    public private(set) float $bonus = 0.0;

    /** The wages the statutory bonus goes by. */
    public private(set) float $bonusWages = 0.0;

    /** Wages under the Labour Codes over all the pay. */
    public private(set) float $wages = 0.0;

    /** Whether the gratuity is part of the CTC and comes off the pay. Where the CTC is added up it is added to it instead. */
    private readonly bool $gratuityComesOff;

    private readonly bool $addsUp;

    /** A twelfth of the CTC. */
    private readonly float $month;

    /** @var array<int, string> the SHARES that are part of the CTC */
    private readonly array $inside;

    /** @var array<string, array<string, mixed>> the monthly components and the benefits, in the order they are worked out */
    private readonly array $parts;

    /** @var array<string, array<string, mixed>> */
    private readonly array $earnings;

    /** @var array<string, string|null> formula by key, null where an amount is typed */
    private readonly array $formulas;

    /** The component the gratuity inside the CTC comes off. */
    private readonly ?string $givesGratuity;

    /** The component that gives up what the company pays by law. */
    private readonly ?string $givesShares;

    private readonly ?StatutoryRule $wagesRule;

    /**
     * @param  float  $fund  the company's share of the welfare fund to set aside each month
     *
     * @throws DomainException when a formula does not come to an amount
     */
    public function __construct(private readonly SalaryTerms $terms, private readonly StatutoryRules $rules, private readonly float $fund = 0.0)
    {
        $this->addsUp = SalaryStructureDefinition::addsUp($terms->components);
        $this->month = $this->addsUp ? 0.0 : round($terms->ctc / 12, 2);
        $this->parts = $this->inOrder(array_filter($terms->components, fn (array $component): bool => in_array($component['type'], [SalaryComponentType::Earning->value, SalaryComponentType::Benefit->value], true)));
        $this->earnings = array_filter($this->parts, fn (array $component): bool => $component['type'] === SalaryComponentType::Earning->value);
        $this->formulas = array_map(fn (array $component): ?string => $this->isTyped($component) ? null : ComponentFormulas::for($component, $this->parts, $terms->statutory), $this->parts);
        $this->wagesRule = $terms->inIndia ? $rules->for(StatutoryRules::WAGES, null, $terms->on) : null;

        $this->inside = array_keys(array_filter([
            'pf' => $terms->isInsideCtc(StatutoryItem::ProvidentFund),
            'charges' => $terms->isInsideCtc(StatutoryItem::ProvidentFund),
            'esi' => $terms->isInsideCtc(StatutoryItem::StateInsurance),
            'bonus' => $terms->gives(StatutoryItem::StatutoryBonus) && $terms->isInsideCtc(StatutoryItem::StatutoryBonus),
        ]));
        $this->gratuityComesOff = $terms->gives(StatutoryItem::Gratuity) && $terms->isInsideCtc(StatutoryItem::Gratuity) && ! $this->addsUp;
        $this->givesGratuity = $this->gratuityComesOff ? $this->takesTheRest() : null;
        $this->givesShares = $this->addsUp ? null : $this->takesTheRest() ?? $this->onlyFromTheCtc();

        $this->settle();
    }

    /**
     * @return array<string, float>
     */
    public function earnings(): array
    {
        return array_intersect_key($this->amounts, $this->earnings);
    }

    public function gross(): float
    {
        return (float) array_sum($this->earnings());
    }

    private function settle(): void
    {
        $taken = [...array_fill_keys(array_keys(self::SHARES), null), 'gratuity' => 0.0];
        $assumed = self::LIMITED;
        $tried = [];
        $stays = [];

        for ($turn = 0; $turn < self::TURNS; $turn++) {
            $run = $this->run($taken, $assumed);
            $used = $run['used'];
            $open = array_filter($run['due'], fn (float $due, string $share): bool => match (true) {
                $used[$share] === null => false,
                // The first time each formula has it on the components above its own, so an early one (Basic from the gross
                // pay) read too little of it: once more with one amount for all, also when the last one read what is due.
                $taken[$share] === null => true,
                isset($stays[$share]) => $due > $used[$share],
                default => $due !== $used[$share],
            }, ARRAY_FILTER_USE_BOTH);

            if ($open === []) {
                $above = array_filter($assumed, fn (string $share): bool => $used[$share] !== null && ! $run['covered'][$share]);

                if ($above === []) {
                    break;
                }

                // Nothing is due above the limit, so the others are worked out afresh on the pay that has it back.
                $taken = [...$taken, ...array_fill_keys($above, 0.0)];
                [$assumed, $tried, $stays] = [array_diff($assumed, $above), [], []];

                continue;
            }

            foreach ($open as $share => $due) {
                if (isset($stays[$share]) || in_array($due, $tried[$share] ?? [], true)) {
                    $stays[$share] = true;
                    $due = max($due, $used[$share]);
                }

                $tried[$share][] = $used[$share];
                $taken[$share] = $due;
            }
        }

        $run = $this->givenBack($run, $taken, $assumed);
        $used = $run['used'];
        $this->amounts = $run['amounts'];
        $this->pf = $used['pf'] ?? $run['due']['pf'];
        $this->pfCharges = $used['charges'] ?? $run['due']['charges'];
        $this->pfWages = $this->pfWagesOf($run['amounts']);
        $this->esiWages = $this->esiWagesOf($run['amounts']);
        $this->esiEmployer = $used['esi'] ?? $run['esi']['employer'];
        $this->esiEmployee = $run['esi']['employee'];
        $this->hasEsi = $run['covered']['esi'];
        $this->wages = $this->wagesOf($run['amounts'], array_keys($this->earnings), $this->core());
        $this->gratuity = $used['gratuity'] ?? $run['due']['gratuity'];
        $this->bonusWages = $this->bonusWagesOf($run['amounts']);
        $this->bonus = $used['bonus'] ?? ($run['covered']['bonus'] ? $run['due']['bonus'] : 0.0);
        $this->amounts += $this->deductions();
    }

    /**
     * The month with every amount that stayed too high put back to what is due, one at a time, unless that asks for more.
     *
     * @param  array<string, mixed>  $run  see run()
     * @param  array<string, float|null>  $taken
     * @param  array<int, string>  $assumed
     * @return array<string, mixed>
     */
    private function givenBack(array $run, array $taken, array $assumed): array
    {
        do {
            $isGivenBack = false;

            foreach (array_keys($run['due']) as $share) {
                if ($run['used'][$share] === null || $run['due'][$share] >= $run['used'][$share]) {
                    continue;
                }

                $less = [...$taken, $share => $run['due'][$share]];
                $trial = $this->run($less, $assumed);

                if ($trial['covered'] === $run['covered'] && ! array_any($trial['due'], fn (float $due, string $share): bool => $trial['used'][$share] !== null && $due > $trial['used'][$share])) {
                    [$run, $taken, $isGivenBack] = [$trial, $less, true];
                }
            }
        } while ($isGivenBack);

        return $run;
    }

    /**
     * Every component once, with what the company pays as known so far. The first time it is worked out on the components
     * above the one that asks for it. What is paid over the CTC is due all the same, but not used.
     *
     * @param  array<string, float|null>  $taken  by SHARES, and the gratuity
     * @param  array<int, string>  $assumed  the LIMITED shares still worked out as if the pay were within their limit
     * @return array{amounts: array<string, float>, used: array<string, float|null>, due: array<string, float>, esi: array{covered: bool, employee: float, employer: float}, covered: array{esi: bool, bonus: bool}}
     */
    private function run(array $taken, array $assumed): array
    {
        $amounts = [];
        $used = array_fill_keys(array_keys(self::SHARES), null);
        $share = function (string $share) use (&$amounts, &$used, $taken): float {
            return in_array($share, $this->inside, true) ? $used[$share] = $taken[$share] ?? $this->dueOn($amounts)[$share] : 0.0;
        };
        $known = $this->known($amounts, $share, $taken['gratuity']);

        foreach ($this->parts as $key => $component) {
            $formula = $this->formulas[$key];
            $amount = self::whole($formula !== null ? SalaryFormula::evaluate([...$component, 'formula' => $formula], $known) : (float) ($this->terms->amounts[$key] ?? 0));
            $names = SalaryFormula::names((string) $formula);

            if ($key === $this->givesGratuity && array_intersect(['gratuity_ctc', 'gross_monthly'], $names) === []) {
                $amount = self::whole($amount - $taken['gratuity']);
            }

            if ($key === $this->givesShares && ! in_array('gross_monthly', $names, true)) {
                $amount = self::whole($amount - array_sum(array_map($share, array_keys(array_diff(self::SHARES, $names)))) - $this->fund);
            }

            $amounts[$key] = $amount;
        }

        $due = $this->dueOn($amounts);
        $esi = $this->esiOn($amounts, assumed: false);
        $nothing = array_fill_keys(array_diff(array_intersect(self::LIMITED, $this->inside), $assumed), 0.0);

        return [
            'amounts' => $amounts,
            'used' => [...$used, 'gratuity' => $this->gratuityComesOff ? $taken['gratuity'] : null],
            'due' => [...$due, ...$nothing, 'gratuity' => $this->gratuityOn($amounts)],
            'esi' => $esi,
            'covered' => ['esi' => $esi['covered'], 'bonus' => $this->hasBonus($amounts)],
        ];
    }

    /**
     * What the company pays by law on these components, ESI and the bonus as if the pay were within their limit.
     *
     * @param  array<string, float>  $amounts
     * @return array<string, float> by SHARES
     */
    private function dueOn(array $amounts): array
    {
        $fund = $this->terms->gives(StatutoryItem::ProvidentFund)
            ? StatutoryMath::providentFund($this->pfWagesOf($amounts), $this->rules->countryRule(StatutoryItem::ProvidentFund, $this->terms->on), $this->terms->pfStopsAtCeiling())
            : ['employer' => 0.0, 'charges' => 0.0];

        return ['pf' => $fund['employer'], 'charges' => $fund['charges'], 'esi' => $this->esiOn($amounts, assumed: true)['employer'], 'bonus' => $this->bonusOn($amounts)];
    }

    /**
     * What a formula can ask for.
     *
     * @param  array<string, float>  $amounts  the components worked out so far
     * @param  Closure(string): float  $share  what comes out of the CTC for one of SHARES
     */
    private function known(array &$amounts, Closure $share, float $gratuity): Closure
    {
        $position = SalaryFormula::position($this->terms->position);
        $inside = $this->gratuityComesOff ? $gratuity : 0.0;

        return function (string $name) use (&$amounts, $share, $inside, $position): float|string|null {
            return match (true) {
                array_key_exists($name, $amounts) => $amounts[$name],
                $name === 'ctc_annual' => $this->terms->ctc,
                $name === 'ctc_monthly' => $this->month,
                $name === 'gross_monthly' => $this->addsUp
                    ? (float) array_sum(array_intersect_key($amounts, $this->earnings))
                    : round($this->month - array_sum(array_map($share, array_keys(self::SHARES))) - $this->fund - $inside, 2),
                $name === 'variable_target_annual' => $this->terms->variable,
                $name === 'pf_employer' => $share('pf'),
                $name === 'esi_employer' => $share('esi'),
                $name === 'gratuity_ctc' => $inside,
                default => $position[$name] ?? null,
            };
        };
    }

    /**
     * What is taken off the pay besides the statutory items. Nothing is worked out from it, so it comes last.
     *
     * @return array<string, float>
     */
    private function deductions(): array
    {
        $amounts = $this->amounts;
        $paid = array_intersect_key(['pf' => $this->pf, 'charges' => $this->pfCharges, 'esi' => $this->esiEmployer, 'bonus' => $this->bonus], array_flip($this->inside));
        $known = $this->known($amounts, fn (string $share): float => $paid[$share] ?? 0.0, $this->gratuity);
        $deductions = [];

        foreach ($this->terms->components as $component) {
            if ($component['type'] === SalaryComponentType::Deduction->value) {
                $formula = $this->isTyped($component) ? null : ComponentFormulas::for($component, $this->parts, $this->terms->statutory);
                $deductions[$component['key']] = self::whole($formula !== null ? SalaryFormula::evaluate([...$component, 'formula' => $formula], $known) : (float) ($this->terms->amounts[$component['key']] ?? 0));
            }
        }

        return $deductions;
    }

    /**
     * The components as the administrator put them, but none before what it is worked out from, and the one that takes the
     * rest last. A benefit can be taken from a gross pay that is added up, so there the benefits follow the pay.
     *
     * @param  array<int, array<string, mixed>>  $components
     * @return array<string, array<string, mixed>>
     */
    private function inOrder(array $components): array
    {
        $components = array_column($components, null, 'key');

        if ($this->addsUp) {
            uasort($components, fn (array $a, array $b): int => ($a['type'] === SalaryComponentType::Benefit->value) <=> ($b['type'] === SalaryComponentType::Benefit->value));
        }

        $isLast = fn (array $component): bool => $component['calculation'] === SalaryCalculation::Balance->value;
        $ordered = [];
        $put = function (string $key) use (&$put, &$ordered, $components): void {
            if (isset($ordered[$key])) {
                return;
            }

            // A structure whose components go round in a circle cannot be saved (SalaryStructureDefinition).
            foreach (SalaryStructureDefinition::takenFrom($components[$key], $components) as $before) {
                $put($before);
            }

            $ordered[$key] = $components[$key];
        };

        foreach ([...array_keys(array_filter($components, fn (array $component): bool => ! $isLast($component))), ...array_keys(array_filter($components, $isLast))] as $key) {
            $put($key);
        }

        return $ordered;
    }

    /**
     * The last monthly component worked out from the CTC less other components; null when there is none.
     */
    private function takesTheRest(): ?string
    {
        return array_find_key(array_reverse($this->earnings, true), function (array $component, string $key): bool {
            $uses = $this->formulas[$key] !== null ? SalaryFormula::names($this->formulas[$key]) : [];

            return array_intersect($uses, ['ctc_monthly', 'ctc_annual', 'gross_monthly']) !== [] && array_intersect($uses, array_diff(array_keys($this->parts), [$key])) !== [];
        });
    }

    /**
     * The only monthly component, when it is worked out from the CTC: all that is left of the CTC is that one.
     */
    private function onlyFromTheCtc(): ?string
    {
        $key = count($this->earnings) === 1 ? array_key_first($this->earnings) : null;

        return $key !== null && $this->formulas[$key] !== null && array_intersect(SalaryFormula::names($this->formulas[$key]), ['ctc_monthly', 'ctc_annual', 'gross_monthly']) !== [] ? $key : null;
    }

    /**
     * @param  array<string, mixed>  $component
     */
    private function isTyped(array $component): bool
    {
        return ($component['editable'] ?? false) && isset($this->terms->amounts[$component['key']]);
    }

    /**
     * @return array<int, string> keys of the components that are wages in full
     */
    private function core(): array
    {
        $core = (array) ($this->wagesRule->parameters['core'] ?? ['basic', 'da']);

        return array_keys(array_filter($this->earnings, fn (array $component): bool => in_array($component['category'], $core, true)));
    }

    /**
     * @param  array<string, float>  $amounts
     * @param  array<int, string>  $counted
     * @param  array<int, string>  $core
     */
    private function wagesOf(array $amounts, array $counted, array $core): float
    {
        $sum = fn (array $keys): float => round((float) array_sum(array_intersect_key($amounts, array_flip($keys))), 2);

        return $this->wagesRule !== null ? StatutoryMath::wages($sum($core), $sum($counted), $this->wagesRule) : $sum($core);
    }

    /**
     * @param  array<string, float>  $amounts
     */
    private function pfWagesOf(array $amounts): float
    {
        return $this->wagesOf($amounts, array_keys($this->earnings), array_keys(array_filter($this->earnings, SalaryStructureDefinition::countsForPf(...))));
    }

    /**
     * @param  array<string, float>  $amounts
     */
    private function esiWagesOf(array $amounts): float
    {
        $counted = array_keys(array_filter($this->earnings, SalaryStructureDefinition::countsForEsi(...)));

        return $this->wagesOf($amounts, $counted, array_intersect($counted, $this->core()));
    }

    /**
     * @param  array<string, float>  $amounts
     * @param  bool  $assumed  as if the pay were within the limit
     * @return array{covered: bool, employee: float, employer: float}
     */
    private function esiOn(array $amounts, bool $assumed): array
    {
        $wages = $this->esiWagesOf($amounts);
        $rule = $this->terms->gives(StatutoryItem::StateInsurance) ? $this->rules->countryRule(StatutoryItem::StateInsurance, $this->terms->on) : null;

        if ($rule === null || $wages <= 0 || (! $assumed && $wages > StatutoryMath::insuranceCeiling($rule, $this->terms->withDisability))) {
            return ['covered' => false, 'employee' => 0.0, 'employer' => 0.0];
        }

        return ['covered' => true, ...StatutoryMath::stateInsurance($wages, $rule)];
    }

    /**
     * @param  array<string, float>  $amounts
     */
    private function gratuityOn(array $amounts): float
    {
        return $this->terms->gives(StatutoryItem::Gratuity)
            ? StatutoryMath::gratuity($this->wagesOf($amounts, array_keys($this->earnings), $this->core()), $this->rules->countryRule(StatutoryItem::Gratuity, $this->terms->on))
            : 0.0;
    }

    /**
     * @param  array<string, float>  $amounts
     */
    private function bonusWagesOf(array $amounts): float
    {
        $counted = array_filter($this->earnings, fn (array $component): bool => in_array($component['category'], self::BONUS_WAGES, true));

        return round((float) array_sum(array_intersect_key($amounts, $counted)), 2);
    }

    /**
     * The statutory bonus of the month, as if the pay were within its limit.
     *
     * @param  array<string, float>  $amounts
     */
    private function bonusOn(array $amounts): float
    {
        return $this->terms->gives(StatutoryItem::StatutoryBonus)
            ? StatutoryMath::bonus($this->bonusWagesOf($amounts), $this->rules->countryRule(StatutoryItem::StatutoryBonus, $this->terms->on))
            : 0.0;
    }

    /**
     * Whether the statutory bonus is due on this pay.
     *
     * @param  array<string, float>  $amounts
     */
    private function hasBonus(array $amounts): bool
    {
        return $this->terms->gives(StatutoryItem::StatutoryBonus)
            && $this->bonusWagesOf($amounts) <= $this->rules->countryRule(StatutoryItem::StatutoryBonus, $this->terms->on)->number('eligibility_ceiling');
    }

    /**
     * A whole rupee, half up from the paisa, and never below nothing.
     */
    public static function whole(float $amount): float
    {
        return round(max(0.0, round($amount, 2)));
    }
}
