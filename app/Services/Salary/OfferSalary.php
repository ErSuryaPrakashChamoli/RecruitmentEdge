<?php

namespace App\Services\Salary;

use App\Enums\EmploymentType;
use App\Enums\SalaryCalculation;
use App\Enums\StatutoryItem;
use App\Models\CandidateApplication;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Location;
use App\Models\Offer;
use App\Models\OfferRevision;
use App\Models\SalaryStructure;
use App\Services\ClientRegion;
use App\Services\Integrations\Humiq\HumiqCatalogues;
use App\Services\Metrics\MetricPeriod;
use App\Services\OfferCompensation;
use App\Services\OfferPosition;
use App\Services\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use DomainException;

/**
 * The salary breakup of an offer: which structure it is split with, the state its location is in, and the rules in force
 * on the joining date. OfferService asks for it on every save and once more at the release, so the breakup always comes
 * from here and never from what a browser sent. From the release on it stays as it is; only a revision works it out again.
 *
 * Where the structure adds the CTC up from its components (SalaryStructure::addsUp), the offer's CTC comes from here too.
 * A client without a salary structure has offers without a breakup. A consultant is paid only by a structure made for
 * consultants (SalaryStructure::suits()), never by the employees' default: without one the offer is refused.
 */
final class OfferSalary
{
    public const string NO_CONSULTANT_STRUCTURE = 'No salary structure is made for consultants yet. Whoever manages salary structures sets "Applies to: Consultant" on the consultant\'s structure, and it is offered here.';

    /**
     * The terms a breakup follows from.
     *
     * @var array<int, string>
     */
    public const array DEPENDS_ON = ['designation_id', 'department_id', 'employment_type', 'location_id', 'offered_ctc', 'variable_salary', 'salary_structure_id', 'salary_options', 'expected_joining_date'];

    /**
     * What is chosen for HumIQ and a formula can read, by the offer's column. No terms: once the offer is released a change
     * of them alters nothing in the breakup.
     *
     * @var array<string, string> column => name in formulas
     */
    public const array PLACED = ['humiq_company_code' => 'company', 'humiq_grade_code' => 'grade', 'humiq_level_code' => 'level'];

    public function __construct(private readonly SalaryCalculator $calculator, private readonly HumiqCatalogues $humiq) {}

    /**
     * The terms with the pay (OfferCompensation) and the breakup they lead to. Terms a breakup does not follow from leave it
     * alone, and so does a revision of a released offer that changes none of them.
     *
     * @param  array<string, mixed>  $terms  any of Offer::TERMS
     * @return array<string, mixed>
     *
     * @throws DomainException when the figures contradict each other or cannot be worked out with the structure
     */
    public function settle(array $terms, CandidateApplication $application, ?Offer $offer = null): array
    {
        unset($terms['salary_breakup']);

        if (array_intersect(array_keys($terms), self::DEPENDS_ON) === [] && ! $this->isPlacedAnew($terms, $application, $offer)) {
            return OfferCompensation::settle($terms, $offer);
        }

        $wanted = [...($offer !== null ? [...OfferRevision::termsOf($offer), ...$offer->only(array_keys(self::PLACED))] : []), ...$terms];

        if ($this->staysAsReleased($offer, $terms)) {
            return [...OfferCompensation::settle($terms, $offer), 'salary_options' => $offer->salary_options, 'salary_breakup' => $offer->salary_breakup];
        }

        $position = $this->position($wanted, $application);

        if (($problem = $this->structureProblem($wanted['salary_structure_id'] ?? null, $position)) !== null) {
            throw new DomainException($problem);
        }

        $structure = $this->structure($wanted['salary_structure_id'] ?? null, $position);

        // What the administrator's structure decides is the offer's, whatever was typed: its variable pay, and the CTC
        // where the components add up to it.
        if (($variable = $this->variablePay($structure, $wanted, $position)) !== null) {
            $terms['variable_salary'] = $wanted['variable_salary'] = $variable;
        }

        $breakup = $structure?->addsUp() ? $this->workOut($wanted, $application) : null;

        if ($breakup !== null) {
            $terms['offered_ctc'] = $breakup->ctc;
        }

        $terms = OfferCompensation::settle($terms, $offer);
        $breakup ??= $this->workOut($wanted, $application);

        return [
            ...$terms,
            ...($breakup !== null ? ['fixed_salary' => $breakup->fixedPay()] : []),
            'salary_options' => $structure !== null ? $this->options($wanted['salary_options'] ?? null, $structure) : null,
            'salary_breakup' => $breakup?->toArray(),
        ];
    }

    /**
     * Whether these terms choose something else for HumIQ that the offer's structure goes by, while its pay may still change.
     * The form sends the choice with every save: what stays as it was is no reason to work the pay out again.
     *
     * @param  array<string, mixed>  $terms  any of self::PLACED
     */
    private function isPlacedAnew(array $terms, CandidateApplication $application, ?Offer $offer): bool
    {
        if ($offer === null || ! $offer->termsAreEditable()) {
            return false;
        }

        $changed = array_filter(self::PLACED, fn (string $column): bool => array_key_exists($column, $terms) && (string) $terms[$column] !== (string) $offer->getAttribute($column), ARRAY_FILTER_USE_KEY);
        $structure = $changed !== [] ? $this->structure($offer->salary_structure_id, $this->position($offer->only(self::DEPENDS_ON), $application)) : null;

        return $structure !== null && array_intersect($changed, self::namesIn($structure)) !== [];
    }

    /**
     * Whether a released offer keeps the pay it was released with, because these terms change nothing it follows from.
     *
     * @param  array<string, mixed>  $terms  any of Offer::TERMS
     */
    public function staysAsReleased(?Offer $offer, array $terms): bool
    {
        return $offer !== null && ! $offer->termsAreEditable() && $this->changesNothing($offer, $terms);
    }

    /**
     * Whether these terms leave everything the offer's breakup follows from as it is.
     *
     * @param  array<string, mixed>  $terms  any of Offer::TERMS
     */
    public function changesNothing(Offer $offer, array $terms): bool
    {
        $now = OfferRevision::termsOf($offer);

        return array_intersect(OfferRevision::differences($this->comparable($now), $this->comparable([...$now, ...$terms])), self::DEPENDS_ON) === [];
    }

    /**
     * The variable pay a year the structure gives these terms, or null when it leaves that to the offer.
     *
     * @param  array<string, mixed>  $terms  self::DEPENDS_ON
     */
    public function variablePay(?SalaryStructure $structure, array $terms, OfferPosition $position): ?float
    {
        if ($structure === null) {
            return null;
        }

        $parts = VariablePay::of($structure->components, self::amount($terms['offered_ctc'] ?? null), $this->options($terms['salary_options'] ?? null, $structure)['amounts'] ?? [], $this->about($structure, $position, null, $terms));

        return $parts !== null ? (float) array_sum($parts) : null;
    }

    /**
     * The breakup these terms lead to, or null when there is nothing to break up: no CTC or amounts yet, no salary
     * structure, or a CTC that is all variable pay where that comes out of it.
     *
     * @param  array<string, mixed>  $terms  self::DEPENDS_ON and self::PLACED
     *
     * @throws DomainException when it cannot be worked out with the structure
     */
    public function workOut(array $terms, ?CandidateApplication $application): ?SalaryBreakup
    {
        $ctc = self::amount($terms['offered_ctc'] ?? null);
        $position = $this->position($terms, $application);
        $structure = $this->structure($terms['salary_structure_id'] ?? null, $position);
        $variable = $this->variablePay($structure, $terms, $position) ?? self::amount($terms['variable_salary'] ?? null);

        $nothingYet = match (true) {
            $structure === null => true,
            $structure->addsUp() => $ctc <= 0 && $variable <= 0 && ! isset($this->options($terms['salary_options'] ?? null, $structure)['amounts']) && $structure->leavesAmountsOpen(),
            default => $ctc <= 0 || ($variable >= $ctc && SalaryStructureDefinition::variableIsInsideCtc($structure->statutory)),
        };

        return $nothingYet ? null : $this->withStructure($structure, $ctc, $variable, $terms['salary_options'] ?? null, self::location($position), $terms['expected_joining_date'] ?? null, $position, $terms)
            ->withWarnings($this->notChosen($structure, $terms));
    }

    /**
     * What a formula of the structure reads and nobody has chosen on the offer. The payroll will know it, and pay accordingly.
     *
     * @param  array<string, mixed>  $terms  self::PLACED
     * @return array<int, string>
     */
    private function notChosen(SalaryStructure $structure, array $terms): array
    {
        $open = array_filter($this->about($structure, new OfferPosition, null, $terms), fn (?string $code, string $name): bool => in_array($name, self::PLACED, true) && blank($code) && in_array($name, self::namesIn($structure), true), ARRAY_FILTER_USE_BOTH);

        return array_map(fn (string $name): string => "This salary structure goes by the {$name} in HumIQ, and none is chosen on the offer. Choose it, or the payroll can come to another salary.", array_keys($open));
    }

    /**
     * The breakup of a CTC with a certain structure, for somebody at a location.
     *
     * @param  float  $ctc  a year; not used when the structure adds it up from its components
     * @param  float  $variable  a year; used only when the structure has no variable pay of its own
     * @param  array<string, mixed>|null  $options
     * @param  array<string, mixed>  $placed  self::PLACED
     */
    public function withStructure(SalaryStructure $structure, float $ctc, float $variable, ?array $options, ?Location $location, mixed $on, ?OfferPosition $position = null, array $placed = []): SalaryBreakup
    {
        $options = $this->options($options, $structure);
        $about = $this->about($structure, $position ?? new OfferPosition, $location, $placed);
        $parts = VariablePay::of($structure->components, $ctc, $options['amounts'] ?? [], $about);

        $breakup = $this->calculator->breakup(new SalaryTerms(
            ctc: $ctc,
            variable: $parts !== null ? array_sum($parts) : $variable,
            components: $structure->components,
            statutory: $structure->statutory,
            state: IndianStates::ofLocation($location),
            on: filled($on) ? CarbonImmutable::parse($on)->toDateString() : MetricPeriod::now()->toDateString(),
            amounts: $options['amounts'] ?? [],
            leftOut: array_keys($options['given'] ?? []),
            woman: $options['woman'] ?? false,
            withDisability: $options['with_disability'] ?? false,
            inIndia: ClientRegion::isIndia() ? IndianStates::includesLocation($location) : $location !== null && filled($location->country) && IndianStates::includesLocation($location),
            position: $about,
            aboveExemptAge: $options['above_exempt_age'] ?? false,
            consultant: $position?->employmentType === EmploymentType::Consultant->value || $structure->isForConsultantsOnly(),
        ));

        if ($location?->exists) {
            $breakup = $breakup->atLocation($location->name, IndianStates::doubtAbout($location));
        }

        return $structure->exists ? $breakup->withStructure($structure->id, $structure->name) : $breakup;
    }

    /**
     * What the formulas of a structure can know about the position. Looked up only for a structure with a formula.
     *
     * @param  Location|null  $location  the one of the position unless given
     * @param  array<string, mixed>  $placed  self::PLACED
     * @return array<string, string|null> SalaryFormula::POSITION
     */
    private function about(SalaryStructure $structure, OfferPosition $position, ?Location $location = null, array $placed = []): array
    {
        $names = self::namesIn($structure);

        if ($names === []) {
            return [];
        }

        $location ??= self::location($position);
        $lists = array_intersect(self::PLACED, $names) !== [] ? $this->humiq->lists() : null;

        return [
            'designation' => $position->designationId !== null ? Designation::withTrashed()->find($position->designationId)?->code : null,
            'department' => $position->departmentId !== null ? Department::withTrashed()->find($position->departmentId)?->code : null,
            'employment_type' => $position->employmentType,
            'location' => $location?->code,
            'work_city' => $location?->city,
            'work_state' => IndianStates::ofLocation($location) ?? $location?->state,
            'company' => $lists?->company($placed['humiq_company_code'] ?? null, TenantContext::current()->requireTenant()),
            'grade' => $placed['humiq_grade_code'] ?? null,
            'level' => $placed['humiq_level_code'] ?? null,
        ];
    }

    /**
     * Everything the formulas of a structure name.
     *
     * @return array<int, string>
     */
    private static function namesIn(SalaryStructure $structure): array
    {
        $formulas = array_column(array_filter($structure->components, fn (array $component): bool => $component['calculation'] === SalaryCalculation::Formula->value), 'formula');

        return array_values(array_unique(array_merge(...array_map(SalaryFormula::names(...), array_values($formulas)))));
    }

    private static function location(OfferPosition $position): ?Location
    {
        return $position->locationId !== null ? Location::withTrashed()->find($position->locationId) : null;
    }

    private static function amount(mixed $typed): float
    {
        return is_numeric($typed) ? (float) $typed : 0.0;
    }

    /**
     * The structure chosen, while it is in use and may pay this position; else the one for the position.
     */
    public function structure(mixed $chosenId, OfferPosition $position): ?SalaryStructure
    {
        $chosen = filled($chosenId) ? SalaryStructure::query()->where('is_active', true)->find($chosenId) : null;

        return $chosen?->suits($position->employmentType) ? $chosen : SalaryStructure::for($position);
    }

    /**
     * Why no structure may pay this position as chosen: one for employees chosen for a consultant or the other way round,
     * or no structure made for consultants yet while the client has structures.
     */
    public function structureProblem(mixed $chosenId, OfferPosition $position): ?string
    {
        $chosen = filled($chosenId) ? SalaryStructure::query()->where('is_active', true)->find($chosenId) : null;
        $isConsultant = $position->employmentType === EmploymentType::Consultant->value;

        return match (true) {
            $chosen !== null && ! $chosen->suits($position->employmentType) => self::notFor($chosen, $isConsultant),
            $isConsultant && SalaryStructure::for($position) === null && SalaryStructure::query()->where('is_active', true)->exists() => self::NO_CONSULTANT_STRUCTURE,
            default => null,
        };
    }

    /**
     * Why a salary worked out with this structure cannot be approved for the position: it is the wrong kind.
     */
    public function wrongStructure(?int $structureId, OfferPosition $position): ?string
    {
        $used = $structureId !== null ? SalaryStructure::query()->find($structureId) : null;

        return $used !== null && ! $used->suits($position->employmentType)
            ? 'This salary was worked out with "'.$used->name.'", '.($used->isForConsultantsOnly() ? 'a salary structure for consultants' : 'a salary structure for employees').'. Use "Change and approve" and choose '.($position->employmentType === EmploymentType::Consultant->value ? 'the consultants\' structure' : 'an employees\' structure').', or send it back.'
            : null;
    }

    private static function notFor(SalaryStructure $chosen, bool $isConsultant): string
    {
        return $isConsultant
            ? "\"{$chosen->name}\" is a salary structure for employees. A consultant is paid by one made for consultants: choose that one."
            : "\"{$chosen->name}\" is a salary structure for consultants. Choose one for employees.";
    }

    /**
     * What was typed and left out for this person, as far as the structure allows it: an amount only for a component that
     * may be typed, and only items the administrator made optional. Of the statutory items only those left out are kept
     * (item => false).
     *
     * @param  array<string, mixed>|null  $options
     * @return array{amounts?: array<string, float>, given?: array<string, false>, woman?: true, with_disability?: true, above_exempt_age?: true}|null
     */
    public function options(?array $options, SalaryStructure $structure): ?array
    {
        $amounts = [];

        foreach ($structure->components as $component) {
            $typed = $options['amounts'][$component['key'] ?? ''] ?? null;

            if (($component['editable'] ?? false) && is_numeric($typed) && $typed >= 0) {
                $amounts[$component['key']] = round((float) $typed, 2);
            }
        }

        $given = [];

        foreach (StatutoryItem::cases() as $item) {
            $rule = $structure->statutory[$item->value] ?? [];

            if (($options['given'][$item->value] ?? true) === false && ($rule['on'] ?? false) && ($rule['optional'] ?? false)) {
                $given[$item->value] = false;
            }
        }

        $kept = array_filter([
            'amounts' => $amounts,
            'given' => $given,
            'woman' => (bool) ($options['woman'] ?? false),
            'with_disability' => (bool) ($options['with_disability'] ?? false),
            'above_exempt_age' => (bool) ($options['above_exempt_age'] ?? false),
        ]);

        return $kept === [] ? null : $kept;
    }

    /**
     * @param  array<string, mixed>  $terms
     */
    private function position(array $terms, ?CandidateApplication $application): OfferPosition
    {
        return OfferPosition::forTerms($application, $terms);
    }

    /**
     * Terms from a form beside the same terms from the database: 1200000 and "1200000.00", "2027-01-04" and
     * "2027-01-04 00:00:00", no options and an empty set of them are the same.
     *
     * @param  array<string, mixed>  $terms
     * @return array<string, mixed>
     */
    private function comparable(array $terms): array
    {
        return [
            ...$terms,
            ...array_map(fn (mixed $amount): ?string => (float) $amount != 0 ? number_format((float) $amount, 2, '.', '') : null, array_intersect_key($terms, ['offered_ctc' => true, 'variable_salary' => true])),
            'expected_joining_date' => filled($terms['expected_joining_date'] ?? null) ? CarbonImmutable::parse($terms['expected_joining_date'])->toDateString() : null,
            'salary_options' => array_filter([
                'amounts' => array_map(floatval(...), array_filter((array) ($terms['salary_options']['amounts'] ?? []), is_numeric(...))),
                'left_out' => array_keys(array_filter((array) ($terms['salary_options']['given'] ?? []), fn (mixed $given): bool => ! $given)),
                'woman' => (bool) ($terms['salary_options']['woman'] ?? false),
                'with_disability' => (bool) ($terms['salary_options']['with_disability'] ?? false),
                'above_exempt_age' => (bool) ($terms['salary_options']['above_exempt_age'] ?? false),
            ]),
        ];
    }
}
