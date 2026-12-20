<?php

namespace App\Services\Salary;

use App\Services\ClientCurrency;

/**
 * A breakup as the lines of a table, the same for the screen, the PDF letter and the Word letter: headings, amounts and
 * sums, already written in the client's currency. The candidate's letter speaks to them and leaves out what is only of
 * interest to the company.
 */
final class SalaryBreakupLines
{
    public const string HEADING = 'heading';

    public const string AMOUNT = 'amount';

    public const string SUM = 'sum';

    /** The CTC and the take-home: the figures people look for. */
    public const string RESULT = 'result';

    /**
     * @return array<int, array{kind: string, label: string, note: string|null, monthly: string, yearly: string}>
     */
    public static function of(SalaryBreakup $breakup, bool $forCandidate = false): array
    {
        $company = $breakup->rowsOf(SalaryBreakup::COMPANY);
        $deductions = $breakup->rowsOf(SalaryBreakup::DEDUCTION);
        // Breakups frozen before 20 December 2026 have the PF charges over the CTC, where only the company sees them.
        $over = array_filter($breakup->rowsOf(SalaryBreakup::OVER_CTC), fn (array $row): bool => ! $forCandidate || $row['key'] !== 'pf_charges');
        $variable = self::amounts($breakup->rowsOf(SalaryBreakup::VARIABLE));
        $lines = [
            self::heading($forCandidate ? 'Paid to you every month' : 'Paid every month'),
            ...self::amounts($breakup->rowsOf(SalaryBreakup::EARNING)),
            self::sum('Gross pay', $breakup->gross()),
            ...($company !== [] ? [self::heading('Paid by the company, part of the CTC'), ...self::amounts($company)] : []),
        ];

        // Part of the CTC, or outside it and then after it, as in HumIQ's letters.
        $lines = $variable !== [] && $breakup->variableInCtc
            ? [...$lines, ...($company !== [] ? [self::sum('Fixed CTC', $breakup->fixed())] : []), ...$variable, self::sum('CTC', ['monthly' => null, 'yearly' => $breakup->ctc], self::RESULT)]
            : [...$lines, self::sum('CTC', ['monthly' => round($breakup->ctc / 12, 2), 'yearly' => $breakup->ctc], self::RESULT), ...($variable !== [] ? [self::heading('Outside the CTC'), ...$variable] : [])];

        if ($deductions !== []) {
            $lines = [...$lines, self::heading($forCandidate ? 'Taken off your pay' : 'Taken off the pay'), ...self::amounts($deductions)];
        }

        $lines[] = self::sum('Take-home, before income tax', $breakup->takeHome(), self::RESULT);

        if (($afterTax = $breakup->takeHomeAfterTax()) !== null && (! $forCandidate || $breakup->taxInLetter)) {
            $lines = [...$lines, ...self::amounts($breakup->rowsOf(SalaryBreakup::TAX)), self::sum('Take-home after income tax, estimate', $afterTax, self::RESULT)];
        }

        if ($over !== []) {
            $lines = [...$lines, self::heading('Paid by the company, over the CTC'), ...self::amounts(array_values($over))];
        }

        return $lines;
    }

    /**
     * What the candidate should know about the figures.
     *
     * @return array<int, string>
     */
    public static function notes(SalaryBreakup $breakup): array
    {
        return array_values(array_filter([
            $breakup->taxInLetter && $breakup->incomeTax() !== null
                ? 'Take-home is for a usual month. The income tax is an estimate for a full year at this pay under the new tax regime, with no other income. What is taken off depends on the months worked and on what you declare.'
                : 'Take-home is for a usual month. Income tax is taken off as the law says and is not shown here.',
            $breakup->variable > 0 ? 'Variable pay depends on performance and is not part of the monthly pay.' : null,
            self::isRounded($breakup) ? 'Monthly amounts are whole rupees, so twelve months can differ from the CTC by a few rupees.' : null,
            array_intersect(array_column($breakup->rows, 'key'), ['pf_employee', 'esi_employee', 'pt', 'lwf_employee']) !== [] ? 'Statutory amounts follow the law and change when it does.' : null,
        ]));
    }

    /**
     * Whether the rows of a year miss the CTC by no more than what rounding twelve months makes: half a rupee a month either
     * way, and up to a rupee more where the company's shares and the pay follow each other.
     */
    private static function isRounded(SalaryBreakup $breakup): bool
    {
        $missing = $breakup->ctc - $breakup->fixed()['yearly'] - ($breakup->variableInCtc ? $breakup->variable : 0);

        return abs($missing) >= 0.5 && $missing >= -12 && $missing <= 18;
    }

    public static function money(float $amount): string
    {
        return ClientCurrency::format($amount, floor($amount) === $amount ? 0 : 2);
    }

    /**
     * @param  array<int, array{label: string, monthly: float|null, yearly: float, note: string|null}>  $rows
     * @return array<int, array{kind: string, label: string, note: string|null, monthly: string, yearly: string}>
     */
    private static function amounts(array $rows): array
    {
        return array_map(fn (array $row): array => [
            'kind' => self::AMOUNT,
            'label' => $row['label'],
            'note' => $row['note'],
            'monthly' => $row['monthly'] !== null ? self::money($row['monthly']) : '—',
            'yearly' => self::money($row['yearly']),
        ], $rows);
    }

    /**
     * @return array{kind: string, label: string, note: null, monthly: string, yearly: string}
     */
    private static function heading(string $label): array
    {
        return ['kind' => self::HEADING, 'label' => $label, 'note' => null, 'monthly' => '', 'yearly' => ''];
    }

    /**
     * @param  array{monthly: float|null, yearly: float}  $amounts
     * @return array{kind: string, label: string, note: null, monthly: string, yearly: string}
     */
    private static function sum(string $label, array $amounts, string $kind = self::SUM): array
    {
        return ['kind' => $kind, 'label' => $label, 'note' => null, 'monthly' => $amounts['monthly'] !== null ? self::money($amounts['monthly']) : '', 'yearly' => self::money($amounts['yearly'])];
    }
}
