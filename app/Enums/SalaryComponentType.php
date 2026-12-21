<?php

namespace App\Enums;

/**
 * What a component of a salary structure is to the person: paid each month, paid back to them each month without tax, paid
 * on performance, paid for them by the company, taken off the pay, or only a figure the formulas read.
 */
enum SalaryComponentType: string
{
    case Earning = 'earning';

    /** Paid every month like an earning, but it is no wages: no tax, PF, ESI, professional tax, welfare fund or bonus on it. */
    case Reimbursement = 'reimbursement';

    /** Paid on performance: a yearly target, so its amounts are per year. */
    case Variable = 'variable';
    case Benefit = 'benefit';
    case Deduction = 'deduction';

    /** Typed on each offer and read by formulas, never paid. */
    case Input = 'input';

    public function label(): string
    {
        return match ($this) {
            self::Earning => 'Paid every month',
            self::Reimbursement => 'Reimbursement, no tax',
            self::Variable => 'Variable pay, a yearly target',
            self::Benefit => 'Company pays it for them',
            self::Deduction => 'Taken off the pay',
            self::Input => 'Figure for formulas only',
        };
    }

    /**
     * What an amount typed for it is for, to put after its name: "Conveyance allowance, a month".
     */
    public function per(): string
    {
        return match ($this) {
            self::Variable => ', a year',
            self::Input => ', for the formulas',
            default => ', a month',
        };
    }

    /**
     * Whether it is paid to the person every month.
     */
    public function isPaidMonthly(): bool
    {
        return in_array($this, [self::Earning, self::Reimbursement], true);
    }
}
