<?php

namespace App\Enums;

/**
 * What an earning counts as. Basic and dearness allowance are "wages" in full under the Labour Codes; the rest counts only
 * for the part above half of the pay.
 */
enum SalaryComponentCategory: string
{
    case Basic = 'basic';
    case DearnessAllowance = 'da';
    case HouseRent = 'hra';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Basic => 'Basic',
            self::DearnessAllowance => 'Dearness or retaining allowance',
            self::HouseRent => 'House rent allowance (HRA)',
            self::Other => 'Other allowance',
        };
    }
}
