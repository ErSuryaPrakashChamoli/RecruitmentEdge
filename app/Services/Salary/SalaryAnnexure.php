<?php

namespace App\Services\Salary;

use App\Enums\StatutoryItem;
use App\Models\Offer;
use App\Services\ClientCurrency;
use App\Services\OfferLetterRenderer;

/**
 * Annexure A of a full offer letter: every part of the salary with its month, its year and a remark, the same for the PDF
 * and the Word letter. It names the parts candidates and auditors look for (employer PF, gratuity, variable pay, joining
 * bonus, employee PF, professional tax, income tax) even when there is none, as "Nil". The figures are the breakup kept
 * with the offer; an offer without one shows its fixed pay, variable pay and CTC.
 *
 * @phpstan-type Row array{kind: string, label: string, monthly: string, yearly: string, remark: string}
 */
final readonly class SalaryAnnexure
{
    public const string TITLE = 'Annexure A: Salary Structure';

    public const string HEADING = 'heading';

    public const string AMOUNT = 'amount';

    public const string TOTAL = 'total';

    public const string NIL = 'Nil';

    private const string NOT_SAID = '—';

    /**
     * @param  array<int, string>  $about  "Candidate: …", "Designation: …", "Effective from: …"
     * @param  array<int, Row>  $rows
     * @param  array<int, string>  $notes
     */
    private function __construct(public array $about, public array $rows, public array $notes) {}

    public static function of(Offer $offer): self
    {
        $values = app(OfferLetterRenderer::class)->mergeTagValues($offer);
        $breakup = $offer->breakup();
        $bonus = (float) $offer->joining_bonus;

        return new self(
            self::about($values['candidate_name'], $values['designation'], $values['expected_joining_date']),
            $breakup !== null ? self::rows($breakup, $bonus) : self::withoutBreakup($offer, $bonus),
            array_values(array_filter([
                'CTC is not the same as take-home pay.'.($breakup !== null ? ' What the company contributes is part of the CTC and is not paid out each month.' : ' Statutory deductions and income tax are taken off as the law says.'),
                ...($breakup !== null ? SalaryBreakupLines::notes($breakup) : []),
                $bonus > 0 ? 'The joining bonus is paid once. It is not part of the CTC.' : null,
            ])),
        );
    }

    /**
     * The table before there is an offer: its lines, with a mark where the figures come.
     */
    public static function example(): self
    {
        $row = fn (string $kind, string $label, string $remark = '', string $amount = '[Amount]'): array => ['kind' => $kind, 'label' => $label, 'monthly' => $amount, 'yearly' => $amount, 'remark' => $remark];

        return new self(self::about('[Candidate name]', '[Designation]', '[Expected joining date]'), [
            $row(self::AMOUNT, 'Basic salary, HRA, allowances', 'One line for each part of your salary structure'),
            self::total('Gross earnings (A)', '[Amount]', '[Amount]', 'Before employee deductions'),
            $row(self::AMOUNT, 'Employer provident fund'),
            $row(self::AMOUNT, 'Gratuity provision'),
            $row(self::AMOUNT, 'Other employer contributions', 'ESI, labour welfare fund and others, where they apply'),
            $row(self::AMOUNT, 'Variable pay'),
            self::total('Total CTC (A + employer contributions)', '[Amount]', '[Amount]'),
            $row(self::AMOUNT, 'Joining bonus', 'Paid once'),
            $row(self::AMOUNT, 'Employee provident fund'),
            $row(self::AMOUNT, 'Professional tax'),
            $row(self::AMOUNT, 'TDS / income tax', 'As per your tax declarations'),
            $row(self::AMOUNT, 'Other deductions', 'ESI, labour welfare fund and others, where they apply'),
            self::total('Total employee deductions (B)', '[Amount]', '[Amount]'),
            self::total('Estimated net take-home (A − B)', '[Amount]', '[Amount]', 'Indicative; actual payroll may vary'),
        ], ['What does not apply to a person is shown as "Nil".']);
    }

    /**
     * @return array<int, string>
     */
    private static function about(string $candidate, string $designation, string $from): array
    {
        return ["Candidate: {$candidate}", "Designation: {$designation}", "Effective from: {$from}"];
    }

    /**
     * The columns' titles. The currency stands there once, so the amounts themselves are plain.
     *
     * @return array<int, string>
     */
    public static function columns(): array
    {
        $currency = ClientCurrency::code();

        return ['Salary component', "Monthly ({$currency})", "Annual ({$currency})", 'Remarks'];
    }

    /**
     * @return array<int, Row>
     */
    private static function rows(SalaryBreakup $breakup, float $bonus): array
    {
        // PF charges over the CTC are of interest to the company only, as in the short table (SalaryBreakupLines).
        $over = array_filter($breakup->rowsOf(SalaryBreakup::OVER_CTC), fn (array $row): bool => $row['key'] !== 'pf_charges');
        $company = $breakup->rowsOf(SalaryBreakup::COMPANY);
        $variable = $breakup->rowsOf(SalaryBreakup::VARIABLE);
        $variableInside = $variable === [] || $breakup->variableInCtc;
        $named = ['pf_employer' => 'Employer provident fund', 'gratuity' => 'Gratuity provision'];
        // Over the CTC it has its line further down, so it is not "Nil" here.
        $namedInside = array_diff_key($named, array_flip(array_column($over, 'key')));
        $earnings = $breakup->rowsOf(SalaryBreakup::EARNING);
        $sum = 'A + employer contributions'.($variable !== [] && $variableInside ? ' + variable pay' : '')
            .(array_any($earnings, fn (array $row): bool => $row['over_ctc'] ?? false) ? ', less what is paid on top of the CTC' : '');

        return [
            ...array_map(self::amount(...), $earnings),
            self::total('Gross earnings (A)', ...self::sums($breakup->gross()), remark: 'Before employee deductions'),
            ...self::named($namedInside, $company, 'Not part of the CTC'),
            ...self::others($company, $named),
            ...($variableInside ? self::variable($variable) : []),
            self::total("Total CTC ({$sum})", self::money(round($breakup->ctc / 12, 2)), self::money($breakup->ctc)),
            ['kind' => self::HEADING, 'label' => 'Over and above the CTC', 'monthly' => '', 'yearly' => '', 'remark' => ''],
            ...array_map(fn (array $row): array => self::amount([...$row, 'label' => $named[$row['key']] ?? $row['label']]), array_values($over)),
            ...($variableInside ? [] : self::variable($variable)),
            self::joiningBonus($bonus),
            ['kind' => self::HEADING, 'label' => 'Deductions from your pay', 'monthly' => '', 'yearly' => '', 'remark' => ''],
            ...self::deductions($breakup),
        ];
    }

    /**
     * @return array<int, Row>
     */
    private static function deductions(SalaryBreakup $breakup): array
    {
        $rows = $breakup->rowsOf(SalaryBreakup::DEDUCTION);
        $tax = $breakup->taxInLetter ? $breakup->incomeTax() : null;
        $sum = $breakup->deductions();
        $professionalTax = array_find($rows, fn (array $row): bool => $row['key'] === 'pt');

        return [
            ...self::named(['pf_employee' => 'Employee provident fund'], $rows),
            ...match (true) {
                $professionalTax !== null => [self::amount($professionalTax)],
                self::professionalTaxIsOpen($breakup) => [self::said('Professional tax', self::NOT_SAID, 'As per the law of your state')],
                default => [self::said('Professional tax', self::NIL)],
            },
            ...self::others($rows, ['pf_employee' => '', 'pt' => '']),
            $tax !== null
                ? ['kind' => self::AMOUNT, 'label' => 'TDS / income tax (estimate)', 'monthly' => self::money($tax['monthly']), 'yearly' => self::money($tax['yearly']), 'remark' => 'As per your tax declarations']
                : self::said('TDS / income tax', self::NOT_SAID, 'As per your tax declarations. Not included below'),
            self::total('Total employee deductions (B)', ...self::sums(['monthly' => $sum['monthly'] + ($tax['monthly'] ?? 0), 'yearly' => $sum['yearly'] + ($tax['yearly'] ?? 0)])),
            self::total('Estimated net take-home (A − B)', ...self::sums(($tax !== null ? $breakup->takeHomeAfterTax() : null) ?? $breakup->takeHome()), remark: ($tax === null ? 'Before income tax. ' : '').'Indicative; actual payroll may vary'),
        ];
    }

    /**
     * Whether RMS could not work it out, so "Nil" would be wrong: the state is not known, or its rates are not on record.
     */
    private static function professionalTaxIsOpen(SalaryBreakup $breakup): bool
    {
        return ! in_array(StatutoryItem::ProfessionalTax->value, $breakup->notGiven, true)
            && ($breakup->state === null || array_any($breakup->warnings, fn (string $warning): bool => str_contains($warning, 'levies professional tax')));
    }

    /**
     * @return array<int, Row>
     */
    private static function withoutBreakup(Offer $offer, float $bonus): array
    {
        $a = fn (string $label, float $yearly, string $remark = ''): array => $yearly > 0
            ? ['kind' => self::AMOUNT, 'label' => $label, 'monthly' => self::money(round($yearly / 12, 2)), 'yearly' => self::money($yearly), 'remark' => $remark]
            : self::said($label, self::NIL);
        $ctc = (float) $offer->offered_ctc;

        return [
            $a('Fixed pay', (float) ($offer->fixed_salary ?? $ctc), 'Before employee deductions'),
            $a('Variable pay', (float) $offer->variable_salary, 'Depends on performance. A twelfth is shown per month'),
            self::total('Total CTC', self::money(round($ctc / 12, 2)), self::money($ctc)),
            self::joiningBonus($bonus),
        ];
    }

    /**
     * The lines that are always there, "Nil" where the person has none.
     *
     * @param  array<string, string>  $labels  key => label
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, Row>
     */
    private static function named(array $labels, array $rows, string $whenNone = ''): array
    {
        $rows = array_column($rows, null, 'key');

        return array_map(
            fn (string $key, string $label): array => isset($rows[$key]) ? self::amount([...$rows[$key], 'label' => $label]) : self::said($label, self::NIL, $whenNone),
            array_keys($labels),
            $labels,
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, string>  $named  those that have their line already
     * @return array<int, Row>
     */
    private static function others(array $rows, array $named): array
    {
        return array_map(self::amount(...), array_values(array_filter($rows, fn (array $row): bool => ! isset($named[$row['key']]))));
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, Row>
     */
    private static function variable(array $rows): array
    {
        return $rows === [] ? [self::said('Variable pay', self::NIL)] : array_map(fn (array $row): array => self::amount([
            ...$row,
            'monthly' => $row['monthly'] ?? round($row['yearly'] / 12, 2),
            'note' => implode('. ', array_filter([$row['note'], $row['monthly'] === null ? 'A twelfth is shown per month' : null])),
        ]), $rows);
    }

    /**
     * @return Row
     */
    private static function joiningBonus(float $bonus): array
    {
        return $bonus > 0
            ? ['kind' => self::AMOUNT, 'label' => 'Joining bonus', 'monthly' => self::NOT_SAID, 'yearly' => self::money($bonus), 'remark' => 'Paid once']
            : self::said('Joining bonus', self::NIL);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return Row
     */
    private static function amount(array $row): array
    {
        return ['kind' => self::AMOUNT, 'label' => $row['label'], 'monthly' => $row['monthly'] !== null ? self::money($row['monthly']) : self::NOT_SAID, 'yearly' => self::money($row['yearly']), 'remark' => (string) $row['note']];
    }

    /**
     * @return Row
     */
    private static function said(string $label, string $word, string $remark = ''): array
    {
        return ['kind' => self::AMOUNT, 'label' => $label, 'monthly' => $word, 'yearly' => $word, 'remark' => $remark];
    }

    /**
     * @return Row
     */
    private static function total(string $label, string $monthly, string $yearly, string $remark = ''): array
    {
        return ['kind' => self::TOTAL, 'label' => $label, 'monthly' => $monthly, 'yearly' => $yearly, 'remark' => $remark];
    }

    /**
     * @param  array{monthly: float, yearly: float}  $amounts
     * @return array{string, string}
     */
    private static function sums(array $amounts): array
    {
        return [self::money($amounts['monthly']), self::money($amounts['yearly'])];
    }

    private static function money(float $amount): string
    {
        return ClientCurrency::typed($amount);
    }
}
