<?php

namespace App\Services\Salary;

use App\Enums\SalaryCalculation;
use App\Enums\SalaryComponentCategory;
use App\Enums\SalaryComponentType;
use App\Enums\SalaryCount;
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
 *   Owner, 2026-12-22: the charges alone can be over the CTC too, the company's PF still in it; then nothing comes off for
 *   them (HumIQ's `pf_charges_in_ctc`).
 * - These amounts and the gratuity depend on the pay and the pay on them, so all are worked out in turns until none changes.
 *   Where rounding makes one take turns for ever, the higher amount stays, so the CTC is never exceeded. One that stayed
 *   while the others still moved goes back to what is due when the month holds with it.
 * - ESI and the statutory bonus are worked out as if due, and dropped when the pay that leaves is above their limit.
 * - What each amount goes by is what the administrator lets a component count for (SalaryCount). A reimbursement is pay, but
 *   no wages. The bonus paid every month is taken off the bonus still to set aside.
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

    /** @var array<int, string> keys of the components whose formula came to less than nothing, so they are paid as 0 */
    public private(set) array $belowZero = [];

    /** The company's share of PF. */
    public private(set) float $pf = 0.0;

    /** The PF administration and insurance (EDLI) charges. */
    public private(set) float $pfCharges = 0.0;

    public private(set) float $pfWages = 0.0;

    public private(set) bool $hasEsi = false;

    public private(set) float $esiEmployer = 0.0;

    public private(set) float $esiEmployee = 0.0;

    /** The wages the contributions to ESI go by. */
    public private(set) float $esiWages = 0.0;

    /** The wages that decide whether ESI covers the person at all. */
    public private(set) float $esiLimitWages = 0.0;

    public private(set) float $gratuity = 0.0;

    /** The statutory bonus to set aside for the month; nothing above its limit of wages. */
    public private(set) float $bonus = 0.0;

    /** The wages the statutory bonus goes by. */
    public private(set) float $bonusWages = 0.0;

    /** The statutory bonus already paid with the pay of the month. */
    public private(set) float $bonusPaid = 0.0;

    /** Wages under the Labour Codes over all the pay. */
    public private(set) float $wages = 0.0;

    /** Whether the gratuity is part of the CTC and comes off the pay. Where the CTC is added up it is added to it instead. */
    private readonly bool $gratuityComesOff;

    private readonly bool $addsUp;

    /** A twelfth of the CTC. */
    private readonly float $month;

    /** @var array<int, string> the SHARES that are part of the CTC */
    private readonly array $inside;

    /** @var array<string, array<string, mixed>> all but the variable pay and the figures for formulas, in the order they are worked out */
    private readonly array $parts;

    /** @var array<string, array<string, mixed>> what is paid to the person every month */
    private readonly array $paid;

    /** @var array<string, array<string, mixed>> of these, the ones that are wages: all but the reimbursements */
    private readonly array $earnings;

    /** @var array<string, float> the figures typed for the formulas, by key */
    private readonly array $inputs;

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
        $ofType = fn (SalaryComponentType ...$types): array => array_filter($terms->components, fn (array $component): bool => in_array(SalaryComponentType::from($component['type']), $types, true));
        $inputs = array_column($ofType(SalaryComponentType::Input), null, 'key');
        $this->inputs = array_map(fn (array $component): float => (float) ($terms->amounts[$component['key']] ?? 0), $inputs);
        $this->parts = $this->inOrder($ofType(SalaryComponentType::Earning, SalaryComponentType::Reimbursement, SalaryComponentType::Benefit, SalaryComponentType::Deduction));
        $this->paid = array_filter($this->parts, fn (array $component): bool => SalaryComponentType::from($component['type'])->isPaidMonthly());
        $this->earnings = array_filter($this->parts, fn (array $component): bool => $component['type'] === SalaryComponentType::Earning->value);
        $this->formulas = array_map(fn (array $component): ?string => $this->isTyped($component) ? null : ComponentFormulas::for($component, $this->parts + $inputs, $terms->statutory), $this->parts);
        $this->wagesRule = $terms->inIndia ? $rules->for(StatutoryRules::WAGES, null, $terms->on) : null;

        $this->inside = array_keys(array_filter([
            'pf' => $terms->isInsideCtc(StatutoryItem::ProvidentFund),
            'charges' => $terms->chargesInsideCtc(),
            'esi' => $terms->isInsideCtc(StatutoryItem::StateInsurance),
            'bonus' => $terms->gives(StatutoryItem::StatutoryBonus) && $terms->isInsideCtc(StatutoryItem::StatutoryBonus),
        ]));
        $this->gratuityComesOff = $terms->gives(StatutoryItem::Gratuity) && $terms->isInsideCtc(StatutoryItem::Gratuity) && ! $this->addsUp;
        $this->givesGratuity = $this->gratuityComesOff ? $this->takesTheRest() : null;
        $this->givesShares = $this->addsUp ? null : $this->takesTheRest() ?? $this->onlyFromTheCtc();

        $this->settle();
    }

    /**
     * Everything paid for the month, before anything is taken off.
     */
    public function gross(): float
    {
        return $this->sumOf($this->amounts, $this->countedFor(SalaryCount::Gross));
    }

    /**
     * The part of the pay something goes by: professional tax, the welfare fund, income tax.
     */
    public function wagesFor(SalaryCount $count): float
    {
        return $this->sumOf($this->amounts, array_intersect($this->countedFor($count), array_keys($this->earnings)));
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
        $this->belowZero = $run['belowZero'];
        $this->pf = $used['pf'] ?? $run['due']['pf'];
        $this->pfCharges = $used['charges'] ?? $run['due']['charges'];
        $this->pfWages = $this->pfWagesOf($run['amounts']);
        $this->esiWages = $this->esiWagesOf($run['amounts'], SalaryCount::InsuranceContributions);
        $this->esiLimitWages = $this->esiWagesOf($run['amounts'], SalaryCount::InsuranceLimit);
        $this->esiEmployer = $used['esi'] ?? $run['esi']['employer'];
        $this->esiEmployee = $run['esi']['employee'];
        $this->hasEsi = $run['covered']['esi'];
        $this->wages = $this->allWagesOf($run['amounts']);
        $this->gratuity = $used['gratuity'] ?? $run['due']['gratuity'];
        $this->bonusWages = $this->bonusWagesOf($run['amounts']);
        $this->bonusPaid = $this->bonusPaidIn($run['amounts']);
        $this->bonus = $used['bonus'] ?? ($run['covered']['bonus'] ? $run['due']['bonus'] : 0.0);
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
     * @return array{amounts: array<string, float>, belowZero: array<int, string>, used: array<string, float|null>, due: array<string, float>, esi: array{covered: bool, employee: float, employer: float}, covered: array{esi: bool, bonus: bool}}
     */
    private function run(array $taken, array $assumed): array
    {
        $amounts = [];
        $belowZero = [];
        $used = array_fill_keys(array_keys(self::SHARES), null);
        $share = function (string $share) use (&$amounts, &$used, $taken): float {
            return in_array($share, $this->inside, true) ? $used[$share] = $taken[$share] ?? $this->dueOn($amounts)[$share] : 0.0;
        };
        $known = $this->known($amounts, $share, $taken['gratuity']);

        foreach ($this->parts as $key => $component) {
            $formula = $this->formulas[$key];
            $amount = $formula !== null ? SalaryFormula::evaluate([...$component, 'formula' => $formula], $known) : (float) ($this->terms->amounts[$key] ?? 0);

            if ($amount < 0) {
                $belowZero[] = $key;
            }

            $amount = self::whole($amount);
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
            'belowZero' => $belowZero,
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
        $onAnOffer = SalaryFormula::onAnOffer($this->terms->position);
        $inside = $this->gratuityComesOff ? $gratuity : 0.0;

        return function (string $name) use (&$amounts, $share, $inside, $onAnOffer): float|string|null {
            return match (true) {
                array_key_exists($name, $amounts) => $amounts[$name],
                array_key_exists($name, $this->inputs) => $this->inputs[$name],
                $name === 'ctc_annual' => $this->terms->ctc,
                $name === 'ctc_monthly' => $this->month,
                $name === 'gross_monthly' => $this->addsUp
                    ? $this->sumOf($amounts, $this->countedFor(SalaryCount::Gross))
                    : round($this->month - array_sum(array_map($share, array_keys(self::SHARES))) - $this->fund - $inside, 2),
                $name === 'variable_target_annual' => $this->terms->variable,
                $name === 'pf_employer' => $share('pf'),
                $name === 'esi_employer' => $share('esi'),
                $name === 'gratuity_ctc' => $inside,
                default => $onAnOffer[$name] ?? null,
            };
        };
    }

    /**
     * The components as the administrator put them, but none before what it is worked out from, and the one that takes the
     * rest last. What is not paid out can be taken from a gross pay that is added up, so there it follows the pay.
     *
     * @param  array<int, array<string, mixed>>  $components
     * @return array<string, array<string, mixed>>
     */
    private function inOrder(array $components): array
    {
        $components = array_column($components, null, 'key');

        if ($this->addsUp) {
            uasort($components, fn (array $a, array $b): int => SalaryComponentType::from($b['type'])->isPaidMonthly() <=> SalaryComponentType::from($a['type'])->isPaidMonthly());
        }

        $isLast = fn (array $component): bool => $component['calculation'] === SalaryCalculation::Balance->value;
        $ordered = [];
        $put = function (string $key) use (&$put, &$ordered, $components): void {
            if (isset($ordered[$key])) {
                return;
            }

            // A structure whose components go round in a circle cannot be saved (SalaryStructureDefinition).
            foreach (array_intersect(SalaryStructureDefinition::takenFrom($components[$key], $components), array_keys($components)) as $before) {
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
     * The last part of the CTC paid every month that is worked out from the CTC less other components; null when there is
     * none.
     */
    private function takesTheRest(): ?string
    {
        $others = [...array_keys($this->parts), ...array_keys($this->inputs)];

        return array_find_key(array_reverse($this->paidInsideTheCtc(), true), function (array $component, string $key) use ($others): bool {
            $uses = $this->formulas[$key] !== null ? SalaryFormula::names($this->formulas[$key]) : [];

            return array_intersect($uses, SalaryFormula::OF_THE_CTC) !== [] && array_intersect($uses, array_diff($others, [$key])) !== [];
        });
    }

    /**
     * The only part of the CTC paid every month, when it is worked out from the CTC: all that is left of the CTC is that one.
     */
    private function onlyFromTheCtc(): ?string
    {
        $paid = $this->paidInsideTheCtc();
        $key = count($paid) === 1 ? array_key_first($paid) : null;

        return $key !== null && $this->formulas[$key] !== null && array_intersect(SalaryFormula::names($this->formulas[$key]), SalaryFormula::OF_THE_CTC) !== [] ? $key : null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function paidInsideTheCtc(): array
    {
        return array_filter($this->paid, fn (array $component): bool => SalaryStructureDefinition::countsFor($component, SalaryCount::Ctc));
    }

    /**
     * @param  array<string, mixed>  $component
     */
    private function isTyped(array $component): bool
    {
        return ($component['editable'] ?? false) && isset($this->terms->amounts[$component['key']]);
    }

    /**
     * @return array<int, string> keys of what is paid every month and counts for something
     */
    private function countedFor(SalaryCount $count): array
    {
        return array_keys(array_filter($this->paid, fn (array $component): bool => SalaryStructureDefinition::countsFor($component, $count)));
    }

    /**
     * @return array<int, string> keys of the components that are wages in full
     */
    private function core(): array
    {
        return $this->ofCategory((array) ($this->wagesRule->parameters['core'] ?? ['basic', 'da']));
    }

    /**
     * @param  array<int, string>  $categories  SalaryComponentCategory values
     * @return array<int, string> keys
     */
    private function ofCategory(array $categories): array
    {
        return array_keys(array_filter($this->earnings, fn (array $component): bool => in_array($component['category'], $categories, true)));
    }

    /**
     * @param  array<string, float>  $amounts
     * @param  array<int, string>  $keys
     */
    private function sumOf(array $amounts, array $keys): float
    {
        return round((float) array_sum(array_intersect_key($amounts, array_flip($keys))), 2);
    }

    /**
     * @param  array<string, float>  $amounts
     * @param  array<int, string>  $counted
     * @param  array<int, string>  $core
     */
    private function wagesOf(array $amounts, array $counted, array $core): float
    {
        return $this->wagesRule !== null
            ? StatutoryMath::wages($this->sumOf($amounts, $core), $this->sumOf($amounts, $counted), $this->wagesRule)
            : $this->sumOf($amounts, $core);
    }

    /**
     * Wages over all the pay, reimbursements included, as the gratuity goes by.
     *
     * @param  array<string, float>  $amounts
     */
    private function allWagesOf(array $amounts): float
    {
        $counted = $this->countedFor(SalaryCount::Gross);

        return $this->wagesOf($amounts, $counted, array_intersect($counted, $this->core()));
    }

    /**
     * @param  array<string, float>  $amounts
     */
    private function pfWagesOf(array $amounts): float
    {
        $inFull = array_keys(array_filter($this->earnings, SalaryStructureDefinition::countsForPf(...)));
        $counted = array_unique([...array_intersect($this->countedFor(SalaryCount::Gross), array_keys($this->earnings)), ...$inFull]);

        // Before the Labour Codes, and outside them, only what counts in full.
        return $this->wagesOf($amounts, $counted, $this->wagesRule !== null ? array_unique([...$inFull, ...$this->core()]) : $inFull);
    }

    /**
     * @param  array<string, float>  $amounts
     * @param  SalaryCount  $count  the contributions, or the limit of wages
     */
    private function esiWagesOf(array $amounts, SalaryCount $count): float
    {
        $counted = $this->countedFor($count);

        return $this->wagesOf($amounts, $counted, array_intersect($counted, $this->core()));
    }

    /**
     * @param  array<string, float>  $amounts
     * @param  bool  $assumed  as if the pay were within the limit
     * @return array{covered: bool, employee: float, employer: float}
     */
    private function esiOn(array $amounts, bool $assumed): array
    {
        $rule = $this->terms->gives(StatutoryItem::StateInsurance) ? $this->rules->countryRule(StatutoryItem::StateInsurance, $this->terms->on) : null;
        $wages = $this->esiWagesOf($amounts, SalaryCount::InsuranceContributions);
        $limited = $this->esiWagesOf($amounts, SalaryCount::InsuranceLimit);
        $isCovered = $rule !== null && ($assumed ? $wages > 0 : $limited > 0 && $limited <= StatutoryMath::insuranceCeiling($rule, $this->terms->withDisability));

        return $isCovered
            ? ['covered' => true, ...StatutoryMath::stateInsurance($wages, $limited, $rule)]
            : ['covered' => false, 'employee' => 0.0, 'employer' => 0.0];
    }

    /**
     * @param  array<string, float>  $amounts
     */
    private function gratuityOn(array $amounts): float
    {
        return $this->terms->gives(StatutoryItem::Gratuity)
            ? StatutoryMath::gratuity($this->allWagesOf($amounts), $this->rules->countryRule(StatutoryItem::Gratuity, $this->terms->on))
            : 0.0;
    }

    /**
     * @param  array<string, float>  $amounts
     */
    private function bonusWagesOf(array $amounts): float
    {
        return $this->sumOf($amounts, $this->ofCategory(self::BONUS_WAGES));
    }

    /**
     * @param  array<string, float>  $amounts
     */
    private function bonusPaidIn(array $amounts): float
    {
        return $this->sumOf($amounts, $this->ofCategory([SalaryComponentCategory::Bonus->value]));
    }

    /**
     * The statutory bonus to set aside for the month, as if the pay were within its limit.
     *
     * @param  array<string, float>  $amounts
     */
    private function bonusOn(array $amounts): float
    {
        return $this->terms->gives(StatutoryItem::StatutoryBonus)
            ? StatutoryMath::bonus($this->bonusWagesOf($amounts), $this->bonusPaidIn($amounts), $this->rules->countryRule(StatutoryItem::StatutoryBonus, $this->terms->on), $this->terms->bonusPercent())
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
