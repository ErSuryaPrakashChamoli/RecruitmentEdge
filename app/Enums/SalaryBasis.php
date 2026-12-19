<?php

namespace App\Enums;

/**
 * How a candidate's monthly salary figure is stated: cost to company, or the net pay they take home.
 */
enum SalaryBasis: string
{
    case MonthlyCtc = 'monthly_ctc';
    case MonthlyNetPay = 'monthly_net_pay';

    public function label(): string
    {
        return match ($this) {
            self::MonthlyCtc => 'Monthly CTC',
            self::MonthlyNetPay => 'Monthly net pay (in hand)',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::MonthlyCtc => 'CTC',
            self::MonthlyNetPay => 'net pay',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $basis): array => [$basis->value => $basis->label()])->all();
    }
}
