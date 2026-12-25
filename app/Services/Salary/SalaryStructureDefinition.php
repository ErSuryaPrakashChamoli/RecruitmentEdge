<?php

namespace App\Services\Salary;

use App\Enums\EmploymentType;
use App\Enums\PayBasis;
use App\Enums\SalaryCalculation;
use App\Enums\SalaryComponentCategory;
use App\Enums\SalaryComponentType;
use App\Enums\SalaryCount;
use App\Enums\StatutoryItem;
use DomainException;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * What a salary structure is made of, and the structures to start from. A structure is checked here every time it is saved
 * (SalaryStructure::booted), wherever it comes from, so the calculator never meets one that cannot be worked out.
 */
final class SalaryStructureDefinition
{
    /**
     * The keys of the rows the calculator adds itself.
     *
     * @var array<int, string>
     */
    private const array RESERVED = ['bonus', 'variable', 'income_tax', 'gratuity', 'pt', 'pf_employer', 'pf_employee', 'pf_charges', 'esi_employer', 'esi_employee', 'lwf_employer', 'lwf_employee'];

    public const string ONE_TAKES_THE_REST = 'One component paid every month must take the rest of the CTC, and only one, so that the parts add up to it. Usually that is the special allowance.';

    /** The entry of SalaryStructure::$statutory that says whether the variable pay is part of the CTC. */
    public const string VARIABLE_PAY = 'variable';

    /** Starts the key a component has on a form until it is saved for the first time. No kept key has a dash in it. */
    private const string PASSING = 'new-';

    /**
     * The components as they are kept: a key of its own for each (offers and other components refer to it, so it never
     * changes), numbers as numbers, and only what applies to the kind of component.
     *
     * @param  array<int|string, array<string, mixed>>|null  $components
     * @return array<int, array<string, mixed>>
     *
     * @throws DomainException when the structure cannot be worked out
     */
    public static function components(?array $components): array
    {
        $kept = [];

        foreach (array_values($components ?? []) as $component) {
            $type = self::enum(SalaryComponentType::class, $component['type'] ?? null);
            $calculation = $type === SalaryComponentType::Input ? SalaryCalculation::PerOffer : self::enum(SalaryCalculation::class, $component['calculation'] ?? null);
            $name = Str::squish((string) ($component['name'] ?? ''));

            if ($name === '' || $type === null || $calculation === null) {
                throw new DomainException('Every component needs a name, a kind and a way to work it out.');
            }

            if (! in_array($calculation, SalaryCalculation::for($type), true)) {
                throw new DomainException($type === SalaryComponentType::Variable
                    ? "{$name}: variable pay is a percentage of the CTC, a fixed amount, a formula, or typed on each offer."
                    : "{$name}: only a component paid every month can take the rest of the CTC.");
            }

            $hasValue = ! in_array($calculation, [SalaryCalculation::Balance, SalaryCalculation::PerOffer, SalaryCalculation::Formula], true);
            $value = $hasValue ? self::number($component['value'] ?? null) : null;
            [$minimum, $maximum] = $calculation->isPercent() ? [self::number($component['minimum'] ?? null), self::number($component['maximum'] ?? null)] : [null, null];

            if ($hasValue && ($value === null || $value < 0)) {
                throw new DomainException("{$name}: enter ".($calculation->isPercent() ? 'the percentage.' : 'the amount.'));
            }

            if ($calculation->isShareOfPay() && $value > 100) {
                throw new DomainException("{$name}: a percentage cannot be more than 100.");
            }

            if ($minimum !== null && $maximum !== null && $minimum > $maximum) {
                throw new DomainException("{$name}: the least cannot be more than the most.");
            }

            $kept[] = [
                'key' => filled($component['key'] ?? null) ? (string) $component['key'] : null,
                'name' => $name,
                'type' => $type->value,
                'category' => $type === SalaryComponentType::Earning ? (self::enum(SalaryComponentCategory::class, $component['category'] ?? null) ?? SalaryComponentCategory::Other)->value : null,
                'calculation' => $calculation->value,
                'value' => $value,
                'of' => $calculation === SalaryCalculation::PercentOfComponents ? array_values(array_unique(array_map(strval(...), (array) ($component['of'] ?? [])))) : [],
                'formula' => $calculation === SalaryCalculation::Formula ? trim((string) ($component['formula'] ?? '')) : null,
                'minimum' => $minimum,
                'maximum' => $maximum,
                'editable' => $calculation === SalaryCalculation::PerOffer || ($calculation !== SalaryCalculation::Balance && (bool) ($component['editable'] ?? false)),
                ...($type === SalaryComponentType::Earning ? ['pf_wages' => self::countsForPf($component)] : []),
                ...(($notFor = self::notFor([...$component, 'type' => $type->value])) !== [] ? ['not_for' => $notFor] : []),
            ];
        }

        $kept = self::withKeys($kept);
        self::check($kept);

        return $kept;
    }

    /**
     * Whether the CTC is added up from the components, as amounts given for each person, instead of being split: then none
     * is worked out from the CTC, neither the usual ways nor by a formula.
     *
     * @param  array<int|string, array<string, mixed>>|null  $components
     */
    public static function addsUp(?array $components): bool
    {
        return ! array_any($components ?? [], self::needsTheCtc(...));
    }

    /**
     * @param  array<string, mixed>  $component
     */
    private static function needsTheCtc(array $component): bool
    {
        $type = self::enum(SalaryComponentType::class, $component['type'] ?? null) ?? SalaryComponentType::Earning;
        $calculation = self::enum(SalaryCalculation::class, $component['calculation'] ?? null);

        return $calculation === SalaryCalculation::Formula
            ? array_intersect(self::namesIn($component), array_diff(array_keys(SalaryFormula::PAY), SalaryFormula::payFor($type, addsUp: true))) !== []
            : (bool) $calculation?->needsTheCtc($type);
    }

    /**
     * What the formula of a component names; nothing while it cannot be read, as half typed on a form.
     *
     * @param  array<string, mixed>  $component
     * @return array<int, string>
     */
    private static function namesIn(array $component): array
    {
        try {
            return SalaryFormula::names((string) ($component['formula'] ?? ''));
        } catch (RuntimeException) {
            return [];
        }
    }

    /**
     * What the administrator left a component out of. Until 2026-12-21 there was only one such choice, ESI (`esi_exempt`).
     *
     * @param  array<string, mixed>  $component
     * @return array<int, string> SalaryCount values, in their order
     */
    public static function notFor(array $component): array
    {
        $type = self::enum(SalaryComponentType::class, $component['type'] ?? null) ?? SalaryComponentType::Earning;
        $chosen = $component['not_for'] ?? (($component['esi_exempt'] ?? false) ? [SalaryCount::InsuranceContributions->value, SalaryCount::InsuranceLimit->value] : []);

        return array_values(array_intersect(array_column(SalaryCount::for($type), 'value'), array_map(strval(...), (array) $chosen)));
    }

    /**
     * Whether a component counts for something: everything its kind counts for that it was not left out of.
     *
     * @param  array<string, mixed>  $component  as it is kept
     */
    public static function countsFor(array $component, SalaryCount $count): bool
    {
        return in_array($count, SalaryCount::for(SalaryComponentType::from($component['type'])), true) && ! in_array($count->value, self::notFor($component), true);
    }

    /**
     * Whether a monthly component is wages for PF, in full. Basic and dearness allowance always are; of the others half of
     * all the pay counts anyway, as the Labour Codes say.
     *
     * @param  array<string, mixed>  $component
     */
    public static function countsForPf(array $component): bool
    {
        return in_array(self::enum(SalaryComponentCategory::class, $component['category'] ?? null), [SalaryComponentCategory::Basic, SalaryComponentCategory::DearnessAllowance], true)
            || (bool) ($component['pf_wages'] ?? false);
    }

    /**
     * Whether the variable pay is part of the CTC, so that the monthly pay is what is left of it. If not the whole CTC is
     * paid every month and the variable pay comes on top of it, as in HumIQ's Standard structure.
     *
     * @param  array<string, array<string, mixed>>|null  $statutory
     */
    public static function variableIsInsideCtc(?array $statutory): bool
    {
        return (bool) ($statutory[self::VARIABLE_PAY]['in_ctc'] ?? false);
    }

    /**
     * Whether the structure has the PF administration and insurance charges in the CTC where the company's PF is in it (owner,
     * 2026-12-22, as HumIQ's `pf_charges_in_ctc`). Until somebody chooses they are, as before the choice. Where the company's
     * PF is over the CTC the charges go with it, whatever this says: ask SalaryTerms::chargesInsideCtc().
     *
     * @param  array<string, mixed>  $setting  the entry of the PF in SalaryStructure::$statutory
     */
    public static function chargesAreInsideCtc(array $setting): bool
    {
        return (bool) ($setting['charges_in_ctc'] ?? true);
    }

    /**
     * What each component is called in a formula: its key, or the one it gets when it is saved. The variable pay has a name
     * of its own (variable_target_annual).
     *
     * @param  array<int|string, array<string, mixed>>  $components  as they stand on a form
     * @return array<string, string> key => name
     */
    public static function formulaNames(array $components): array
    {
        $named = array_values(array_filter($components, fn (array $component): bool => filled($component['name'] ?? null)));
        $keys = self::keys($named);

        return collect($named)
            ->filter(fn (array $component): bool => self::enum(SalaryComponentType::class, $component['type'] ?? null) !== SalaryComponentType::Variable)
            ->mapWithKeys(fn (array $component, int $place): array => [$keys[$place] => Str::squish((string) $component['name'])])
            ->all();
    }

    /**
     * Components for a form: one without a key gets a passing one, so that another component can already refer to it, and
     * what it is left out of is the way it is kept now.
     *
     * @param  array<int|string, array<string, mixed>>  $components
     * @return array<int|string, array<string, mixed>>
     */
    public static function forForm(array $components): array
    {
        return array_map(fn (array $component): array => [...$component, 'key' => $component['key'] ?? self::passingKey(), 'not_for' => self::notFor($component)], $components);
    }

    public static function passingKey(): string
    {
        return self::PASSING.Str::lower(Str::random(12));
    }

    /**
     * The statutory items as they are kept, every one of them, switched on or off, whether the variable pay is part of the
     * CTC, and whether the candidate's letter shows the estimated income tax.
     *
     * @param  array<string, array<string, mixed>>|null  $statutory
     * @return array<string, array<string, mixed>>
     */
    public static function statutory(?array $statutory): array
    {
        return collect(StatutoryItem::cases())->mapWithKeys(function (StatutoryItem $item) use ($statutory): array {
            $given = $statutory[$item->value] ?? [];

            return [$item->value => [
                'on' => (bool) ($given['on'] ?? false),
                'optional' => (bool) ($given['optional'] ?? false),
                ...($item->hasCtcChoice() ? ['in_ctc' => $item->isInsideCtc($given)] : []),
                ...($item === StatutoryItem::ProvidentFund ? ['charges_in_ctc' => self::chargesAreInsideCtc($given), 'basis' => ($given['basis'] ?? 'ceiling') === 'actual' ? 'actual' : 'ceiling'] : []),
                // Until somebody enters one the company pays the least the law asks for.
                ...($item === StatutoryItem::StatutoryBonus && ($percent = self::number($given['percent'] ?? null)) > 0 ? ['percent' => round($percent, 2)] : []),
            ]];
        })->put(self::VARIABLE_PAY, ['in_ctc' => self::variableIsInsideCtc($statutory)])
            ->put(StatutoryRules::INCOME_TAX, ['in_letter' => (bool) ($statutory[StatutoryRules::INCOME_TAX]['in_letter'] ?? false)])->all();
    }

    /**
     * The structures an administrator can start from. The first three are HumIQ's: its Standard structure, the ready-made one
     * of its structure builder, and the one its payroll is tested with. Keep them as they are there. The two for consultants
     * (owner, 2026-12-24) pay referral fees less TDS: the 10% is only a start, the administrator sets the rate that applies.
     *
     * @return array<string, array{label: string, components: array<int, array<string, mixed>>, statutory: array<string, array<string, mixed>>, pay_basis?: PayBasis, applies_to?: array<string, list<string>>}>
     */
    public static function presets(): array
    {
        $special = self::earning('Special allowance', SalaryComponentCategory::Other, SalaryCalculation::Balance);

        return [
            'standard' => [
                'label' => 'Standard, as in HumIQ: Basic 40% of CTC, HRA 50% of Basic, conveyance, special allowance',
                'components' => [
                    self::earning('Basic', SalaryComponentCategory::Basic, SalaryCalculation::PercentOfCtc, 40),
                    self::earning('House rent allowance (HRA)', SalaryComponentCategory::HouseRent, SalaryCalculation::PercentOfBasic, 50),
                    self::earning('Conveyance allowance', SalaryComponentCategory::Other, SalaryCalculation::PerOffer, editable: true),
                    $special,
                ],
                'statutory' => self::allGiven(),
            ],
            'half_basic' => [
                'label' => 'Basic 50% of CTC, HRA 40% of Basic, special allowance',
                'components' => [
                    self::earning('Basic', SalaryComponentCategory::Basic, SalaryCalculation::PercentOfCtc, 50),
                    self::earning('House rent allowance (HRA)', SalaryComponentCategory::HouseRent, SalaryCalculation::PercentOfBasic, 40),
                    $special,
                ],
                'statutory' => self::allGiven(),
            ],
            'minimum_basic' => [
                'label' => 'Basic 50% but at least ₹25,000, HRA up to 50% of Basic, gratuity part of the CTC',
                'components' => [
                    self::earning('Basic', SalaryComponentCategory::Basic, SalaryCalculation::PercentOfCtc, 50, minimum: 25000),
                    self::earning('House rent allowance (HRA)', SalaryComponentCategory::HouseRent, SalaryCalculation::Formula, formula: 'min(basic * 0.50, gross_monthly - basic)'),
                    $special,
                ],
                'statutory' => array_replace_recursive(self::allGiven(), [StatutoryItem::Gratuity->value => ['in_ctc' => true]]),
            ],
            'amounts' => [
                'label' => 'Amounts typed for each person, and the CTC is added up',
                'components' => [
                    self::earning('Basic', SalaryComponentCategory::Basic, SalaryCalculation::PerOffer, editable: true),
                    self::earning('House rent allowance (HRA)', SalaryComponentCategory::HouseRent, SalaryCalculation::PercentOfBasic, 40, editable: true),
                    self::earning('Special allowance', SalaryComponentCategory::Other, SalaryCalculation::PerOffer, editable: true),
                ],
                'statutory' => self::allGiven(),
            ],
            'fixed_pay' => [
                'label' => 'One fixed amount, nothing statutory (stipend or consultant)',
                'components' => [self::earning('Monthly pay', SalaryComponentCategory::Basic, SalaryCalculation::Balance)],
                'statutory' => [],
            ],
            'consultant_fixed' => [
                'label' => 'Consultant, fixed pay: referral fees less TDS (10%, set the rate that applies), nothing statutory',
                'components' => [
                    self::earning('Referral fees', SalaryComponentCategory::Other, SalaryCalculation::Balance),
                    self::ofType(SalaryComponentType::Deduction, self::earning('TDS', SalaryComponentCategory::Other, SalaryCalculation::Formula, formula: 'referral_fees * 0.10')),
                ],
                'statutory' => [],
                'pay_basis' => PayBasis::Fixed,
                'applies_to' => ['employment_types' => [EmploymentType::Consultant->value]],
            ],
            'consultant_commission' => [
                'label' => 'Consultant on commission: business × commission % = referral fees, less TDS (10%, set the rate that applies)',
                'components' => [
                    self::ofType(SalaryComponentType::Input, self::earning('Business per month', SalaryComponentCategory::Other, SalaryCalculation::PerOffer, editable: true)),
                    self::ofType(SalaryComponentType::Input, self::earning('Commission percent', SalaryComponentCategory::Other, SalaryCalculation::PerOffer, editable: true)),
                    self::earning('Referral fees', SalaryComponentCategory::Other, SalaryCalculation::Formula, formula: 'business_per_month * commission_percent / 100'),
                    self::ofType(SalaryComponentType::Deduction, self::earning('TDS', SalaryComponentCategory::Other, SalaryCalculation::Formula, formula: 'referral_fees * 0.10')),
                ],
                'statutory' => [],
                'pay_basis' => PayBasis::Commission,
                'applies_to' => ['employment_types' => [EmploymentType::Consultant->value]],
            ],
        ];
    }

    /**
     * Every statutory item but the bonus; gratuity and the variable pay over the CTC, as in HumIQ's Standard structure.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function allGiven(): array
    {
        return array_map(
            fn (bool $on): array => ['on' => $on, 'optional' => true],
            [
                StatutoryItem::ProvidentFund->value => true,
                StatutoryItem::StateInsurance->value => true,
                StatutoryItem::Gratuity->value => true,
                StatutoryItem::StatutoryBonus->value => false,
                StatutoryItem::ProfessionalTax->value => true,
                StatutoryItem::LabourWelfareFund->value => true,
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function earning(string $name, SalaryComponentCategory $category, SalaryCalculation $calculation, ?float $value = null, ?float $minimum = null, ?string $formula = null, bool $editable = false): array
    {
        return [
            'name' => $name,
            'type' => SalaryComponentType::Earning->value,
            'category' => $category->value,
            'calculation' => $calculation->value,
            'value' => $value,
            'of' => [],
            'formula' => $formula,
            'minimum' => $minimum,
            'maximum' => null,
            'editable' => $editable,
        ];
    }

    /**
     * A component of a starting point as another kind.
     *
     * @param  array<string, mixed>  $component
     * @return array<string, mixed>
     */
    private static function ofType(SalaryComponentType $type, array $component): array
    {
        return [...$component, 'type' => $type->value];
    }

    /**
     * @param  array<int, array<string, mixed>>  $components
     */
    private static function check(array $components): void
    {
        $isBalance = fn (array $component): bool => $component['calculation'] === SalaryCalculation::Balance->value;
        $basic = array_filter($components, fn (array $component): bool => $component['category'] === SalaryComponentCategory::Basic->value);
        $names = array_map(fn (array $component): string => mb_strtolower($component['name']), $components);

        $addsUp = self::addsUp($components);

        if (! array_any($components, fn (array $component): bool => SalaryComponentType::from($component['type'])->isPaidMonthly())) {
            throw new DomainException('A salary needs at least one component that is paid every month.');
        }

        if (($onTop = array_find($components, fn (array $component): bool => $isBalance($component) && ! self::countsFor($component, SalaryCount::Ctc))) !== null) {
            throw new DomainException("{$onTop['name']} is paid on top of the CTC, so it cannot take the rest of it.");
        }

        if (count(array_filter($components, $isBalance)) > 1 || (! $addsUp && ! self::somethingTakesTheRest($components))) {
            throw new DomainException(self::ONE_TAKES_THE_REST);
        }

        if (count($names) !== count(array_unique($names))) {
            throw new DomainException('Two components have the same name.');
        }

        $variable = array_filter($components, fn (array $component): bool => $component['type'] === SalaryComponentType::Variable->value && $component['calculation'] === SalaryCalculation::PercentOfCtc->value);

        if (array_sum(array_column($variable, 'value')) >= 100) {
            throw new DomainException('The variable pay takes all of the CTC, so nothing is left for the monthly pay.');
        }

        $others = array_column(array_filter($components, fn (array $component): bool => $component['type'] !== SalaryComponentType::Variable->value), null, 'key');

        foreach ($components as $component) {
            $name = $component['name'];

            if ($component['calculation'] === SalaryCalculation::PercentOfBasic->value) {
                if (in_array($component, $basic, true)) {
                    throw new DomainException("{$name} counts as Basic, so it cannot be a percentage of Basic.");
                }

                if ($basic === []) {
                    throw new DomainException("{$name} is a percentage of Basic, but no component counts as Basic.");
                }
            }

            if ($component['calculation'] === SalaryCalculation::PercentOfComponents->value) {
                if ($component['of'] === [] || array_diff($component['of'], array_keys($others)) !== []) {
                    throw new DomainException("{$name}: choose the components it is a percentage of.");
                }

                if (in_array($component['key'], $component['of'], true)) {
                    throw new DomainException("{$name} cannot be a percentage of itself.");
                }
            }

            if ($component['calculation'] === SalaryCalculation::Formula->value) {
                SalaryFormula::check($component, array_keys($others), $addsUp);
            }
        }

        // A part of the CTC has to be known before the rest is, and before the ones taken from it.
        foreach (array_filter($others, fn (array $component): bool => ! $isBalance($component)) as $component) {
            $name = $component['name'];

            foreach (self::leadsTo($component, $others) as $key) {
                if ($isBalance($others[$key]) && self::countsFor($component, SalaryCount::Ctc)) {
                    throw new DomainException("{$name} is worked out from {$others[$key]['name']}, but {$others[$key]['name']} is what is left after it. Work out one of them another way.");
                }

                if ($key === $component['key']) {
                    throw new DomainException("{$name} is worked out from something that is itself worked out from {$name}. Work out one of them another way.");
                }
            }
        }
    }

    /**
     * Whether the parts add up to the CTC: a component is the rest of it, or a formula takes the CTC less another component,
     * or all of it is one component.
     *
     * @param  array<int, array<string, mixed>>  $components
     */
    private static function somethingTakesTheRest(array $components): bool
    {
        $paid = array_filter($components, fn (array $component): bool => SalaryComponentType::from($component['type'])->isPaidMonthly() && self::countsFor($component, SalaryCount::Ctc));
        $keys = array_column($components, 'key');

        return array_any($paid, function (array $component) use ($paid, $keys): bool {
            $names = $component['calculation'] === SalaryCalculation::Formula->value ? self::namesIn($component) : [];
            $isFromTheCtc = array_intersect($names, SalaryFormula::OF_THE_CTC) !== [];

            return $component['calculation'] === SalaryCalculation::Balance->value
                || ($isFromTheCtc && array_intersect($names, array_diff($keys, [$component['key']])) !== [])
                || (count($paid) === 1 && ($isFromTheCtc || (SalaryCalculation::from($component['calculation'])->isShareOfPay() && $component['value'] >= 100)));
        });
    }

    /**
     * The other components a component is worked out from; the rest of the CTC from every other part of it.
     *
     * @param  array<string, mixed>  $component
     * @param  array<string, array<string, mixed>>  $others  every component but the variable pay, by key
     * @return array<int, string>
     */
    public static function takenFrom(array $component, array $others): array
    {
        return match ($component['calculation']) {
            SalaryCalculation::PercentOfBasic->value => array_keys(array_filter($others, fn (array $other): bool => $other['category'] === SalaryComponentCategory::Basic->value)),
            SalaryCalculation::PercentOfComponents->value => $component['of'],
            SalaryCalculation::Formula->value => array_values(array_intersect(SalaryFormula::names($component['formula']), array_keys($others))),
            SalaryCalculation::Balance->value => self::restOf($component, $others),
            default => [],
        };
    }

    /**
     * What is taken out of the CTC before the component that takes the rest.
     *
     * @param  array<string, mixed>  $component
     * @param  array<string, array<string, mixed>>  $others  by key
     * @return array<int, string>
     */
    public static function restOf(array $component, array $others): array
    {
        return array_values(array_diff(array_keys(array_filter($others, fn (array $other): bool => self::countsFor($other, SalaryCount::Ctc))), [$component['key']]));
    }

    /**
     * Everything a component depends on, directly or through another one.
     *
     * @param  array<string, mixed>  $component
     * @param  array<string, array<string, mixed>>  $others
     * @return array<int, string>
     */
    private static function leadsTo(array $component, array $others): array
    {
        $found = [];
        $open = self::takenFrom($component, $others);

        while ($open !== []) {
            $key = array_shift($open);

            if (! in_array($key, $found, true)) {
                $found[] = $key;
                $open = [...$open, ...self::takenFrom($others[$key], $others)];
            }
        }

        return $found;
    }

    /**
     * @param  array<int, array<string, mixed>>  $components
     * @return array<int, array<string, mixed>>
     */
    private static function withKeys(array $components): array
    {
        $keys = self::keys($components);
        $was = array_combine(array_map(fn (array $component, int $place): string => $component['key'] ?? "none {$place}", $components, array_keys($components)), $keys);

        return array_map(fn (array $component, string $key): array => [...$component, 'key' => $key, 'of' => array_map(fn (string $other): string => $was[$other] ?? $other, $component['of'])], $components, $keys);
    }

    /**
     * The key of each component: the one it has, else one made from its name that nothing else is called by.
     *
     * @param  array<int, array<string, mixed>>  $components
     * @return array<int, string>
     */
    private static function keys(array $components): array
    {
        $isKept = fn (?string $key): bool => filled($key) && ! str_starts_with($key, self::PASSING);
        $keys = array_map(fn (array $component): ?string => $isKept($component['key'] ?? null) ? $component['key'] : null, $components);

        foreach ($components as $place => $component) {
            if ($keys[$place] !== null) {
                continue;
            }

            $base = Str::limit(Str::slug(Str::before((string) $component['name'], '('), '_'), 40, '') ?: 'component';
            // A formula reads a name that begins with a figure as a number.
            $base = ctype_digit($base[0]) ? "c_{$base}" : $base;
            $key = $base;

            for ($number = 2; in_array($key, [...array_filter($keys), ...self::RESERVED, ...SalaryFormula::reserved()], true); $number++) {
                $key = "{$base}_{$number}";
            }

            $keys[$place] = $key;
        }

        return $keys;
    }

    private static function number(mixed $value): ?float
    {
        $value = is_string($value) ? str_replace(',', '', $value) : $value;

        return is_numeric($value) ? round((float) $value, 4) : null;
    }

    /**
     * @template T of \BackedEnum
     *
     * @param  class-string<T>  $enum
     * @return T|null
     */
    private static function enum(string $enum, mixed $value): ?object
    {
        return $value instanceof $enum ? $value : $enum::tryFrom((string) $value);
    }
}
