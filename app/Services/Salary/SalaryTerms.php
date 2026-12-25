<?php

namespace App\Services\Salary;

use App\Enums\StatutoryItem;

/**
 * What a salary breakup is worked out from: the pay agreed, the structure it is split with, and the place, date and
 * choices that decide which statutory rules apply.
 */
final readonly class SalaryTerms
{
    /**
     * @param  float  $ctc  a year; not used where the structure adds the CTC up from its components
     * @param  float  $variable  a year; paid on top of the CTC unless the structure has it as a part of it
     * @param  array<int, array<string, mixed>>  $components  SalaryStructure::$components
     * @param  array<string, array<string, mixed>>  $statutory  SalaryStructure::$statutory
     * @param  string|null  $state  code of the state (IndianStates); null when it is not known
     * @param  string  $on  the rules in force on this date apply ("Y-m-d")
     * @param  array<string, float>  $amounts  amounts a month typed for components that may be typed, by component key
     * @param  array<int, string>  $leftOut  statutory items left out for this person (StatutoryItem values)
     * @param  bool  $inIndia  outside India no statutory item applies
     * @param  array<string, string|null>  $position  about the position, for formulas (SalaryFormula::POSITION)
     * @param  bool  $aboveExemptAge  older than the age from which the state takes no professional tax on a small income
     * @param  bool  $consultant  engaged as a consultant, not employed: nothing statutory is said to be left out
     */
    public function __construct(
        public float $ctc,
        public float $variable,
        public array $components,
        public array $statutory,
        public ?string $state,
        public string $on,
        public array $amounts = [],
        public array $leftOut = [],
        public bool $woman = false,
        public bool $withDisability = false,
        public bool $inIndia = true,
        public array $position = [],
        public bool $aboveExemptAge = false,
        public bool $consultant = false,
    ) {}

    /**
     * Whether the structure gives a statutory item, before anything is left out for this person.
     */
    public function offers(StatutoryItem $item): bool
    {
        return $this->inIndia && (bool) ($this->statutory[$item->value]['on'] ?? false);
    }

    public function gives(StatutoryItem $item): bool
    {
        return $this->offers($item) && ! in_array($item->value, $this->leftOut, true);
    }

    /**
     * The items the pay is agreed without. Gratuity and the statutory bonus are due by law whether or not a breakup names
     * them, so a structure that does not give them says nothing about them, unless it gives nothing statutory at all, as
     * for a stipend or a consultant.
     *
     * @return array<int, string> StatutoryItem values
     */
    public function notGiven(): array
    {
        if (! $this->inIndia) {
            return [];
        }

        $nothing = array_filter(StatutoryItem::cases(), $this->offers(...)) === [];

        return array_values(array_map(fn (StatutoryItem $item): string => $item->value, array_filter(StatutoryItem::cases(), fn (StatutoryItem $item): bool => $this->offers($item)
            ? ! $this->gives($item)
            : $nothing || ! in_array($item, [StatutoryItem::Gratuity, StatutoryItem::StatutoryBonus], true))));
    }

    /**
     * Whether the company's share of an item is part of the CTC (true) or paid on top of it.
     */
    public function isInsideCtc(StatutoryItem $item): bool
    {
        return $item->isInsideCtc($this->statutory[$item->value] ?? []);
    }

    /**
     * Whether the PF administration and insurance charges are part of the CTC: only where the company's PF is, and then as
     * the structure chooses (owner, 2026-12-22).
     */
    public function chargesInsideCtc(): bool
    {
        return $this->isInsideCtc(StatutoryItem::ProvidentFund) && SalaryStructureDefinition::chargesAreInsideCtc($this->statutory[StatutoryItem::ProvidentFund->value] ?? []);
    }

    /**
     * The statutory bonus the company pays, in percent of the wages; null for the least the law asks for.
     */
    public function bonusPercent(): ?float
    {
        $percent = $this->statutory[StatutoryItem::StatutoryBonus->value]['percent'] ?? null;

        return is_numeric($percent) ? (float) $percent : null;
    }

    /**
     * Whether PF stops at the legal limit of wages, or is paid on all of them.
     */
    public function pfStopsAtCeiling(): bool
    {
        return ($this->statutory[StatutoryItem::ProvidentFund->value]['basis'] ?? 'ceiling') !== 'actual';
    }
}
