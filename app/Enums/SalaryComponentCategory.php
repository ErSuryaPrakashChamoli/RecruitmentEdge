<?php

namespace App\Enums;

/**
 * What an earning counts as, as HumIQ classifies it. Basic, dearness and retaining allowance are "wages" in full under the
 * Labour Codes; the rest counts only for the part above half of the pay. The statutory bonus goes by Basic and dearness
 * allowance alone.
 */
enum SalaryComponentCategory: string
{
    case Basic = 'basic';
    case DearnessAllowance = 'da';
    case RetainingAllowance = 'retaining';
    case HouseRent = 'hra';

    /** The statutory bonus paid with the monthly pay: so much less of it is due at the end of the year. */
    case Bonus = 'bonus';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Basic => 'Basic',
            self::DearnessAllowance => 'Dearness allowance (DA)',
            self::RetainingAllowance => 'Retaining allowance',
            self::HouseRent => 'House rent allowance (HRA)',
            self::Bonus => 'Statutory bonus, paid every month',
            self::Other => 'Other allowance',
        };
    }
}
