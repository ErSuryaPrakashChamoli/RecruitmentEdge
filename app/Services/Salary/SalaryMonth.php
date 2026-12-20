<?php

namespace App\Services\Salary;

use App\Enums\SalaryCalculation;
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
 * - The company's PF, ESI and gratuity depend on the pay and the pay on them, so all are worked out in turns until none
 *   changes. Where rounding makes ESI or gratuity take turns for ever, the higher amount stays.
 * - ESI inside the CTC is worked out as if due, and dropped when the pay that leaves is above its limit.
 *
 * One thing is not HumIQ's: the company's welfare fund, which the owner wants part of the CTC (2026-12-20) and HumIQ pays
 * on top of it. It is given from outside and is nothing for a state without one.
 */
final class SalaryMonth
{
    /** What the formula of the rest calls the welfare fund. Not offered to administrators: HumIQ does not know it. */
    public const string WELFARE_FUND = 'lwf_employer';

    private const int TURNS = 20;

    /** @var array<string, float> what each component comes to, by key; the deductions too */
    public private(set) array $amounts = [];

    /** The company's share of PF. */
    public private(set) float $pf = 0.0;

    public private(set) float $pfWages = 0.0;

    public private(set) bool $hasEsi = false;

    public private(set) float $esiEmployer = 0.0;

    public private(set) float $esiEmployee = 0.0;

    public private(set) float $esiWages = 0.0;

    public private(set) float $gratuity = 0.0;

    /** Wages under the Labour Codes over all the pay. */
    public private(set) float $wages = 0.0;

    /** Whether the gratuity is part of the CTC. */
    public private(set) bool $gratuityInside;

    /** Whether it comes off the pay then. Where the CTC is added up it is added to it instead. */
    private readonly bool $gratuityComesOff;

    private readonly bool $addsUp;

    /** A twelfth of the CTC. */
    private readonly float $month;

    /** @var array<string, array<string, mixed>> the monthly components and the benefits, in the order they are worked out */
    private readonly array $parts;

    /** @var array<string, array<string, mixed>> */
    private readonly array $earnings;

    /** @var array<string, string|null> formula by key, null where an amount is typed */
    private readonly array $formulas;

    /** The component the gratuity inside the CTC comes off. */
    private readonly ?string $gives;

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

        $this->gratuityInside = $terms->gives(StatutoryItem::Gratuity) && $terms->isInsideCtc(StatutoryItem::Gratuity);
        $this->gratuityComesOff = $this->gratuityInside && ! $this->addsUp;
        $this->gives = $this->gratuityComesOff ? $this->givesForGratuity() : null;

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
        // Employer ESI comes out of the gross pay wherever a formula takes it out.
        $esiCounts = array_any($this->formulas, fn (?string $formula): bool => $formula !== null && in_array('esi_employer', SalaryFormula::names($formula), true));
        $gratuity = 0.0;
        $gratuityTried = [];
        $gratuityStays = false;
        $pf = null;
        $esi = null;
        $esiAssumed = true;
        $esiTried = [];
        $esiStays = false;

        for ($turn = 0; $turn < self::TURNS; $turn++) {
            $run = $this->run($gratuity, $pf, $esi, $esiAssumed, $esiCounts);
            $settled = $this->gratuityOn($run['amounts']);

            if (($this->wagesRule === null && $run['used']['gross'] === null || $run['used']['pf'] === null || abs($run['used']['pf'] - $run['pf']) < 0.005)
                && (! $this->gratuityComesOff || $gratuityStays || abs($settled - $gratuity) < 0.01)
                && ($run['used']['esi'] === null || $esiStays || abs($run['used']['esi'] - $run['esiTarget']) < 0.005)) {
                if ($run['used']['esi'] !== null && $esiAssumed && ! $run['esi']['covered']) {
                    [$esiAssumed, $esi, $esiStays] = [false, 0.0, false];

                    continue;
                }

                break;
            }

            if (($this->wagesRule !== null || $run['used']['gross'] !== null) && $run['used']['pf'] !== null) {
                $pf = $run['pf'];
            }

            if ($this->gratuityComesOff && ! $gratuityStays) {
                if (in_array($settled, $gratuityTried, true)) {
                    [$gratuity, $gratuityStays] = [max($gratuity, $settled), true];
                } else {
                    $gratuityTried[] = $gratuity;
                    $gratuity = $settled;
                }
            }

            if ($run['used']['esi'] !== null && ! $esiStays) {
                if (in_array($run['esiTarget'], $esiTried, true)) {
                    [$esi, $esiStays] = [max($run['esiTarget'], $run['used']['esi']), true];
                } else {
                    $esiTried[] = $run['used']['esi'];
                    $esi = $run['esiTarget'];
                }
            }
        }

        $this->amounts = $run['amounts'];
        $this->pf = $run['pf'];
        $this->pfWages = $this->pfWagesOf($run['amounts']);
        $this->esiWages = $this->esiWagesOf($run['amounts']);
        $this->esiEmployer = $esiCounts ? $run['used']['esi'] ?? 0.0 : $run['esi']['employer'];
        $this->esiEmployee = $run['esi']['employee'];
        $this->hasEsi = $run['esi']['covered'];
        $this->wages = $this->wagesOf($run['amounts'], array_keys($this->earnings), $this->core());
        $this->gratuity = $gratuityStays ? $gratuity : $settled;
        $this->amounts += $this->deductions($run['used']['pf'] ?? $run['pf'], $esiCounts ? $this->esiEmployer : null);
    }

    /**
     * Every component once, with the company's shares as known so far. The first time they are worked out on the components
     * above the one that asks for them.
     *
     * @return array{amounts: array<string, float>, used: array{pf: float|null, esi: float|null, gross: float|null}, pf: float, esi: array{covered: bool, employee: float, employer: float}, esiTarget: float}
     */
    private function run(float $gratuity, ?float $pf, ?float $esi, bool $esiAssumed, bool $esiCounts): array
    {
        $amounts = [];
        $used = ['pf' => null, 'esi' => null, 'gross' => null];
        $known = $this->known($amounts, $used, $gratuity, $pf, $esi, $esiCounts);

        foreach ($this->parts as $key => $component) {
            $formula = $this->formulas[$key];
            $amount = self::whole($formula !== null ? SalaryFormula::evaluate([...$component, 'formula' => $formula], $known) : (float) ($this->terms->amounts[$key] ?? 0));

            if ($key === $this->gives && array_intersect(['gratuity_ctc', 'gross_monthly'], SalaryFormula::names((string) $formula)) === []) {
                $amount = self::whole($amount - $gratuity);
            }

            $amounts[$key] = $amount;
        }

        return [
            'amounts' => $amounts,
            'used' => $used,
            'pf' => $this->pfOn($amounts),
            'esi' => $this->esiOn($amounts, assumed: false),
            'esiTarget' => $esiAssumed ? $this->esiOn($amounts, assumed: true)['employer'] : 0.0,
        ];
    }

    /**
     * What a formula can ask for, and a note of which of the company's shares it was given.
     *
     * @param  array<string, float>  $amounts  the components worked out so far
     * @param  array{pf: float|null, esi: float|null, gross: float|null}  $used
     */
    private function known(array &$amounts, array &$used, float $gratuity, ?float $pf, ?float $esi, bool $esiCounts): Closure
    {
        $position = SalaryFormula::position($this->terms->position);
        $fund = function () use (&$amounts, &$used, $pf): float {
            return $used['pf'] = $pf ?? $this->pfOn($amounts);
        };
        $insurance = function () use (&$amounts, &$used, $esi): float {
            return $used['esi'] = $esi ?? $this->esiOn($amounts, assumed: true)['employer'];
        };
        $inside = $this->gratuityComesOff ? $gratuity : 0.0;

        return function (string $name) use (&$amounts, &$used, $fund, $insurance, $inside, $esiCounts, $position): float|string|null {
            return match (true) {
                array_key_exists($name, $amounts) => $amounts[$name],
                $name === 'ctc_annual' => $this->terms->ctc,
                $name === 'ctc_monthly' => $this->month,
                $name === 'gross_monthly' => $used['gross'] = $this->addsUp
                    ? (float) array_sum(array_intersect_key($amounts, $this->earnings))
                    : round($this->month - $fund() - ($esiCounts ? $insurance() : 0.0) - $this->fund - $inside, 2),
                $name === 'variable_target_annual' => $this->terms->variable,
                $name === 'pf_employer' => $fund(),
                $name === 'esi_employer' => $insurance(),
                $name === 'gratuity_ctc' => $inside,
                $name === self::WELFARE_FUND => $this->fund,
                default => $position[$name] ?? null,
            };
        };
    }

    /**
     * What is taken off the pay besides the statutory items. Nothing is worked out from it, so it comes last.
     *
     * @return array<string, float>
     */
    private function deductions(float $pf, ?float $esi): array
    {
        $amounts = $this->amounts;
        $used = ['pf' => null, 'esi' => null, 'gross' => null];
        $known = $this->known($amounts, $used, $this->gratuity, $pf, $esi, $esi !== null);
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
    private function givesForGratuity(): ?string
    {
        return array_find_key(array_reverse($this->earnings, true), function (array $component, string $key): bool {
            $uses = $this->formulas[$key] !== null ? SalaryFormula::names($this->formulas[$key]) : [];

            return array_intersect($uses, ['ctc_monthly', 'ctc_annual', 'gross_monthly']) !== [] && array_intersect($uses, array_diff(array_keys($this->parts), [$key])) !== [];
        });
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
     */
    private function pfOn(array $amounts): float
    {
        return $this->terms->gives(StatutoryItem::ProvidentFund)
            ? StatutoryMath::providentFund($this->pfWagesOf($amounts), $this->rules->countryRule(StatutoryItem::ProvidentFund, $this->terms->on), $this->terms->pfStopsAtCeiling())['employer']
            : 0.0;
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
     * A whole rupee, half up from the paisa, and never below nothing.
     */
    public static function whole(float $amount): float
    {
        return round(max(0.0, round($amount, 2)));
    }
}
