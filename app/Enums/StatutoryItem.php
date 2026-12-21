<?php

namespace App\Enums;

/**
 * The statutory parts of an Indian salary an administrator switches on or off in a salary structure, and may let a
 * recruiter leave out of one offer.
 */
enum StatutoryItem: string
{
    case ProvidentFund = 'pf';
    case StateInsurance = 'esi';
    case Gratuity = 'gratuity';
    case StatutoryBonus = 'bonus';
    case ProfessionalTax = 'pt';
    case LabourWelfareFund = 'lwf';

    public function label(): string
    {
        return match ($this) {
            self::ProvidentFund => 'Provident fund (PF)',
            self::StateInsurance => 'ESI',
            self::Gratuity => 'Gratuity',
            self::StatutoryBonus => 'Statutory bonus',
            self::ProfessionalTax => 'Professional tax (PT)',
            self::LabourWelfareFund => 'Labour welfare fund (LWF)',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::ProvidentFund => 'PF',
            self::StateInsurance => 'ESI',
            self::Gratuity => 'Gratuity',
            self::StatutoryBonus => 'Statutory bonus',
            self::ProfessionalTax => 'PT',
            self::LabourWelfareFund => 'LWF',
        };
    }

    /**
     * Whether it is set by the state the person works in; the others are the same all over India.
     */
    public function isByState(): bool
    {
        return in_array($this, [self::ProfessionalTax, self::LabourWelfareFund], true);
    }

    /**
     * Whether the administrator chooses if the company's share is part of the CTC or over it (owner, 2026-12-21).
     */
    public function hasCtcChoice(): bool
    {
        return in_array($this, [self::ProvidentFund, self::Gratuity, self::StatutoryBonus], true);
    }

    /**
     * Whether the company's share is part of the CTC. That of ESI and the welfare fund always is; until somebody chooses,
     * that of PF is too, and gratuity and the statutory bonus are over it. What is taken off the pay, as professional tax,
     * is part of the CTC with the pay.
     *
     * @param  array<string, mixed>  $setting  the item's entry of SalaryStructure::$statutory
     */
    public function isInsideCtc(array $setting): bool
    {
        return $this->hasCtcChoice() ? (bool) ($setting['in_ctc'] ?? $this === self::ProvidentFund) : true;
    }
}
