<?php

use App\Enums\CandidateStage;
use App\Enums\EmploymentType;
use App\Models\CandidateApplication;
use App\Models\Designation;
use App\Models\Location;
use App\Models\SalaryStructure;
use App\Services\Salary\OfferSalary;
use App\Services\Salary\SalaryBreakup;
use App\Services\Salary\SalaryCalculator;
use App\Services\Salary\SalaryStructureDefinition;
use App\Services\Salary\SalaryTerms;

/**
 * @param  array<int, array<string, mixed>>  $more
 * @return array<int, array<string, mixed>>
 */
function componentsWithFormula(string $formula, array $more = [], string $type = 'earning'): array
{
    $earning = ['type' => 'earning', 'category' => 'other'];

    return SalaryStructureDefinition::components([
        [...$earning, 'name' => 'Basic', 'category' => 'basic', 'calculation' => 'percent_of_ctc', 'value' => 50],
        ['name' => 'By formula', 'type' => $type, 'category' => 'other', 'calculation' => 'formula', 'formula' => $formula],
        ...array_map(fn (array $component): array => [...$earning, ...$component], $more),
        [...$earning, 'name' => 'Special allowance', 'calculation' => 'balance'],
    ]);
}

/**
 * @param  array<string, mixed>  $with
 */
function salaryByFormula(string $formula, array $with = [], string $type = 'earning'): SalaryBreakup
{
    return app(SalaryCalculator::class)->breakup(new SalaryTerms(...[
        'ctc' => 1200000,
        'variable' => 0,
        'components' => componentsWithFormula($formula, type: $type),
        'statutory' => SalaryStructureDefinition::statutory([]),
        'state' => null,
        'on' => '2027-01-04',
        ...$with,
    ]));
}

test('a component can be worked out by a formula', function (string $formula, float $monthly): void {
    $breakup = salaryByFormula($formula);

    expect($breakup->row('by_formula')['monthly'] ?? 0)->toEqual($monthly)
        ->and($breakup->fixed()['yearly'])->toEqual(1200000);
})->with([
    'another component, with a cap' => ['min(basic * 0.5, 20000)', 20000],
    'the CTC of a month' => ['ctc_monthly * 10 / 100', 10000],
    'the CTC of a year' => ['ctc_annual / 100', 12000],
    'bands of the CTC' => ['slab(ctc_monthly, 50000, 1000, 100000, 2500, 5000)', 2500],
    'the gross pay' => ['min(basic * 0.50, gross_monthly - basic)', 25000],
    'a whole rupee' => ['basic / 3', 16667],
    'never below zero' => ['basic - 60000', 0],
]);

test('a formula reads what the position is', function (): void {
    $pune = Location::factory()->create(['code' => 'PNQ', 'city' => 'Pune', 'state' => 'Maharashtra', 'country' => 'India']);
    $manager = Designation::factory()->create(['code' => 'SM']);
    $application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::Selected]);
    $application->requisition->update(['employment_type' => EmploymentType::Contract]);
    $structure = fn (string $formula): SalaryStructure => SalaryStructure::factory()->create(['components' => componentsWithFormula($formula), 'statutory' => []]);
    $paid = fn (string $formula): ?float => app(OfferSalary::class)->workOut(['offered_ctc' => 1200000, 'salary_structure_id' => $structure($formula)->id, 'designation_id' => $manager->id, 'location_id' => $pune->id], $application)->row('by_formula')['monthly'] ?? null;

    expect($paid('if(work_city == "Mumbai", 3000, 1500)'))->toEqual(1500)
        ->and($paid('if(work_state == "MH", 200, 100)'))->toEqual(200)
        ->and($paid('lookup(designation, "SE", 2500, "SM", 5000, 10)'))->toEqual(5000)
        ->and($paid('if(location == "PNQ" && employment_type == "contract", 700, 10)'))->toEqual(700)
        ->and($paid("lookup(department, \"{$application->requisition->department->code}\", 900, 10)"))->toEqual(900);
});

test('variable pay can be a formula for the amount of a year', function (): void {
    $components = componentsWithFormula('if(ctc_annual >= 1000000, ctc_annual * 10 / 100, 0)', type: 'variable');
    $structure = SalaryStructure::factory()->default()->create(['components' => $components]);
    $application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::Selected]);

    $settled = app(OfferSalary::class)->settle(['offered_ctc' => 1200000], $application);

    expect($settled['variable_salary'])->toEqual(120000)
        // Outside the CTC: all of it is paid every month.
        ->and($settled['fixed_salary'])->toEqual(1200000)
        ->and($structure->refresh()->components[1])->toMatchArray(['key' => 'by_formula', 'calculation' => 'formula', 'value' => null]);
});

test('a formula that cannot be worked out is refused when the structure is saved', function (string $formula, string $message, array $more = [], string $type = 'earning'): void {
    expect(fn () => componentsWithFormula($formula, $more, $type))->toThrow(DomainException::class, $message);
})->with([
    'nothing typed' => [' ', 'By formula: enter the formula.'],
    'a percent sign' => ['basic * 40%', 'not percent'],
    'an unknown name' => ['basic + scale', 'there is no "scale" a formula can use'],
    'what only HumIQ knows' => ['basic + grade_rank', 'cannot use "grade_rank", the rank of the grade, which HumIQ does not tell. Use grade instead.'],
    'itself' => ['by_formula + 1', 'itself worked out from By formula'],
    'what is left after it' => ['special_allowance * 2', 'is worked out from Special allowance, but Special allowance is what is left after it'],
    'round in a circle' => ['food * 2', 'itself worked out from By formula', [['name' => 'Food', 'calculation' => 'formula', 'formula' => 'by_formula / 2']]],
    'monthly pay in the variable pay' => ['basic * 2', 'cannot use "basic"', [], 'variable'],
    'too long' => [str_repeat('1 + ', 510).'1', 'up to 2000 characters'],
]);

test('a formula that fails for one person says which component and why', function (): void {
    expect(fn () => salaryByFormula('lookup(designation, "SM", 5000)', ['position' => ['designation' => 'SE']]))
        ->toThrow(DomainException::class, 'By formula: lookup() has no entry for "SE"');
});

test('no component gets a name that means something else in a formula', function (): void {
    $components = componentsWithFormula('location_2 + c_13th_month + min_2', [
        ['name' => 'Location', 'calculation' => 'fixed', 'value' => 1000],
        ['name' => '13th month', 'calculation' => 'fixed', 'value' => 2000],
        ['name' => 'Min', 'calculation' => 'fixed', 'value' => 3000],
    ]);

    expect(array_column($components, 'key'))->toBe(['basic', 'by_formula', 'location_2', 'c_13th_month', 'min_2', 'special_allowance']);
});
