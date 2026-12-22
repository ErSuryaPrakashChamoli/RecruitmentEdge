<?php

namespace App\Enums;

/**
 * What a component of a salary structure can be left out of. Everything paid counts for all of them until the administrator
 * says otherwise, as in HumIQ's component list.
 */
enum SalaryCount: string
{
    case Ctc = 'ctc';
    case Gross = 'gross';
    case InsuranceContributions = 'esi';
    case InsuranceLimit = 'esi_limit';
    case ProfessionalTax = 'pt';
    case LabourWelfareFund = 'lwf';
    case IncomeTax = 'tax';

    public function label(): string
    {
        return match ($this) {
            self::Ctc => 'CTC (paid on top of it)',
            self::Gross => 'Gross pay (not paid out with the salary)',
            self::InsuranceContributions => 'ESI contributions',
            self::InsuranceLimit => 'ESI limit of wages',
            self::ProfessionalTax => 'Professional tax',
            self::LabourWelfareFund => 'Labour welfare fund',
            self::IncomeTax => 'Income tax (tax-free)',
        };
    }

    /**
     * What a kind of component counts for unless it is left out of it. A reimbursement is no wages; what the company pays
     * for a person is part of the CTC or not.
     *
     * @return array<int, self>
     */
    public static function for(SalaryComponentType $type, bool $inIndia = true): array
    {
        $counts = match ($type) {
            SalaryComponentType::Earning => self::cases(),
            SalaryComponentType::Reimbursement => [self::Ctc, self::Gross],
            SalaryComponentType::Benefit => [self::Ctc],
            default => [],
        };

        return array_values(array_filter($counts, fn (self $count): bool => $inIndia || in_array($count, [self::Ctc, self::Gross], true)));
    }
}
