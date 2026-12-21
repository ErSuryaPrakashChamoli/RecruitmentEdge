<?php

namespace App\Enums;

/**
 * How a component of a salary structure is worked out: per month, and for variable pay per year. The administrator chooses
 * one for every component; nothing about the split of a CTC is decided in code.
 */
enum SalaryCalculation: string
{
    /** Of the whole CTC, its variable pay included, as in HumIQ. */
    case PercentOfCtc = 'percent_of_ctc';

    /** Of the CTC without its variable pay. */
    case PercentOfFixedCtc = 'percent_of_fixed_ctc';
    case PercentOfGross = 'percent_of_gross';
    case PercentOfBasic = 'percent_of_basic';

    /** Of one or more other components taken together (`of`). */
    case PercentOfComponents = 'percent_of_components';
    case Fixed = 'fixed';

    /** Different for every person, so typed on each offer. */
    case PerOffer = 'per_offer';

    /** Salary\SalaryFormula. */
    case Formula = 'formula';
    case Balance = 'balance';

    public function label(): string
    {
        return match ($this) {
            self::PercentOfCtc => '% of CTC',
            self::PercentOfFixedCtc => '% of fixed CTC (without variable pay)',
            self::PercentOfGross => '% of gross pay',
            self::PercentOfBasic => '% of Basic',
            self::PercentOfComponents => '% of other components',
            self::Fixed => 'Fixed amount',
            self::PerOffer => 'Typed on each offer',
            self::Formula => 'Formula (advanced)',
            self::Balance => 'The rest of the CTC',
        };
    }

    /**
     * What the percentage is taken from, in a few words ("50% of fixed CTC"). The components are named by whoever knows them.
     */
    public function base(): ?string
    {
        return match ($this) {
            self::PercentOfCtc => 'CTC',
            self::PercentOfFixedCtc => 'fixed CTC',
            self::PercentOfGross => 'gross pay',
            self::PercentOfBasic => 'Basic',
            default => null,
        };
    }

    public function isPercent(): bool
    {
        return $this === self::PercentOfComponents || $this->base() !== null;
    }

    /**
     * The ways that make sense for a kind of component. Only one paid every month can take the rest, the variable pay is known
     * before anything else is, and a figure for formulas is typed for each person. Where the CTC is added up from the
     * components, none can be taken from it.
     *
     * @return array<int, self>
     */
    public static function for(SalaryComponentType $type, bool $addsUp = false): array
    {
        $ways = match ($type) {
            SalaryComponentType::Earning, SalaryComponentType::Reimbursement => self::cases(),
            SalaryComponentType::Variable => [self::PercentOfCtc, self::Fixed, self::PerOffer, self::Formula],
            SalaryComponentType::Input => [self::PerOffer],
            default => array_filter(self::cases(), fn (self $way): bool => $way !== self::Balance),
        };

        return array_values(array_filter($ways, fn (self $way): bool => ! $addsUp || ! $way->needsTheCtc($type)));
    }

    /**
     * Whether this can only be worked out once the CTC is known. The gross pay is the sum of the monthly components, so they
     * cannot be taken from it either.
     */
    public function needsTheCtc(SalaryComponentType $type): bool
    {
        return in_array($this, [self::PercentOfCtc, self::PercentOfFixedCtc, self::Balance], true)
            || ($this === self::PercentOfGross && $type->isPaidMonthly());
    }

    /**
     * Whether the percentage is a share of the pay itself, so never more than all of it. One of other components can be:
     * an allowance of 150% of Basic.
     */
    public function isShareOfPay(): bool
    {
        return in_array($this, [self::PercentOfCtc, self::PercentOfFixedCtc, self::PercentOfGross], true);
    }
}
