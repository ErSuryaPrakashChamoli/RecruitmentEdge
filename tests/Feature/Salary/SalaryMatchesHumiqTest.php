<?php

use App\Enums\StatutoryItem;
use App\Services\Salary\ComponentFormulas;
use App\Services\Salary\SalaryCalculator;
use App\Services\Salary\SalaryStructureDefinition;
use App\Services\Salary\SalaryTerms;
use App\Services\Salary\StatutoryMath;
use App\Services\Salary\StatutoryRule;
use App\Services\Salary\StatutoryRules;

/**
 * Owner, 2026-12-20: the salary on an offer is the one HumIQ pays. The figures in the fixture were worked out by HumIQ's own
 * builder and calculator for the same structures, CTCs and choices. Never change them by hand to make this pass.
 *
 * HUMIQ_SALARIES=/path/to/file.json checks another set of the same shape.
 *
 * @return array{structures: array<string, array<string, mixed>>, cases: array<int, array<string, mixed>>}
 */
function humiqSalaries(): array
{
    return once(fn (): array => json_decode(file_get_contents(getenv('HUMIQ_SALARIES') ?: __DIR__.'/../../Fixtures/humiq/salary-breakups.json'), true, flags: JSON_THROW_ON_ERROR));
}

/**
 * @param  array{components: array<int, array<string, mixed>>, inside: array<int, string>}  $structure
 * @return array{components: array<int, array<string, mixed>>, statutory: array<string, array<string, mixed>>}
 */
function asInRms(array $structure, array $choice = []): array
{
    $given = ['pf' => $choice['pf'] ?? true, 'esi' => $choice['esi'] ?? true, 'gratuity' => $choice['gratuity'] ?? true, 'lwf' => true];

    return [
        'components' => SalaryStructureDefinition::components($structure['components']),
        'statutory' => SalaryStructureDefinition::statutory(array_replace_recursive(
            array_map(fn (bool $on): array => ['on' => $on], $given),
            array_map(fn (string $part): array => ['in_ctc' => in_array($part, $structure['inside'], true)], ['gratuity' => 'gratuity', 'variable' => 'variable']),
            ['pf' => ['basis' => ($choice['pf_actual'] ?? false) ? 'actual' : 'ceiling', 'in_ctc' => $choice['pf_in_ctc'] ?? true, 'charges_in_ctc' => $choice['pf_charges_in_ctc'] ?? true]],
            ['bonus' => ['on' => $choice['bonus_in_ctc'] ?? false, 'in_ctc' => $choice['bonus_in_ctc'] ?? false, 'percent' => $choice['bonus_percent'] ?? null], 'pt' => ['on' => true]],
        )),
    ];
}

dataset('structures of both systems', fn (): array => array_combine(array_keys(humiqSalaries()['structures']), array_map(fn (string $name): array => [$name], array_keys(humiqSalaries()['structures']))));

test('every salary comes to what HumIQ works out', function (string $name): void {
    $different = [];

    foreach (humiqSalaries()['cases'] as $case) {
        if ($case['structure'] !== $name) {
            continue;
        }

        $breakup = app(SalaryCalculator::class)->breakup(new SalaryTerms(...[
            'ctc' => (float) $case['ctc'],
            'variable' => (float) $case['variable'],
            ...asInRms(humiqSalaries()['structures'][$name], $case['choice']),
            'state' => $case['state'],
            'on' => '2027-01-04',
            'amounts' => array_map(floatval(...), $case['amounts']),
            'withDisability' => $case['choice']['disability'] ?? false,
            'woman' => $case['choice']['woman'] ?? false,
            'aboveExemptAge' => $case['choice']['above_exempt_age'] ?? false,
            'position' => $case['position'] ?? [],
        ]));
        $monthly = array_column($breakup->rows, 'monthly', 'key');
        $yearly = array_column($breakup->rows, 'yearly', 'key');
        $humiq = $case['humiq'];

        $ours = [
            ...array_map(fn (string $key): float => $monthly[$key] ?? 0.0, array_combine(array_keys($humiq['components']), array_keys($humiq['components']))),
            'gross' => $breakup->gross()['monthly'],
            ...array_map(fn (string $key): float => $monthly[$key] ?? 0.0, array_combine($shares = ['pf_employer', 'pf_charges', 'pf_employee', 'esi_employer', 'esi_employee', 'gratuity', 'lwf_employer', ...(isset($humiq['bonus']) ? ['bonus'] : [])], $shares)),
            'too_much' => array_any($breakup->warnings, fn (string $warning): bool => str_contains($warning, 'more than the CTC')),
            'too_little' => array_any($breakup->warnings, fn (string $warning): bool => str_contains($warning, 'less than the CTC')),
            'pt_year' => $yearly['pt'] ?? 0.0,
            'lwf_employee_year' => $yearly['lwf_employee'] ?? 0.0,
            'taxed' => $yearly['income_tax'],
        ];

        // HumIQ is not told that the variable pay is part of the CTC, so only RMS misses it when the rest takes all of it.
        if (in_array('variable', humiqSalaries()['structures'][$name]['inside'], true)) {
            unset($ours['too_much'], $ours['too_little']);
        }

        $humiq['taxed'] = isset($humiq['taxable']) ? StatutoryMath::incomeTax($humiq['taxable'] * 12, app(StatutoryRules::class)->for(StatutoryRules::INCOME_TAX, null, '2027-01-04')) : null;
        $theirs = [...$humiq['components'], ...array_filter(array_intersect_key($humiq, $ours), fn (mixed $figure): bool => $figure !== null)];
        // The first cases were worked out without these.
        $ours = array_intersect_key($ours, $theirs);

        if ($ours != $theirs) {
            $different[] = ['ctc' => $case['ctc'], 'state' => $case['state'], 'choice' => $case['choice'], 'ours' => array_diff_assoc($ours, $theirs), 'humiq' => array_diff_assoc($theirs, $ours)];
        }
    }

    expect($different)->toBe([]);
})->with('structures of both systems');

test('every component runs the formula HumIQ\'s builder writes for it', function (string $name): void {
    $structure = humiqSalaries()['structures'][$name];
    ['components' => $components, 'statutory' => $statutory] = asInRms($structure);
    // In the order they are worked out, as the calculator hands them over.
    $parts = array_replace(array_fill_keys(array_keys($structure['humiq']), []), array_column($components, null, 'key'));
    $ours = array_map(fn (array $component): string => ComponentFormulas::for($component, $parts, $statutory) ?? 'typed for each employee', array_intersect_key($parts, $structure['humiq']));

    expect($ours)->toEqual($structure['humiq']);
})->with('structures of both systems');

/**
 * Owner, 2026-12-21: the company's PF, gratuity, the statutory bonus and the variable pay are a choice; ESI and the welfare
 * fund are always part of the CTC. Until somebody chooses, PF is in it and the others are not, as in HumIQ.
 */
test('the company\'s PF, gratuity, the bonus and the variable pay can be put in the CTC or over it, nothing else', function (?bool $inCtc, array $inside, bool $variable): void {
    $statutory = SalaryStructureDefinition::statutory(array_fill_keys([...array_column(StatutoryItem::cases(), 'value'), 'variable'], ['on' => true, ...($inCtc !== null ? ['in_ctc' => $inCtc] : [])]));

    expect(array_keys(array_filter($statutory, fn (array $setting): bool => array_key_exists('in_ctc', $setting))))->toEqualCanonicalizing(['pf', 'gratuity', 'bonus', 'variable'])
        ->and(array_values(array_map(fn (StatutoryItem $item): string => $item->value, array_filter(StatutoryItem::cases(), fn (StatutoryItem $item): bool => $item->isInsideCtc($statutory[$item->value])))))->toEqualCanonicalizing($inside)
        ->and(SalaryStructureDefinition::variableIsInsideCtc($statutory))->toBe($variable);
})->with([
    'chosen in' => [true, ['pf', 'esi', 'gratuity', 'bonus', 'pt', 'lwf'], true],
    'chosen over' => [false, ['esi', 'pt', 'lwf'], false],
    'not chosen' => [null, ['pf', 'esi', 'pt', 'lwf'], false],
]);

/**
 * @return array<string, array{pt?: array<int, array<int, mixed>>, lwf?: array<int, array<int, mixed>>}>
 */
function humiqStateLevies(): array
{
    return once(fn (): array => json_decode(file_get_contents(__DIR__.'/../../Fixtures/humiq/state-levies.json'), true, flags: JSON_THROW_ON_ERROR)['states']);
}

/**
 * Meghalaya has no rates in HumIQ either; an administrator can enter them in both.
 */
test('every state takes the professional tax and the welfare fund HumIQ takes, in the same months', function (string $state): void {
    $rules = app(StatutoryRules::class);
    $rule = fn (StatutoryItem $item): ?StatutoryRule => $rules->levies($item, $state, '2027-01-04') ? $rules->for($item, $state, '2027-01-04') : null;
    [$tax, $fund] = [$rule(StatutoryItem::ProfessionalTax), $rule(StatutoryItem::LabourWelfareFund)];
    $humiq = humiqStateLevies()[$state];

    expect($tax !== null)->toBe(isset($humiq['pt']))
        ->and($fund !== null)->toBe(isset($humiq['lwf']));

    foreach ($humiq['pt'] ?? [] as [$wages, $man, $woman, $older]) {
        expect(array_values(StatutoryMath::professionalTax($wages, $tax, woman: false)))->toEqual($man, "{$state}, {$wages}, a man")
            ->and(array_values(StatutoryMath::professionalTax($wages, $tax, woman: true)))->toEqual($woman, "{$state}, {$wages}, a woman")
            ->and(array_values(StatutoryMath::professionalTax($wages, $tax, woman: false, aboveExemptAge: true)))->toEqual($older, "{$state}, {$wages}, an older man");
    }

    foreach ($humiq['lwf'] ?? [] as [$wages, $own, $company]) {
        $months = StatutoryMath::labourWelfareFund($wages, $fund);
        $share = fn (string $of): array => array_map(fn (int $month): float => $months[$month][$of] ?? 0.0, range(1, 12));

        expect($share('employee'))->toEqual($own, "{$state}, {$wages}, own share")
            ->and($share('employer'))->toEqual($company, "{$state}, {$wages}, the company's share");
    }
})->with(fn (): array => array_keys(humiqStateLevies()));
