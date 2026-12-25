<?php

namespace App\Services\Integrations\Humiq;

use App\Models\CandidateJoining;
use App\Models\Offer;
use App\Models\SalaryStructure;
use App\Services\Metrics\MetricPeriod;
use App\Services\OfferPosition;
use App\Services\Salary\OfferSalary;
use App\Services\Tenancy\TenantContext;
use Illuminate\Support\Carbon;

/**
 * One hire in HumIQ's terms: HumIQ's codes of the company, place, department, designation, grade, level and employment
 * type, and the salary structure HumIQ will split the yearly CTC with — and what is still missing before HumIQ can do
 * that without guessing. The same answer for the offer form, the hand-over window, the hand-over's checks and the data
 * RMS sends, so what is shown is what goes.
 *
 * The company is the one chosen on the offer, else the only one, else the one named like the organisation. The salary
 * structure follows the RMS structure chosen on the offer (owner, 2026-12-25: one place to choose it): while the offer can
 * still change, the one the administrator linked to its RMS structure where that applies; else the one chosen in the
 * hand-over window (or on an offer made before), else the only one that applies, else the linked one. The shift is the
 * joining's, else the offer's, else the requisition's; the employee category, team, cost centre and the like are chosen on
 * the offer and carried to the joining, where they can still be changed. A consultant is hired as a consultant, paid by
 * the consultants' structure as an employee is by theirs.
 */
final readonly class HumiqPlacement
{
    /**
     * @param  array<string, string>  $codes  list => HumIQ code, only what is known
     * @param  array<string, array{value: string, name: string}>  $unmatched  list => the RMS value HumIQ does not recognise
     * @param  array<string, string>  $gone  list => a code chosen on the offer that HumIQ no longer offers for this company
     * @param  array<string, string>  $structures  the salary structures that apply, or may
     */
    private function __construct(
        public HumiqLists $lists,
        public array $codes,
        public array $unmatched,
        public array $gone,
        public array $structures,
        public ?string $structure,
        private string $currency,
        private string $joiningDate,
    ) {}

    /**
     * @param  string|null  $joiningDate  the joining's date where there is one, else the offer's
     */
    public static function of(Offer $offer, HumiqLists $lists, ?string $joiningDate = null, ?CandidateJoining $joining = null): self
    {
        $requisition = $offer->candidateApplication?->requisition;
        $tenant = TenantContext::current()->requireTenant();
        $company = $lists->company($offer->humiq_company_code, $tenant);

        $codes = $company !== null ? ['company' => $company] : [];
        $unmatched = [];
        $gone = [];
        $type = $offer->offeredEmploymentType();
        $values = [
            'location' => $offer->location ?? $requisition?->location,
            'department' => $offer->offeredDepartment(),
            'designation' => $offer->designation ?? $requisition?->designation,
            'shift' => $joining?->shift ?? $offer->shift ?? $requisition?->workShift,
        ];
        $shiftCode = $values['shift']?->code;
        $values = [...array_map(fn ($record): ?array => $record !== null ? ['value' => (string) $record->getKey(), 'name' => (string) $record->name] : null, $values),
            'employment_type' => $type !== null ? ['value' => $type->value, 'name' => $type->label()] : null];

        foreach (array_filter($values) as $list => $value) {
            $code = $lists->match($list, $value['value'], $value['name'], $company, $list === 'shift' ? $shiftCode : null);

            if ($code !== null) {
                $codes[$list] = $code;
            } elseif ($lists->entries($list, $company) !== []) {
                $unmatched[$list] = $value;
            }
        }

        $chosenOnJoining = array_intersect_key((array) ($joining?->humiq_position ?? $offer->humiq_position), HumiqLists::ON_JOINING);

        foreach (['grade' => $offer->humiq_grade_code, 'level' => $offer->humiq_level_code, ...$chosenOnJoining] as $list => $chosen) {
            if ($lists->entry($list, $chosen, $company) !== null) {
                $codes[$list] = (string) $chosen;
            } elseif (filled($chosen)) {
                $gone[$list] = (string) $chosen;
            }
        }

        $currency = $tenant->currency ?: 'INR';
        $date = $joiningDate ?? $offer->expected_joining_date?->toDateString() ?? MetricPeriod::now()->toDateString();

        $structures = $lists->structureOptions($codes, $currency, $date);
        $only = count($structures) === 1 ? (string) array_key_first($structures) : null;
        $linked = $structures !== [] ? self::linkedStructure($offer) : null;
        $applies = fn (?string $code): bool => $code !== null && isset($structures[$code]) && $lists->structureProblem($code, $codes, $currency, $date) === null;
        $structure = match (true) {
            $offer->termsAreEditable() && $applies($linked) => $linked,
            filled($offer->humiq_structure_code) => (string) $offer->humiq_structure_code,
            $applies($only) => $only,
            $applies($linked) => $linked,
            default => null,
        };

        return new self($lists, $codes, $unmatched, $gone, $structures, $structure, $currency, $date);
    }

    /**
     * HumIQ's code on the RMS salary structure: of the released offer's own breakup, or of the one a draft would get.
     */
    private static function linkedStructure(Offer $offer): ?string
    {
        $structure = $offer->termsAreEditable()
            ? app(OfferSalary::class)->structure($offer->salary_structure_id, OfferPosition::of($offer))
            : SalaryStructure::query()->find($offer->breakup()?->structureId);

        return $structure?->humiq_structure_code ?: null;
    }

    /**
     * What keeps HumIQ from placing this person and working their salary out exactly as RMS means it; empty when
     * nothing does.
     *
     * @param  list<string>  $required  employment details (lists) a hand-over needs
     * @return list<string>
     */
    public function problems(array $required = []): array
    {
        return array_values(array_filter([...$this->placeProblems($required), $this->structureProblem()]));
    }

    /**
     * The same without the salary structure, which the approver of the hand-over settles.
     *
     * @param  list<string>  $required
     * @return list<string>
     */
    public function placeProblems(array $required = []): array
    {
        $problems = [];

        if (! isset($this->codes['company']) && $this->lists->entries('company') !== []) {
            $problems[] = 'Choose the company this person joins in HumIQ.';
        }

        foreach ($this->unmatched as $list => $value) {
            $problems[] = 'HumIQ does not know the '.strtolower(HumiqLists::MATCHED[$list])." \"{$value['name']}\": choose the one it stands for.";
        }

        foreach ($this->gone as $list => $code) {
            $problems[] = 'HumIQ has no '.strtolower(HumiqLists::LABELS[$list])." {$code} for this company any more: choose again.";
        }

        foreach ($this->missing($required) as $label) {
            $problems[] = 'Choose the '.strtolower($label).'.';
        }

        return $problems;
    }

    /**
     * The required employment details nobody has chosen yet, of those HumIQ has something to choose from. A value HumIQ
     * does not know is a problem of its own (unmatched), as is one it no longer offers (gone).
     *
     * @param  list<string>  $required
     * @return list<string> labels
     */
    public function missing(array $required): array
    {
        return collect(HumiqLists::LABELS)->except(['company', 'shift', HumiqLists::STRUCTURE])->only($required)
            ->reject(fn (string $label, string $list): bool => isset($this->codes[$list]) || isset($this->unmatched[$list]) || isset($this->gone[$list])
                || $this->lists->entries($list, $this->codes['company'] ?? null) === [])
            ->values()->all();
    }

    public function structureProblem(): ?string
    {
        if ($this->structure !== null) {
            return $this->lists->structureProblem($this->structure, $this->codes, $this->currency, $this->joiningDate);
        }

        $all = $this->lists->entries(HumiqLists::STRUCTURE, $this->codes['company'] ?? null);

        return match (true) {
            $this->lists->entries(HumiqLists::STRUCTURE) === [] => null,
            count($this->structures) > 1 => 'Choose the salary structure HumIQ works the salary out with.',
            count($this->structures) === 1 => $this->lists->structureProblem((string) array_key_first($this->structures), $this->codes, $this->currency, $this->joiningDate),
            default => 'No salary structure in HumIQ fits this person on '.Carbon::parse($this->joiningDate)->format('j M Y').'. '
                .implode(' ', array_filter(array_map(fn (array $structure): ?string => $this->lists->structureProblem((string) $structure['code'], $this->codes, $this->currency, $this->joiningDate), array_slice($all, 0, 3))))
                .' Ask HumIQ\'s HR to set one up, then refresh the lists.',
        };
    }

    /**
     * The structure is also limited by details only HumIQ has, which HumIQ's HR checks.
     */
    public function structureNote(): ?string
    {
        $conditions = $this->structure !== null ? $this->lists->otherConditions($this->structure, $this->joiningDate) : [];

        return $conditions === [] ? null : 'In HumIQ it is also limited by '.strtolower(implode(', ', $conditions)).': HumIQ\'s HR checks that.';
    }

    /**
     * Every list with HumIQ's code for this hire, null where HumIQ has to decide: `position.codes` of the hand-over.
     *
     * @return array<string, string|null>
     */
    public function positionCodes(): array
    {
        return collect(['company', 'location', 'department', 'designation', 'grade', 'level', 'employment_type', 'shift', ...array_keys(HumiqLists::ON_JOINING)])
            ->mapWithKeys(fn (string $list): array => [$list => $this->codes[$list] ?? null])->all();
    }

    /**
     * The offer's HumIQ columns with what is in force here, to keep on the offer once it is handed over.
     *
     * @return array<string, string|null>
     */
    public function offerColumns(): array
    {
        return array_map(fn (string $list): ?string => $list === HumiqLists::STRUCTURE ? $this->structure : $this->codes[$list] ?? null, Offer::HUMIQ);
    }

    public function name(string $list): ?string
    {
        return $this->lists->name($list, $list === HumiqLists::STRUCTURE ? $this->structure : $this->codes[$list] ?? null);
    }

    /**
     * "Company: Acme Hiring (ACMEH)" … for everything HumIQ will use, and what it does not know yet.
     *
     * @return list<string>
     */
    public function summary(): array
    {
        return collect([...$this->positionCodes(), HumiqLists::STRUCTURE => $this->structure])->reject(fn (?string $code): bool => $code === null)
            ->map(fn (string $code, string $list): string => HumiqLists::LABELS[$list].': '.($this->lists->options($list)[$code] ?? $code))
            ->merge(array_map(fn (array $value, string $list): string => HumiqLists::MATCHED[$list].": {$value['name']} is not matched to a HumIQ record yet", $this->unmatched, array_keys($this->unmatched)))
            ->values()->all();
    }
}
