<?php

namespace App\Services\Salary;

use App\Enums\StatutoryItem;
use App\Services\OfferCompensation;

/**
 * A CTC worked out into what is paid each month, what the company pays on top inside the CTC, and what is taken off. Kept
 * with the offer as it was worked out (offers.salary_breakup), so a later change of the structure or of a law never alters
 * an offer that was released.
 *
 * Each row has an amount a month (null when there is none in a usual month, as for a fund paid twice a year) and a year.
 * The rows inside the CTC add up to a twelfth of it within a rupee, because every amount is a whole rupee (SalaryMonth).
 */
final readonly class SalaryBreakup
{
    public const string EARNING = 'earning';

    public const string COMPANY = 'company';

    public const string VARIABLE = 'variable';

    public const string OVER_CTC = 'over_ctc';

    public const string DEDUCTION = 'deduction';

    /** A figure typed for this person that only the formulas read: no pay, so in no table, but HumIQ needs it too. */
    public const string FIGURE = 'figure';

    /** The estimated income tax: beside the deductions, because what is really taken off depends on the person. */
    public const string TAX = 'tax';

    /**
     * @param  array<int, array{group: string, key: string, label: string, monthly: float|null, yearly: float, note: string|null, over_ctc?: true}>  $rows  an earning paid on top of the CTC says so
     * @param  float  $wages  of a month under the Labour Codes, over all the pay
     * @param  float  $esiWages  of a month, over what counts for the ESI limit
     * @param  bool  $variableInCtc  whether the variable pay is part of the CTC; if not it is paid on top of it
     * @param  array<int, string>  $warnings  for the people who make the offer, never for the candidate
     * @param  array<int, string>  $leftOut  statutory items left out for this person
     * @param  array<int, string>  $notGiven  statutory items the pay is agreed without: those left out, and those the structure does not give
     * @param  bool  $taxInLetter  whether the candidate's letter shows the income tax too
     * @param  string|null  $location  name of the work location the state comes from
     * @param  float|null  $taxedWages  of a month, what professional tax goes by; null in a breakup from before 2026-12-21
     */
    public function __construct(
        public float $ctc,
        public float $variable,
        public array $rows,
        public float $wages,
        public float $esiWages,
        public ?string $state,
        public string $on,
        public bool $variableInCtc = false,
        public array $warnings = [],
        public array $leftOut = [],
        public ?int $structureId = null,
        public ?string $structure = null,
        public array $notGiven = [],
        public bool $taxInLetter = false,
        public ?string $location = null,
        public ?float $taxedWages = null,
    ) {}

    /**
     * @param  array<string, mixed>|null  $stored
     */
    public static function fromArray(?array $stored): ?self
    {
        if ($stored === null || $stored === []) {
            return null;
        }

        return new self(
            ctc: (float) $stored['ctc'],
            variable: (float) $stored['variable'],
            rows: array_map(fn (array $row): array => [
                'group' => $row['group'],
                'key' => $row['key'],
                'label' => $row['label'],
                'monthly' => $row['monthly'] !== null ? (float) $row['monthly'] : null,
                'yearly' => (float) $row['yearly'],
                'note' => $row['note'] ?? null,
                ...(($row['over_ctc'] ?? false) ? ['over_ctc' => true] : []),
            ], array_values($stored['rows'])),
            wages: (float) $stored['wages'],
            esiWages: (float) ($stored['esi_wages'] ?? $stored['wages']),
            state: $stored['state'] ?? null,
            on: $stored['on'],
            // Until 2026-12-20 it always was.
            variableInCtc: (bool) ($stored['variable_in_ctc'] ?? true),
            warnings: $stored['warnings'] ?? [],
            leftOut: $stored['left_out'] ?? [],
            structureId: $stored['structure_id'] ?? null,
            structure: $stored['structure'] ?? null,
            notGiven: $stored['not_given'] ?? $stored['left_out'] ?? [],
            taxInLetter: (bool) ($stored['tax_in_letter'] ?? false),
            location: $stored['location'] ?? null,
            taxedWages: isset($stored['taxed_wages']) ? (float) $stored['taxed_wages'] : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'structure_id' => $this->structureId,
            'structure' => $this->structure,
            'ctc' => $this->ctc,
            'variable' => $this->variable,
            'variable_in_ctc' => $this->variableInCtc,
            'location' => $this->location,
            'state' => $this->state,
            'on' => $this->on,
            'wages' => $this->wages,
            'esi_wages' => $this->esiWages,
            'taxed_wages' => $this->taxedWages,
            'rows' => $this->rows,
            'left_out' => $this->leftOut,
            'not_given' => $this->notGiven,
            'tax_in_letter' => $this->taxInLetter,
            'warnings' => $this->warnings,
        ];
    }

    public function withStructure(int $id, string $name): self
    {
        return self::fromArray([...$this->toArray(), 'structure_id' => $id, 'structure' => $name]);
    }

    /**
     * @param  string|null  $doubt  why the state may not be the one of the job (IndianStates::doubtAbout)
     */
    public function atLocation(string $name, ?string $doubt): self
    {
        return self::fromArray([...$this->toArray(), 'location' => $name, 'warnings' => array_values(array_filter([$doubt, ...$this->warnings]))]);
    }

    /**
     * The breakup of a consultant's fees, without the warnings that something statutory is left out. For a breakup kept
     * before such warnings stopped being made for consultants.
     */
    public function forConsultant(): self
    {
        return self::fromArray([...$this->toArray(), 'warnings' => array_values(array_filter($this->warnings, fn (string $warning): bool => ! SalaryCalculator::saysLeftOut($warning)))]);
    }

    /**
     * @param  array<int, string>  $warnings
     */
    public function withWarnings(array $warnings): self
    {
        return self::fromArray([...$this->toArray(), 'warnings' => array_values(array_unique([...$this->warnings, ...$warnings]))]);
    }

    /**
     * @return array<int, array{group: string, key: string, label: string, monthly: float|null, yearly: float, note: string|null, over_ctc?: true}>
     */
    public function rowsOf(string $group): array
    {
        return array_values(array_filter($this->rows, fn (array $row): bool => $row['group'] === $group));
    }

    /**
     * @return array{group: string, key: string, label: string, monthly: float|null, yearly: float, note: string|null, over_ctc?: true}|null
     */
    public function row(string $key): ?array
    {
        return array_find($this->rows, fn (array $row): bool => $row['key'] === $key);
    }

    /**
     * Everything paid each month, before anything is taken off.
     *
     * @return array{monthly: float, yearly: float}
     */
    public function gross(): array
    {
        return $this->total(self::EARNING);
    }

    /**
     * What the person is paid and the company pays for them every month inside the CTC, whatever the performance.
     *
     * @return array{monthly: float, yearly: float}
     */
    public function fixed(): array
    {
        return self::sum(array_filter($this->rows, fn (array $row): bool => in_array($row['group'], [self::EARNING, self::COMPANY], true) && ! ($row['over_ctc'] ?? false)));
    }

    /**
     * The fixed pay a year the offer names beside the variable pay (offers.fixed_salary).
     */
    public function fixedPay(): float
    {
        return (float) OfferCompensation::fixedPay($this->ctc, $this->variable, $this->variableInCtc);
    }

    /**
     * @return array{monthly: float, yearly: float}
     */
    public function deductions(): array
    {
        return $this->total(self::DEDUCTION);
    }

    /**
     * What reaches the bank account in a usual month, before income tax and without variable pay.
     *
     * @return array{monthly: float, yearly: float}
     */
    public function takeHome(): array
    {
        $gross = $this->gross();
        $deductions = $this->deductions();

        return ['monthly' => $gross['monthly'] - $deductions['monthly'], 'yearly' => round($gross['yearly'] - $deductions['yearly'], 2)];
    }

    /**
     * What the income tax comes to for a full year at this pay; null where it was not worked out.
     *
     * @return array{monthly: float, yearly: float}|null
     */
    public function incomeTax(): ?array
    {
        return $this->rowsOf(self::TAX) !== [] ? $this->total(self::TAX) : null;
    }

    /**
     * The take-home once the estimated income tax is off too.
     *
     * @return array{monthly: float, yearly: float}|null
     */
    public function takeHomeAfterTax(): ?array
    {
        $takeHome = $this->takeHome();
        $tax = $this->incomeTax();

        return $tax !== null ? ['monthly' => $takeHome['monthly'] - $tax['monthly'], 'yearly' => round($takeHome['yearly'] - $tax['yearly'], 2)] : null;
    }

    /**
     * What the offer says about each statutory item: true when it is in the pay, false when the pay is agreed without it.
     * An item that does not arise, as ESI on wages above its limit, is not in the answer.
     *
     * @return array<string, bool> StatutoryItem value => given
     */
    public function statutoryItems(): array
    {
        $keys = array_column($this->rows, 'key');
        $items = [];

        foreach (StatutoryItem::cases() as $item) {
            if (in_array($item->value, $this->notGiven, true)) {
                $items[$item->value] = false;
            } elseif (array_intersect([$item->value, "{$item->value}_employer", "{$item->value}_employee"], $keys) !== []) {
                $items[$item->value] = true;
            }
        }

        return $items;
    }

    /**
     * @return array{monthly: float, yearly: float}
     */
    private function total(string $group): array
    {
        return self::sum($this->rowsOf($group));
    }

    /**
     * @param  array<int, array{monthly: float|null, yearly: float}>  $rows
     * @return array{monthly: float, yearly: float}
     */
    private static function sum(array $rows): array
    {
        return ['monthly' => (float) array_sum(array_column($rows, 'monthly')), 'yearly' => round((float) array_sum(array_column($rows, 'yearly')), 2)];
    }
}
