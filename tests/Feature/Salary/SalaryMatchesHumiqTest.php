<?php

use App\Enums\StatutoryItem;
use App\Services\Salary\ComponentFormulas;
use App\Services\Salary\SalaryCalculator;
use App\Services\Salary\SalaryStructureDefinition;
use App\Services\Salary\SalaryTerms;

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
            ['pf' => ['basis' => ($choice['pf_actual'] ?? false) ? 'actual' : 'ceiling', 'in_ctc' => $choice['pf_in_ctc'] ?? true]],
            ['bonus' => ['on' => $choice['bonus_in_ctc'] ?? false, 'in_ctc' => $choice['bonus_in_ctc'] ?? false]],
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
        ]));
        $monthly = array_column($breakup->rows, 'monthly', 'key');
        $humiq = $case['humiq'];

        $ours = [
            ...array_map(fn (string $key): float => $monthly[$key] ?? 0.0, array_combine(array_keys($humiq['components']), array_keys($humiq['components']))),
            'gross' => $breakup->gross()['monthly'],
            ...array_map(fn (string $key): float => $monthly[$key] ?? 0.0, array_combine($shares = ['pf_employer', 'pf_charges', 'pf_employee', 'esi_employer', 'esi_employee', 'gratuity', 'lwf_employer', ...(isset($humiq['bonus']) ? ['bonus'] : [])], $shares)),
            'too_much' => array_any($breakup->warnings, fn (string $warning): bool => str_contains($warning, 'more than the CTC')),
        ];

        // HumIQ is not told that the variable pay is part of the CTC, so only RMS misses it when the rest takes all of it.
        if (in_array('variable', humiqSalaries()['structures'][$name]['inside'], true)) {
            unset($ours['too_much']);
        }

        $theirs = [...$humiq['components'], ...array_intersect_key($humiq, $ours)];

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
    $ours = array_map(fn (array $component): string => ComponentFormulas::for($component, $parts, $statutory) ?? 'typed for each employee', $parts);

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
