<?php

namespace App\Services\SalaryApprovals;

use App\Enums\StatutoryItem;
use App\Models\Casts\StoredJson;
use App\Models\Offer;
use App\Models\OfferRevision;
use App\Services\OfferCompensation;
use App\Services\Salary\SalaryBreakup;
use Illuminate\Support\Arr;

/**
 * Everything the approvers of a salary agree to: the position it is for, the CTC, the variable pay, the joining bonus, how
 * it is split and every statutory item, as the offer or its revision holds them. Two of these are the same salary when
 * each amount of them is, whatever day they were worked out for.
 */
final readonly class OfferedSalary
{
    /**
     * The terms of an offer that make up its salary.
     *
     * @var array<int, string>
     */
    public const array TERMS = ['designation_id', 'location_id', 'offered_ctc', 'fixed_salary', 'variable_salary', 'joining_bonus', 'salary_structure_id', 'salary_options', 'salary_breakup'];

    /**
     * What an approver may change. The rest follows from it, or is for the recruiter to settle.
     *
     * @var array<int, string>
     */
    public const array PAY = ['offered_ctc', 'variable_salary', 'joining_bonus', 'salary_structure_id', 'salary_options'];

    /**
     * @param  array<string, mixed>|null  $options  what was typed and left out for this person (OfferSalary::options())
     */
    private function __construct(
        public ?int $designationId,
        public ?int $locationId,
        public float $ctc,
        public float $fixed,
        public float $variable,
        public float $joiningBonus,
        public ?int $structureId,
        public ?array $options,
        public ?SalaryBreakup $breakup,
    ) {}

    public static function of(Offer|OfferRevision $holder): self
    {
        return self::fromArray($holder->only(self::TERMS));
    }

    /**
     * @param  array<string, mixed>  $terms  self::TERMS
     */
    public static function fromArray(array $terms): self
    {
        $id = fn (string $term): ?int => filled($terms[$term] ?? null) ? (int) $terms[$term] : null;
        $amount = fn (string $term): float => is_numeric($terms[$term] ?? null) ? round((float) $terms[$term], 2) : 0.0;

        return new self(
            designationId: $id('designation_id'),
            locationId: $id('location_id'),
            ctc: $amount('offered_ctc'),
            fixed: $amount('fixed_salary'),
            variable: $amount('variable_salary'),
            joiningBonus: $amount('joining_bonus'),
            structureId: $id('salary_structure_id'),
            options: ($terms['salary_options'] ?? []) ?: null,
            breakup: SalaryBreakup::fromArray($terms['salary_breakup'] ?? null),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'designation_id' => $this->designationId,
            'location_id' => $this->locationId,
            'offered_ctc' => $this->ctc,
            'fixed_salary' => $this->fixed,
            'variable_salary' => $this->variable,
            'joining_bonus' => $this->joiningBonus,
            'salary_structure_id' => $this->structureId,
            'salary_options' => $this->options,
            'salary_breakup' => $this->breakup?->toArray(),
        ];
    }

    public function isSameAs(self $other): bool
    {
        return StoredJson::same($this->comparable(), $other->comparable());
    }

    /**
     * What is different from an earlier salary, for a person to read.
     *
     * @return list<array{label: string, before: string, after: string}>
     */
    public function changesFrom(self $before): array
    {
        $lines = [];

        foreach ($this->lines() as $label => $after) {
            $was = $before->lines()[$label];

            if ($was !== $after) {
                $lines[] = ['label' => $label, 'before' => $was, 'after' => $after];
            }
        }

        // An amount moved from one component to another changes none of the lines above.
        return $lines === [] && ! $this->isSameAs($before)
            ? [['label' => 'Salary breakup', 'before' => 'as it was', 'after' => 'components changed']]
            : $lines;
    }

    /**
     * @return array<string, string>
     */
    private function lines(): array
    {
        $a = fn (float $amount, string $per): string => $amount > 0 ? OfferCompensation::money($amount).$per : 'None';
        $leftOut = array_keys(array_filter($this->breakup?->statutoryItems() ?? [], fn (bool $given): bool => ! $given));

        return [
            'CTC' => $a($this->ctc, ' a year'),
            'Fixed pay' => $a($this->fixed, ' a year'),
            'Variable pay' => $a($this->variable, ' a year'),
            'Joining bonus' => $a($this->joiningBonus, ''),
            'Take-home' => $a($this->breakup?->takeHome()['monthly'] ?? 0.0, ' a month'),
            'Salary structure' => $this->breakup->structure ?? 'None',
            'Statutory items not given' => implode(', ', array_map(fn (string $item): string => StatutoryItem::from($item)->label(), $leftOut)) ?: 'None',
        ];
    }

    /**
     * The breakup by its amounts: the day its rules were read, its notes and its warnings are no part of the salary.
     *
     * @return array<string, mixed>
     */
    private function comparable(): array
    {
        $amounts = [];

        foreach ($this->breakup->rows ?? [] as $row) {
            $amounts["{$row['group']}.{$row['key']}"] = Arr::only($row, ['monthly', 'yearly']);
        }

        return [
            ...Arr::except($this->toArray(), ['salary_breakup']),
            'amounts' => $amounts,
            'not_given' => array_fill_keys($this->breakup->notGiven ?? [], true),
        ];
    }
}
