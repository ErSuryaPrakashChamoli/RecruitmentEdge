<?php

namespace App\Enums;

/**
 * What a component of a salary structure is to the person: paid each month, paid on performance, paid for them by the
 * company inside the CTC, or taken off the pay.
 */
enum SalaryComponentType: string
{
    case Earning = 'earning';

    /** Paid on performance: a yearly target, so its amounts are per year. */
    case Variable = 'variable';
    case Benefit = 'benefit';
    case Deduction = 'deduction';

    public function label(): string
    {
        return match ($this) {
            self::Earning => 'Paid every month',
            self::Variable => 'Variable pay, a yearly target',
            self::Benefit => 'Company pays it for them, inside the CTC',
            self::Deduction => 'Taken off the pay',
        };
    }
}
