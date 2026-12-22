<?php

use App\Enums\StatutoryItem;
use App\Services\Salary\SalaryBreakup;
use App\Services\Salary\SalaryBreakupLines;
use App\Services\Salary\SalaryCalculator;
use App\Services\Salary\SalaryStructureDefinition;
use App\Services\Salary\SalaryTerms;
use App\Services\Salary\StatutoryMath;
use App\Services\Salary\StatutoryRules;

/**
 * The monthly amounts of a breakup, by row key.
 *
 * @return array<string, float|null>
 */
function monthlyOf(SalaryBreakup $breakup): array
{
    return array_column($breakup->rows, 'monthly', 'key');
}

/**
 * @param  array<string, mixed>  $with
 */
function breakupOf(float $ctc, string $preset = 'standard', array $with = [], array $statutory = [], float $variable = 0): SalaryBreakup
{
    $structure = SalaryStructureDefinition::presets()[$preset];

    return app(SalaryCalculator::class)->breakup(new SalaryTerms(...[
        'ctc' => $ctc,
        'variable' => $variable,
        'components' => SalaryStructureDefinition::components($structure['components']),
        'statutory' => SalaryStructureDefinition::statutory(array_replace_recursive($structure['statutory'], $statutory)),
        'state' => null,
        'on' => '2027-01-04',
        ...$with,
    ]));
}

/**
 * The three examples of the company's own workbook (Salary-breakup-calculator-Standard-structure.xlsx, sheet "Many CTCs"),
 * less the PF administration and insurance charges, which the workbook leaves out: twice 0.5% of 25,000 a month. Owner,
 * 2026-12-20: they are part of the CTC.
 */
test('a CTC comes to the salary of the company\'s workbook, less the PF charges', function (float $ctc, bool $pf, array $expected): void {
    $breakup = breakupOf($ctc, 'minimum_basic', ['leftOut' => $pf ? [] : ['pf']]);
    $monthly = monthlyOf($breakup);

    expect([
        $monthly['basic'],
        $monthly['house_rent_allowance'],
        $monthly['special_allowance'] ?? 0.0,
        $breakup->gross()['monthly'],
        $monthly['pf_employer'] ?? 0.0,
        $monthly['gratuity'],
        $monthly['pf_employee'] ?? 0.0,
        $breakup->takeHome()['monthly'],
    ])->toEqual($expected);
})->with([
    '4,17,828 without PF' => [417828, false, [25000, 8617, 0, 33617, 0, 1202, 0, 33617]],
    '6,00,000 with PF' => [600000, true, [25000, 12500, 8048, 45548, 3000, 1202, 3000, 42548]],
    '12,00,000 with PF' => [1200000, true, [50000, 25000, 19346, 94346, 3000, 2404, 3000, 91346]],
]);

/**
 * As in HumIQ a month is in whole rupees and the year is twelve of them, so the year can miss the CTC by a few rupees.
 */
test('a month of what is part of the CTC is a twelfth of it, to the rupee, whatever the CTC', function (float $ctc, float $variable, ?string $state): void {
    $outside = breakupOf($ctc, with: ['state' => $state], variable: $variable);
    $inside = breakupOf($ctc, with: ['state' => $state], statutory: ['variable' => ['in_ctc' => true], 'gratuity' => ['in_ctc' => true]], variable: $variable);

    expect($outside->fixed()['monthly'])->toEqualWithDelta(round($ctc / 12), 1)
        ->and($inside->fixed()['monthly'])->toEqualWithDelta(round(($ctc - $variable) / 12), 1)
        ->and($inside->fixed()['yearly'] + $variable)->toEqualWithDelta($ctc, 18)
        ->and(collect($inside->rows)->where('group', '!=', SalaryBreakup::TAX)->min('yearly'))->toBeGreaterThan(0);
})->with([
    [180000, 0, 'MH'], [252007, 0, 'KA'], [300000.50, 0, 'HR'], [417826, 0, 'TN'], [600000, 60000, 'MH'], [999999, 99999, 'WB'], [1000007, 0, 'DL'], [25000000, 5000000, null],
]);

/**
 * Owner, 2026-12-21: the administrator chooses whether the company's PF, gratuity, the statutory bonus and the variable pay are
 * part of the CTC.
 */
test('variable pay is part of the CTC or outside it, as the structure says', function (): void {
    $outside = breakupOf(1200000, variable: 200000);
    $inside = breakupOf(1200000, statutory: ['variable' => ['in_ctc' => true]], variable: 200000);

    expect($outside)
        ->variableInCtc->toBeFalse()
        ->gross()->toBe(breakupOf(1200000)->gross())
        ->fixedPay()->toEqual(1200000)
        ->and($outside->row('variable'))->toMatchArray(['yearly' => 200000.0, 'note' => 'Yearly target, paid on performance'])
        ->and(array_column(SalaryBreakupLines::of($outside), 'label'))->toContain('Outside the CTC')
        ->and($inside)
        ->variableInCtc->toBeTrue()
        ->fixedPay()->toEqual(1000000)
        ->and(array_column(SalaryBreakupLines::of($inside), 'label'))->not->toContain('Outside the CTC')
        // Basic is 40% of the CTC both ways; only the special allowance is less.
        ->and(monthlyOf($inside)['basic'])->toBe(monthlyOf($outside)['basic'])
        ->and($inside->fixed()['monthly'])->toBe(83333.0);
});

test('gratuity is part of the CTC or over it, as the structure says', function (): void {
    $over = breakupOf(1200000);
    $inside = breakupOf(1200000, statutory: ['gratuity' => ['in_ctc' => true]]);

    // 4.81% of half of the pay: the pay is less by what is set aside for it.
    expect($over->row('gratuity'))->toMatchArray(['group' => 'over_ctc', 'monthly' => 2326.0])
        ->and($over->gross()['monthly'])->toBe(96750.0)
        ->and($inside->row('gratuity')['group'])->toBe('company')
        ->and($inside->gross()['monthly'])->toBe(96750.0 - $inside->row('gratuity')['monthly'])
        ->and($inside->fixed()['monthly'])->toBe(100000.0);
});

test('the company\'s PF with its charges is part of the CTC or over it, as the structure says', function (): void {
    $inside = breakupOf(1200000);
    $over = breakupOf(1200000, statutory: ['pf' => ['in_ctc' => false]]);
    $candidateReads = array_column(SalaryBreakupLines::of($over, forCandidate: true), 'label');

    expect($inside->row('pf_employer')['group'])->toBe('company')
        ->and($inside->gross()['monthly'])->toBe(96750.0)
        // 12% and twice 0.5% of the 25,000 limit, now on top: the whole CTC is paid every month.
        ->and($over->row('pf_employer'))->toMatchArray(['group' => 'over_ctc', 'monthly' => 3000.0])
        ->and($over->row('pf_charges'))->toMatchArray(['group' => 'over_ctc', 'monthly' => 250.0])
        ->and($over->gross()['monthly'])->toBe(100000.0)
        ->and($over->fixed()['monthly'])->toBe(100000.0)
        // The person's own share is taken off the pay either way.
        ->and($over->row('pf_employee'))->toMatchArray(['group' => 'deduction', 'monthly' => 3000.0])
        ->and($over->takeHome()['monthly'])->toBe(97000.0)
        ->and($candidateReads)->toContain('Paid by the company, over the CTC', 'PF, company\'s share')
        ->and($candidateReads)->not->toContain('PF administration and insurance');
});

/**
 * Owner, 2026-12-22, as HumIQ's `pf_charges_in_ctc`: the charges alone can be over the CTC. The figures are HumIQ's own
 * (hcms CtcChoicesTest): its Standard structure at 6,00,000 with a conveyance of 1,600 pays 47,170 with the charges over the
 * CTC and 46,949 with them in it, however the rest of the CTC is written.
 */
test('the PF charges alone are over the CTC where the structure says so, the company\'s PF still in it', function (string $rest): void {
    $standard = fn (array $pf): SalaryBreakup => breakupOf(600000, with: ['components' => SalaryStructureDefinition::components([
        ['key' => 'basic', 'name' => 'Basic', 'type' => 'earning', 'category' => 'basic', 'calculation' => 'percent_of_ctc', 'value' => 40],
        ['key' => 'hra', 'name' => 'HRA', 'type' => 'earning', 'category' => 'hra', 'calculation' => 'percent_of_basic', 'value' => 50],
        ['key' => 'conv', 'name' => 'Conveyance', 'type' => 'earning', 'category' => 'other', 'calculation' => 'per_offer', 'editable' => true],
        ['key' => 'special', 'name' => 'Special allowance', 'type' => 'earning', 'category' => 'other', 'calculation' => 'formula', 'formula' => $rest],
    ]), 'amounts' => ['conv' => 1600]], statutory: ['pf' => $pf]);
    [$inside, $over] = [$standard([]), $standard(['charges_in_ctc' => false])];

    expect($inside->row('pf_charges'))->toMatchArray(['group' => 'company', 'monthly' => 234.0])
        ->and($inside->gross()['monthly'])->toBe(46949.0)
        ->and($over->row('pf_employer'))->toMatchArray(['group' => 'company', 'monthly' => 2830.0])
        ->and($over->row('pf_charges')['group'])->toBe('over_ctc')
        ->and($over->row('pf_charges')['monthly'])->toBeGreaterThan(0.0)
        ->and($over->gross()['monthly'])->toBe(47170.0)
        ->and($over->fixed()['monthly'])->toBe(50000.0)
        ->and(array_column(SalaryBreakupLines::of($over, forCandidate: true), 'label'))->not->toContain('PF administration and insurance');
})->with([
    'PF named' => 'max(0, ctc_monthly - basic - hra - conv - pf_employer)',
    'PF not named' => 'max(0, ctc_monthly - basic - hra - conv)',
    'from gross pay' => 'max(0, gross_monthly - basic - hra - conv)',
]);

test('the PF charges go over the CTC with the company\'s PF, whatever their own choice says', function (): void {
    $over = breakupOf(1200000, statutory: ['pf' => ['in_ctc' => false, 'charges_in_ctc' => true]]);

    expect($over->row('pf_charges'))->toMatchArray(['group' => 'over_ctc', 'monthly' => 250.0])
        ->and($over->gross()['monthly'])->toBe(100000.0);
});

test('formulas and percentages of the gross pay read the company\'s PF as nothing where it is over the CTC', function (array $statutory, float $hra, float $shift): void {
    $breakup = ownStructure([
        ['name' => 'Basic', 'category' => 'basic', 'calculation' => 'percent_of_ctc', 'value' => 50],
        ['name' => 'HRA', 'category' => 'hra', 'calculation' => 'percent_of_gross', 'value' => 20],
        ['name' => 'Shift allowance', 'calculation' => 'formula', 'formula' => 'pf_employer + 1000'],
    ], statutory: ['pf' => ['on' => true, ...$statutory]]);

    expect(monthlyOf($breakup))->toMatchArray(['hra' => $hra, 'shift_allowance' => $shift])
        ->and($breakup->fixed()['monthly'])->toBe(100000.0);
})->with([
    'part of the CTC' => [['in_ctc' => true], 19350, 4000],
    'over it' => [['in_ctc' => false], 20000, 1000],
]);

test('the statutory bonus is part of the CTC or over it, as the structure says', function (): void {
    $given = fn (bool $isInside): SalaryBreakup => breakupOf(360000, statutory: ['bonus' => ['on' => true, 'in_ctc' => $isInside]]);

    // 30,000 a month less PF, its charges and ESI on half of the pay; a twelfth of 7,000 is 583.
    expect($given(false)->row('bonus'))->toMatchArray(['group' => 'over_ctc', 'monthly' => 583.0, 'note' => 'Paid once a year, as the law says'])
        ->and($given(false)->gross()['monthly'])->toBe(27746.0)
        ->and($given(true)->row('bonus'))->toMatchArray(['group' => 'company', 'monthly' => 583.0, 'note' => 'Set aside monthly, paid once a year as the law says'])
        ->and(monthlyOf($given(true)))->toMatchArray(['basic' => 12000.0, 'house_rent_allowance' => 6000.0, 'special_allowance' => 9206.0, 'pf_employer' => 1632.0, 'pf_charges' => 136.0, 'esi_employer' => 443.0])
        ->and($given(true)->fixed()['monthly'])->toBe(30000.0);
});

/**
 * Owner, 2026-12-21: as HumIQ's bonus runs pay it, by Basic and DA alone, not by the wages of the Labour Codes, which are at
 * least half of the pay. Basic is 40% of the CTC here, or 45% of the gross pay, which is less where the bonus comes out of it.
 */
test('the statutory bonus goes by Basic and DA, and takes nothing out of the CTC above its limit', function (float $ctc, bool $isInside, ?float $bonus, bool $isOfTheGross = false): void {
    $components = SalaryStructureDefinition::presets()['standard']['components'];
    $with = ['components' => SalaryStructureDefinition::components($isOfTheGross
        ? array_map(fn (array $component): array => $component['name'] === 'Basic' ? [...$component, 'calculation' => 'percent_of_gross', 'value' => 45] : $component, $components)
        : $components)];
    $breakup = breakupOf($ctc, with: $with, statutory: ['bonus' => ['on' => true, 'in_ctc' => $isInside]]);

    expect($breakup->row('bonus')['monthly'] ?? null)->toBe($bonus)
        ->and($breakup->fixed()['monthly'])->toEqualWithDelta($ctc / 12, 1);

    if ($bonus === null) {
        expect($breakup->gross())->toBe(breakupOf($ctc, with: $with)->gross());
    }
})->with([
    'a twelfth of a Basic of 4,800' => [144000, true, 400.0],
    'a Basic of 21,000, with wages of 25,000 under the Codes' => [630000, true, 583.0],
    'the same with the bonus over the CTC' => [630000, false, 583.0],
    'a Basic of 21,010' => [630300, true, null],
    'the same over the CTC' => [630300, false, null],
    'far above it' => [1200000, true, null],
    'within the limit only with the bonus inside' => [597000, true, 583.0, true],
    'above it with the bonus over the CTC' => [597000, false, null, true],
]);

test('a bonus that is left out for the person takes nothing out of the CTC', function (): void {
    $breakup = breakupOf(360000, with: ['leftOut' => ['bonus']], statutory: ['bonus' => ['on' => true, 'in_ctc' => true]]);

    expect($breakup->row('bonus'))->toBeNull()
        ->and($breakup->gross())->toBe(breakupOf(360000)->gross());
});

test('ESI and the welfare fund are always part of the CTC, the company\'s share and the employee\'s', function (): void {
    $over = array_fill_keys(['esi', 'lwf'], ['in_ctc' => false]);
    $breakup = breakupOf(216000, with: ['state' => 'MH'], statutory: $over);
    $groups = array_column($breakup->rows, 'group', 'key');

    expect(array_intersect_key($groups, array_flip(['pf_employer', 'pf_charges', 'esi_employer', 'lwf_employer'])))->toBe(['pf_employer' => 'company', 'pf_charges' => 'company', 'esi_employer' => 'company', 'lwf_employer' => 'company'])
        ->and(array_intersect_key($groups, array_flip(['pf_employee', 'esi_employee', 'pt', 'lwf_employee'])))->each->toBe('deduction')
        ->and(array_keys($groups, 'over_ctc', true))->toBe(['gratuity'])
        ->and($breakup->fixed()['monthly'])->toEqualWithDelta(18000, 1);
});

/**
 * Offers released before the owner put the charges into the CTC (2026-12-20) keep the breakup they were released with.
 */
test('the candidate reads the PF charges as part of the CTC, and not at all where an older offer has them over it', function (): void {
    $breakup = breakupOf(1200000);
    $older = SalaryBreakup::fromArray([...$breakup->toArray(), 'rows' => array_map(fn (array $row): array => $row['key'] === 'pf_charges' ? [...$row, 'group' => SalaryBreakup::OVER_CTC] : $row, $breakup->rows)]);
    $labels = fn (SalaryBreakup $breakup, bool $forCandidate): array => array_column(SalaryBreakupLines::of($breakup, $forCandidate), 'label');

    expect(array_slice($labels($breakup, true), array_search('Paid by the company, part of the CTC', $labels($breakup, true), true), 4))
        ->toBe(['Paid by the company, part of the CTC', 'PF, company\'s share', 'PF administration and insurance', 'CTC'])
        ->and($labels($older, true))->not->toContain('PF administration and insurance')
        ->and($labels($older, false))->toContain('PF administration and insurance');
});

test('what the company pays into the welfare fund is set aside monthly out of the CTC', function (string $state, float $monthly, float $yearly, ?string $note): void {
    $breakup = breakupOf(1200000, with: ['state' => $state]);

    expect($breakup->row('lwf_employer'))->toMatchArray(['monthly' => $monthly, 'yearly' => $yearly, 'note' => $note])
        ->and($breakup->fixed()['monthly'])->toBe(100000.0)
        ->and($breakup->gross()['monthly'])->toBe(96750.0 - $monthly);
})->with([
    // Rounded up to a rupee a month, so that twelve months cover what is paid.
    'twice a year' => ['MH', 13, 156, 'Set aside monthly: ₹75 in June and December'],
    'once a year' => ['KA', 9, 108, 'Set aside monthly: ₹100 in December'],
    'less than a rupee a month' => ['TG', 1, 12, 'Set aside monthly: ₹5 in December'],
    'a share of the pay, every month' => ['HR', 70, 840, null],
]);

/**
 * Worked out by hand from the Income-tax Act, 2025 (s.19, s.156, s.202) and the Finance Act, 2026 (surcharge, cess): the
 * salary less 75,000 is the income; 60,000 of tax is forgiven up to 12 lakh, and just above a limit no more is paid than
 * the income above it.
 */
test('the income tax of a year follows the new regime', function (float $salary, float $tax): void {
    expect(StatutoryMath::incomeTax($salary, app(StatutoryRules::class)->for(StatutoryRules::INCOME_TAX, null, '2027-01-04')))->toBe($tax);
})->with([
    'nothing up to 12.75 lakh' => [1275000, 0.0],
    '10,000 above it: the income above the limit and the cess' => [1285000, 10400.0],
    '13.5 lakh: the slabs come to less than that' => [1350000, 74100.0],
    '20 lakh' => [2000000, 192400.0],
    '50.75 lakh: no surcharge yet' => [5075000, 1123200.0],
    '51.75 lakh: the surcharge, but no more than the income above 50 lakh' => [5175000, 1227200.0],
    '80.75 lakh: 10% surcharge' => [8075000, 2265120.0],
]);

test('the breakup has the income tax beside the deductions, and the take-home with and without it', function (): void {
    $breakup = breakupOf(2400000, with: ['state' => 'MH']);
    $tax = StatutoryMath::incomeTax($breakup->gross()['yearly'], app(StatutoryRules::class)->for(StatutoryRules::INCOME_TAX, null, '2027-01-04'));

    expect($tax)->toBeGreaterThan(0)
        ->and($breakup->incomeTax())->toBe(['monthly' => round($tax / 12), 'yearly' => $tax])
        ->and($breakup->takeHomeAfterTax()['yearly'])->toBe($breakup->takeHome()['yearly'] - $tax)
        ->and(array_column($breakup->rowsOf(SalaryBreakup::DEDUCTION), 'key'))->not->toContain('income_tax');
});

/**
 * Basic and DA make up the pay the other components are taken from; the special allowance takes the rest.
 *
 * @param  array<int, array<string, mixed>>  $components
 * @param  array<string, mixed>  $with
 * @param  array<string, array<string, mixed>>  $statutory
 */
function ownStructure(array $components, float $ctc = 1200000, array $with = [], array $statutory = []): SalaryBreakup
{
    $earning = ['type' => 'earning', 'category' => 'other'];
    $components = SalaryStructureDefinition::components([
        ...array_map(fn (array $component): array => [...$earning, ...$component], $components),
        [...$earning, 'name' => 'Special allowance', 'calculation' => 'balance'],
    ]);

    return breakupOf($ctc, 'fixed_pay', ['components' => $components, ...$with], $statutory);
}

test('the administrator decides what a percentage is taken from', function (array $hra, float $monthly, string $note): void {
    $breakup = ownStructure([
        // Put before the ones it is taken from on purpose: the order of the list does not matter.
        ['name' => 'HRA', 'category' => 'hra', ...$hra],
        ['name' => 'Basic', 'category' => 'basic', 'calculation' => 'percent_of_ctc', 'value' => 30, 'key' => 'basic'],
        ['name' => 'DA', 'category' => 'da', 'calculation' => 'fixed', 'value' => 5000, 'key' => 'da'],
    ], with: ['variable' => 240000], statutory: ['variable' => ['in_ctc' => true]]);

    expect($breakup->row('hra'))->toMatchArray(['monthly' => $monthly, 'note' => $note])
        ->and($breakup->fixed()['yearly'])->toEqual(960000);
})->with([
    'the whole CTC, its variable pay included' => [['calculation' => 'percent_of_ctc', 'value' => 10], 10000, '10% of CTC'],
    'the CTC without its variable pay' => [['calculation' => 'percent_of_fixed_ctc', 'value' => 10], 8000, '10% of fixed CTC'],
    'the gross pay, its variable pay included' => [['calculation' => 'percent_of_gross', 'value' => 10], 10000, '10% of gross pay before the variable pay is taken out'],
    'Basic' => [['calculation' => 'percent_of_basic', 'value' => 40], 12000, '40% of Basic'],
    'other components together' => [['calculation' => 'percent_of_components', 'value' => 40, 'of' => ['basic', 'da']], 14000, '40% of Basic + DA'],
]);

test('an amount left to each offer is missed where it makes up the CTC, and taken by the rest where the CTC is split', function (): void {
    $components = [['name' => 'Food coupons', 'calculation' => 'per_offer']];
    $missing = 'Food coupons is typed on each offer and has no amount yet.';
    $addedUp = fn (array $amounts): SalaryBreakup => breakupOf(0, 'fixed_pay', ['amounts' => $amounts, 'components' => SalaryStructureDefinition::components([
        ['name' => 'Basic', 'type' => 'earning', 'category' => 'basic', 'calculation' => 'fixed', 'value' => 30000],
        ['name' => 'Food coupons', 'type' => 'earning', 'calculation' => 'per_offer'],
    ])]);

    expect($addedUp([])->warnings)->toContain($missing)
        ->and($addedUp(['food_coupons' => 2200.0]))->row('food_coupons')->monthly->toEqual(2200)->warnings->toBe([])
        ->and(ownStructure($components))->row('special_allowance')->monthly->toEqual(100000)->warnings->toBe([])
        ->and(ownStructure($components, with: ['amounts' => ['food_coupons' => 2200.0]]))->row('special_allowance')->monthly->toEqual(97800);
});

test('components that come to more than the CTC are paid in full, and it is said', function (): void {
    $breakup = ownStructure([
        ['name' => 'Basic', 'category' => 'basic', 'calculation' => 'percent_of_ctc', 'value' => 80],
        ['name' => 'HRA', 'category' => 'hra', 'calculation' => 'percent_of_basic', 'value' => 40],
    ]);

    expect($breakup->row('basic')['monthly'])->toEqual(80000)
        ->and($breakup->warnings)->toContain('This comes to ₹1,12,000 a month, ₹12,000 more than the CTC. Raise the CTC, or lower a percentage or an amount in the salary structure.');
});

test('a structure that cannot be worked out is refused', function (array $components, string $message): void {
    expect(fn () => ownStructure($components))->toThrow(DomainException::class, $message);
})->with([
    'two that are taken from each other' => [[['name' => 'A', 'key' => 'a', 'calculation' => 'percent_of_components', 'value' => 10, 'of' => ['b']], ['name' => 'B', 'key' => 'b', 'calculation' => 'percent_of_components', 'value' => 10, 'of' => ['a']]], 'A is worked out from something that is itself worked out from A.'],
    'one that is taken from the rest' => [[['name' => 'A', 'calculation' => 'percent_of_components', 'value' => 10, 'of' => ['new:rest']], ['name' => 'Other', 'key' => 'other', 'calculation' => 'percent_of_components', 'value' => 10, 'of' => ['special_allowance']]], 'choose the components it is a percentage of'],
    'one that is taken from itself' => [[['name' => 'A', 'key' => 'a', 'calculation' => 'percent_of_components', 'value' => 10, 'of' => ['a']]], 'A cannot be a percentage of itself'],
    'one that is more than all of the CTC' => [[['name' => 'A', 'calculation' => 'percent_of_ctc', 'value' => 101]], 'A: a percentage cannot be more than 100.'],
    'nothing chosen to take it from' => [[['name' => 'A', 'calculation' => 'percent_of_components', 'value' => 10]], 'A: choose the components it is a percentage of'],
    'variable pay from the monthly pay' => [[['name' => 'Basic', 'category' => 'basic', 'calculation' => 'percent_of_ctc', 'value' => 50], ['name' => 'Incentive', 'type' => 'variable', 'calculation' => 'percent_of_basic', 'value' => 10]], 'Incentive: variable pay is a percentage of the CTC'],
    'variable pay that is all of the CTC' => [[['name' => 'Incentive', 'type' => 'variable', 'calculation' => 'percent_of_ctc', 'value' => 60], ['name' => 'Bonus', 'type' => 'variable', 'calculation' => 'percent_of_ctc', 'value' => 40]], 'nothing is left for the monthly pay'],
]);

test('a monthly component cannot be a percentage of the one that takes the rest', function (): void {
    expect(fn () => SalaryStructureDefinition::components([
        ['name' => 'HRA', 'type' => 'earning', 'calculation' => 'percent_of_components', 'value' => 10, 'of' => ['new:1']],
        ['name' => 'Special', 'type' => 'earning', 'calculation' => 'balance', 'key' => 'new:1'],
    ]))->toThrow(DomainException::class, 'HRA is worked out from Special, but Special is what is left after it.');
});

test('the income tax leaves the variable pay out and says so', function (): void {
    $breakup = breakupOf(2400000, variable: 400000);

    expect($breakup->gross()['yearly'])->toBe(breakupOf(2400000)->gross()['yearly'])
        ->and($breakup->incomeTax()['yearly'])->toBe(StatutoryMath::incomeTax($breakup->gross()['yearly'], app(StatutoryRules::class)->for(StatutoryRules::INCOME_TAX, null, '2027-01-04')))
        ->and($breakup->row('income_tax')['note'])->toEndWith('without the variable pay');
});

test('a pay below the limit shows no income tax, not a missing one', function (): void {
    expect(breakupOf(600000)->incomeTax())->toBe(['monthly' => 0.0, 'yearly' => 0.0]);
});

test('a client outside India has no income tax and no statutory items', function (): void {
    $breakup = breakupOf(2400000, with: ['inIndia' => false]);

    expect($breakup->incomeTax())->toBeNull()
        ->and($breakup->takeHomeAfterTax())->toBeNull()
        ->and($breakup->statutoryItems())->toBe([]);
});

test('the breakup says which statutory items the pay has and which it is agreed without', function (float $ctc, array $with, array $statutory, array $items): void {
    expect(breakupOf($ctc, with: ['state' => 'MH', ...$with], statutory: $statutory)->statutoryItems())->toEqual($items);
})->with([
    'ESI does not arise above its limit, and nothing is said of a bonus that is not in the pay' => [1200000, [], [], ['pf' => true, 'pt' => true, 'lwf' => true, 'gratuity' => true]],
    'ESI on low pay' => [216000, [], [], ['pf' => true, 'esi' => true, 'pt' => true, 'lwf' => true, 'gratuity' => true]],
    'left out for the person' => [1200000, ['leftOut' => ['pf', 'gratuity']], [], ['pf' => false, 'pt' => true, 'lwf' => true, 'gratuity' => false]],
    'switched off in the structure' => [1200000, [], ['pf' => ['on' => false], 'gratuity' => ['on' => false]], ['pf' => false, 'pt' => true, 'lwf' => true]],
    'a state without the two state items' => [1200000, ['state' => 'RJ'], [], ['pf' => true, 'gratuity' => true]],
    'nothing statutory at all, as for a stipend' => [1200000, [], array_fill_keys(['pf', 'esi', 'pt', 'lwf', 'gratuity', 'bonus'], ['on' => false]), array_fill_keys(['pf', 'esi', 'pt', 'lwf', 'gratuity', 'bonus'], false)],
]);

test('figures that are not confirmed are used, and the person who makes the offer is told', function (): void {
    $breakup = breakupOf(600000, with: ['state' => 'MN']);

    expect($breakup->row('pt')['yearly'])->toEqual(2500)
        ->and($breakup->warnings)->toContain('The professional tax figures for Manipur are not confirmed. An administrator can see why, and correct them, under Statutory Rules.')
        ->and(breakupOf(600000, with: ['state' => 'MH'])->warnings)->toBe([]);
});

test('a state that levies professional tax without rates in HumIQ takes nothing, and it is said', function (): void {
    $breakup = breakupOf(600000, with: ['state' => 'ML']);

    expect($breakup->row('pt'))->toBeNull()
        ->and($breakup->warnings)->toContain('Meghalaya levies professional tax, but its rates are not on record. An administrator can add them under Statutory Rules.');
});

/**
 * Worked out by hand from each state's own schedule.
 */
test('the professional tax of a state follows its schedule', function (string $state, float $gross, float $year): void {
    $rule = app(StatutoryRules::class)->for(StatutoryItem::ProfessionalTax, $state, '2027-01-04');

    expect(round(array_sum(StatutoryMath::professionalTax($gross, $rule, woman: false)), 2))->toEqualWithDelta($year, 0.05);
})->with([
    'Manipur, the bands of HumIQ: above 1.25 lakh a year' => ['MN', 15000, 2500],
    'Manipur, the bands of HumIQ: up to 1 lakh a year' => ['MN', 8000, 2000],
    'Manipur, the bands of HumIQ: up to 50,000 a year' => ['MN', 4000, 0],
    'Kerala: 1,00,000 to 1,24,999 in half a year' => ['KL', 20000, 2000],
    'Kerala: above 1,25,000 in half a year' => ['KL', 21000, 2500],
    'Karnataka: 300 in February' => ['KA', 25000, 2500],
    'Karnataka: below 25,000' => ['KA', 24999, 0],
    'Punjab: above the income that is free of income tax' => ['PB', 40000, 2400],
    'Punjab: below it' => ['PB', 39000, 0],
]);

/**
 * @param  array<string, mixed>  $rest
 * @param  array<int, array<string, mixed>>  $more
 * @return array<int, array<string, mixed>>
 */
function restOfTheCtcAs(array $rest, array $more = []): array
{
    return SalaryStructureDefinition::components([
        ['name' => 'Basic', 'type' => 'earning', 'category' => 'basic', 'calculation' => 'percent_of_ctc', 'value' => 50],
        ...$more,
        ['name' => 'Other allowance', 'type' => 'earning', ...$rest],
    ]);
}

test('something has to take the rest of the CTC, the balance or a formula, and it has to be part of the CTC', function (): void {
    expect(restOfTheCtcAs(['calculation' => 'formula', 'formula' => 'max(0, gross_monthly - basic)']))->toHaveCount(2)
        ->and(fn () => restOfTheCtcAs(['calculation' => 'percent_of_ctc', 'value' => 40]))->toThrow(DomainException::class, SalaryStructureDefinition::ONE_TAKES_THE_REST)
        ->and(fn () => restOfTheCtcAs(['calculation' => 'balance', 'not_for' => ['ctc']]))->toThrow(DomainException::class, 'Other allowance is paid on top of the CTC, so it cannot take the rest of it.');
});

test('a formula that leaves some of the CTC is said, never made up for', function (): void {
    $breakup = breakupOf(1200000, 'fixed_pay', ['components' => restOfTheCtcAs(['calculation' => 'formula', 'formula' => 'min(20000, ctc_monthly - basic)'])]);

    expect($breakup->gross()['monthly'])->toEqual(70000)
        ->and($breakup->warnings)->toContain('This comes to ₹70,000 a month, ₹30,000 less than the CTC. Let one component take the rest of the CTC in the salary structure.');
});

test('what is paid on top of the CTC is in the gross pay and the take-home, not in the CTC', function (): void {
    $breakup = breakupOf(1200000, 'fixed_pay', ['components' => restOfTheCtcAs(['calculation' => 'balance'], [['name' => 'Shift allowance', 'type' => 'earning', 'calculation' => 'fixed', 'value' => 2500, 'not_for' => ['ctc']]])]);

    expect($breakup->fixed()['monthly'])->toEqual(100000)
        ->and($breakup->gross()['monthly'])->toEqual(102500)
        ->and($breakup->takeHome()['monthly'])->toEqual(102500)
        ->and($breakup->warnings)->toBe([])
        ->and(collect(SalaryBreakupLines::of($breakup, forCandidate: true))->firstWhere('label', 'Shift allowance')['note'])->toBe('Paid on top of the CTC');
});

test('a reimbursement is paid, but no wages: ESI and professional tax do not count it', function (): void {
    $with = fn (string $type): SalaryBreakup => breakupOf(588000, with: ['state' => 'MH', 'components' => SalaryStructureDefinition::components([
        ['name' => 'Basic', 'type' => 'earning', 'category' => 'basic', 'calculation' => 'percent_of_ctc', 'value' => 20],
        ['name' => 'Travel', 'type' => $type, 'calculation' => 'fixed', 'value' => 6000],
        ['name' => 'Special allowance', 'type' => 'earning', 'calculation' => 'balance'],
    ])]);

    // Half of the pay counts as wages: with the 6,000 that is above the limit of ESI, without them it is not.
    expect($with('reimbursement')->row('esi_employee'))->not->toBeNull()
        ->and($with('reimbursement')->taxedWages)->toEqual($with('reimbursement')->gross()['monthly'] - 6000)
        ->and($with('earning')->row('esi_employee'))->toBeNull();
});

test('a figure typed for the formulas is kept with the breakup, but in no table and no sum', function (): void {
    $breakup = breakupOf(1200000, 'fixed_pay', ['amounts' => ['km' => 300.0], 'components' => restOfTheCtcAs(['calculation' => 'balance'], [
        ['name' => 'Km', 'type' => 'input'],
        ['name' => 'Travel', 'type' => 'reimbursement', 'calculation' => 'formula', 'formula' => 'km * 10'],
    ])]);

    expect($breakup->row('km'))->toMatchArray(['group' => SalaryBreakup::FIGURE, 'monthly' => 300])
        ->and($breakup->row('travel')['monthly'])->toEqual(3000)
        ->and($breakup->fixed()['yearly'])->toEqual(1200000)
        ->and(array_column(SalaryBreakupLines::of($breakup), 'label'))->toContain('Travel')->not->toContain('Km');
});

test('a bonus paid every month is taken off the bonus of the year', function (): void {
    $bonus = fn (float $paid, ?float $percent = null): ?float => breakupOf(300000, with: ['components' => restOfTheCtcAs(['calculation' => 'balance'], [['name' => 'Monthly bonus', 'type' => 'earning', 'category' => 'bonus', 'calculation' => 'fixed', 'value' => $paid]])], statutory: ['bonus' => ['on' => true, 'percent' => $percent]])->row('bonus')['monthly'] ?? null;

    // A twelfth of 7,000 a month, the most the bonus is counted on.
    expect($bonus(0))->toEqual(583)
        ->and($bonus(500))->toEqual(83)
        ->and($bonus(600))->toBeNull()
        ->and($bonus(0, 20))->toEqual(1400);
});
