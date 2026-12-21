<?php

use App\Enums\StatutoryItem;
use App\Filament\Pages\StatutoryRulesPage;
use App\Models\Employee;
use App\Models\StatutoryRuleChange;
use App\Models\User;
use App\Services\Salary\StatutoryMath;
use App\Services\Salary\StatutoryRules;
use App\Services\Salary\StatutoryRuleText;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    $this->actingAs(User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('chro'));
});

test('only an administrator of a client in India opens the statutory rules', function (): void {
    $this->get(StatutoryRulesPage::getUrl())->assertOk()->assertSee('Maharashtra');

    $this->actingAs(User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('manager'));
    $this->get(StatutoryRulesPage::getUrl())->assertForbidden();
});

test('a client in another country has no statutory rules page', function (): void {
    $this->tenant->update(['country' => 'AE', 'currency' => 'AED']);

    expect(StatutoryRulesPage::canAccess())->toBeFalse();
});

test('states that do not levy a tax are shown only on request', function (): void {
    Livewire::test(StatutoryRulesPage::class)
        ->assertDontSee('Not levied in this state.')
        ->filterTable('not_levied', true)
        ->assertSee('Not levied in this state.');
});

test('the list can be narrowed to a rule and a state', function (): void {
    Livewire::test(StatutoryRulesPage::class)
        ->filterTable('item', 'pt')
        ->filterTable('state', 'MH')
        ->assertSee('Women pay nothing up to');
});

test('each figure says how it was checked, and the ones that are not settled can be listed', function (): void {
    Livewire::test(StatutoryRulesPage::class)
        ->assertSee('No legal adviser has confirmed them')
        ->assertSee('Official text')
        ->filterTable('checked', 'open')
        ->assertSee(['Punjab', 'Not confirmed', 'A bill of July 2025'])
        ->assertDontSee('Maharashtra Labour Welfare Fund Act');
});

test('every shipped rule reads as a sentence', function (): void {
    $rules = app(StatutoryRules::class);

    foreach (config('statutory_rules.rules') as $rule) {
        expect(StatutoryRuleText::of($rules->for($rule['code'], $rule['state'], $rule['from'])))->toEndWith('.');
    }
});

test('a new rate applies from its date, and the rule before it until then', function (): void {
    $from = now()->addMonths(2)->startOfMonth()->toDateString();

    Livewire::test(StatutoryRulesPage::class)
        ->callAction(TestAction::make('change')->table('pf'), data: ['effective_from' => $from, 'employee_rate' => 10, 'change_source' => 'G.S.R. 1(E)'])
        ->assertHasNoFormErrors()
        ->assertNotified('Change recorded')
        ->filterTable('item', 'pf')
        ->assertSee('Recorded by you, not yet in force');

    $rules = app(StatutoryRules::class);

    expect($rules->for('pf', null, $from)->number('employee_rate'))->toBe(0.1)
        ->and($rules->for('pf', null, $from)->number('wage_ceiling'))->toBe($rules->for('pf')->number('wage_ceiling'))
        ->and($rules->for('pf')->number('employee_rate'))->toBe(0.12);
});

test('the slabs of a state can be changed', function (): void {
    Livewire::test(StatutoryRulesPage::class)
        ->callAction(TestAction::make('change')->table('pt-MH'), data: [
            'effective_from' => '2027-04-01',
            'slabs' => [['up_to' => 20000, 'amount' => 0], ['up_to' => null, 'amount' => 250]],
            'february_amount' => null,
            'change_source' => 'Finance Act 2027',
        ])
        ->assertHasNoFormErrors();

    expect(StatutoryRuleChange::query()->sole()->parameters['slabs'])->toEqual([[20000, 0], [null, 250]]);
});

test('a Finance Act that changes the slabs of the income tax is recorded from its date', function (): void {
    Livewire::test(StatutoryRulesPage::class)
        ->callAction(TestAction::make('change')->table('income_tax'), data: [
            'effective_from' => '2027-04-01',
            'slabs' => [['up_to' => 500000, 'amount' => 0], ['up_to' => null, 'amount' => 12.5]],
            'change_source' => 'Finance Act, 2027',
        ])
        ->assertHasNoFormErrors();

    $rules = app(StatutoryRules::class);
    $changed = $rules->for(StatutoryRules::INCOME_TAX, null, '2027-04-01')->parameters;

    expect($changed['slabs'])->toEqual([[500000, 0], [null, 0.125]])
        ->and($changed)->toMatchArray(array_diff_key($rules->for(StatutoryRules::INCOME_TAX, null, '2027-03-31')->parameters, ['slabs' => true]));
});

test('a state can start or stop levying a tax', function (): void {
    Livewire::test(StatutoryRulesPage::class)
        ->callAction(TestAction::make('change')->table('pt-MH'), data: ['effective_from' => '2027-04-01', 'levied' => false, 'change_source' => 'Repealed'])
        ->assertHasNoFormErrors();

    expect(app(StatutoryRules::class)->levies(StatutoryItem::ProfessionalTax, 'MH', '2027-04-01'))->toBeFalse()
        ->and(app(StatutoryRules::class)->levies(StatutoryItem::ProfessionalTax, 'MH', '2027-03-31'))->toBeTrue();
});

test('slabs that leave an income out are refused', function (): void {
    Livewire::test(StatutoryRulesPage::class)
        ->callAction(TestAction::make('change')->table('pt-MH'), data: ['effective_from' => '2027-04-01', 'slabs' => [['up_to' => 20000, 'amount' => 0]], 'change_source' => 'Typed wrongly'])
        ->assertNotified('Not recorded');

    expect(StatutoryRuleChange::query()->count())->toBe(0);
});

test('a change dated before the rule in force is refused, because it would never apply', function (): void {
    Livewire::test(StatutoryRulesPage::class)
        ->callAction(TestAction::make('change')->table('pt-MH'), data: ['effective_from' => '2001-04-01', 'levied' => false, 'change_source' => 'Wrong year'])
        ->assertNotified('Not recorded');

    expect(StatutoryRuleChange::query()->count())->toBe(0);
});

test('a change recorded by mistake can be taken back', function (): void {
    $change = StatutoryRuleChange::factory()->create();

    Livewire::test(StatutoryRulesPage::class)
        ->callAction(TestAction::make('takeBack')->table('pt-MH'))
        ->assertNotified('Change taken back');

    expect(StatutoryRuleChange::query()->whereKey($change->id)->exists())->toBeFalse();
});

test('a welfare fund by bands of pay can be recorded, for a pay from an amount on', function (): void {
    Livewire::test(StatutoryRulesPage::class)
        ->callAction(TestAction::make('change')->table('lwf-MH'), data: [
            'effective_from' => '2027-04-01',
            'levied' => true,
            'months' => [6, 12],
            'by' => 'bands',
            'bands' => [['up_to' => 3000, 'employee' => 6, 'employer' => 18], ['up_to' => null, 'employee' => 12, 'employer' => 36]],
            'wage_floor' => 1000,
            'change_source' => 'G.R. 1',
        ])
        ->assertHasNoFormErrors()
        ->assertNotified('Change recorded');

    $rule = app(StatutoryRules::class)->for('lwf', 'MH', '2027-04-01');
    $yearly = fn (float $wages, string $of): float => array_sum(array_column(StatutoryMath::labourWelfareFund($wages, $rule), $of));

    expect($rule->parameters)->toMatchArray(['slabs' => [[3000, 6, 18], [null, 12, 36]], 'wage_floor' => 1000])->not->toHaveKeys(['employee_amount', 'employer_amount'])
        ->and([$yearly(500, 'employee'), $yearly(3000, 'employee'), $yearly(20000, 'employer')])->toEqual([0, 12, 72]);
});

test('an age from which a state takes no professional tax can be recorded', function (): void {
    Livewire::test(StatutoryRulesPage::class)
        ->callAction(TestAction::make('change')->table('pt-MH'), data: ['effective_from' => '2027-04-01', 'exempt_above_age' => 65, 'exempt_max_annual_income' => 400000, 'change_source' => 'Act 1'])
        ->assertHasNoFormErrors();

    expect(app(StatutoryRules::class)->for('pt', 'MH', '2027-04-01')->parameters)->toMatchArray(['exempt_above_age' => 65, 'exempt_max_annual_income' => 400000]);
});

test('a rate nobody touched keeps its exact value when another one is changed', function (): void {
    $before = app(StatutoryRules::class)->for('bonus')->number('minimum_rate');

    Livewire::test(StatutoryRulesPage::class)
        ->callAction(TestAction::make('change')->table('bonus'), data: ['effective_from' => '2027-04-01', 'calculation_ceiling' => 10000, 'change_source' => 'S.O. 1'])
        ->assertHasNoFormErrors();

    expect(app(StatutoryRules::class)->for('bonus', null, '2027-04-01'))
        ->number('minimum_rate')->toBe($before)
        ->number('calculation_ceiling')->toEqual(10000);
});
