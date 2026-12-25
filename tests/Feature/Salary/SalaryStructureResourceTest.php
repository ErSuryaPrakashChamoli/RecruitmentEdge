<?php

use App\Enums\EmploymentType;
use App\Enums\PayBasis;
use App\Filament\Resources\SalaryStructures\Pages\CreateSalaryStructure;
use App\Filament\Resources\SalaryStructures\Pages\EditSalaryStructure;
use App\Filament\Resources\SalaryStructures\Pages\ListSalaryStructures;
use App\Filament\Resources\SalaryStructures\SalaryStructureResource;
use App\Filament\Support\AmountInput;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Offer;
use App\Models\SalaryStructure;
use App\Models\User;
use App\Services\Salary\OfferSalary;
use App\Services\Salary\SalaryBreakupLines;
use App\Services\Salary\SalaryStructureDefinition;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('chro');
    $this->actingAs($this->admin);
});

test('only an administrator opens the salary structures', function (): void {
    $this->get(SalaryStructureResource::getUrl('index'))->assertOk();

    $this->actingAs(User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('manager'));
    $this->get(SalaryStructureResource::getUrl('index'))->assertForbidden();
    $this->get(SalaryStructureResource::getUrl('create'))->assertForbidden();
});

test('a structure can be made from a starting point for certain positions', function (): void {
    $sales = Department::factory()->create();

    Livewire::test(CreateSalaryStructure::class)
        ->fillForm(['name' => 'Sales', 'applies_to' => ['department_ids' => [$sales->id]]])
        ->set('data.start_from', 'minimum_basic')
        ->assertSee('25,000')
        ->call('create')
        ->assertHasNoFormErrors();

    $structure = SalaryStructure::query()->sole();

    expect($structure->applies_to)->toBe(['department_ids' => [$sales->id]])
        ->and(array_column($structure->components, 'key'))->toBe(['basic', 'house_rent_allowance', 'special_allowance'])
        ->and($structure->components[0]['minimum'])->toEqual(25000)
        ->and($structure->statutory)
        ->pf->toMatchArray(['on' => true])
        ->gratuity->toMatchArray(['on' => true, 'in_ctc' => true])
        ->variable->toBe(['in_ctc' => false]);
});

test('a consultant\'s structure on commission starts from referral fees less TDS, is marked as commission basis and applies to consultants', function (): void {
    Livewire::test(CreateSalaryStructure::class)
        ->fillForm(['name' => 'Consultants on commission'])
        ->set('data.start_from', 'consultant_commission')
        ->assertSet('data.pay_basis', PayBasis::Commission->value)
        ->assertSet('data.applies_to.employment_types', [EmploymentType::Consultant->value])
        ->call('create')
        ->assertHasNoFormErrors();

    $structure = SalaryStructure::query()->sole();

    expect($structure->pay_basis)->toBe(PayBasis::Commission)
        ->and($structure->applies_to)->toBe(['employment_types' => [EmploymentType::Consultant->value]])
        ->and(array_column($structure->components, 'key'))->toBe(['business_per_month', 'commission_percent', 'referral_fees', 'tds'])
        ->and(array_filter($structure->statutory, fn (array $item): bool => (bool) ($item['on'] ?? false)))->toBe([]);
});

test('an administrator builds a structure of their own from an empty list', function (): void {
    $page = Livewire::test(CreateSalaryStructure::class)
        ->fillForm(['name' => 'Field staff'])
        ->set('data.start_from', 'empty')
        ->assertSet('data.components', [])
        ->fillForm(['components' => [
            ['key' => 'new-a', 'name' => 'Basic', 'type' => 'earning', 'category' => 'basic', 'calculation' => 'percent_of_ctc', 'value' => 35],
            ['key' => 'new-b', 'name' => 'DA', 'type' => 'earning', 'category' => 'da', 'calculation' => 'percent_of_basic', 'value' => 20],
            ['key' => 'new-c', 'name' => 'HRA', 'type' => 'earning', 'category' => 'hra', 'calculation' => 'percent_of_components', 'value' => 50, 'of' => ['new-a', 'new-b']],
            ['key' => 'new-d', 'name' => 'Field incentive', 'type' => 'variable', 'calculation' => 'fixed', 'value' => 36000],
            ['key' => 'new-e', 'name' => 'Food coupons', 'type' => 'earning', 'category' => 'other', 'calculation' => 'per_offer', 'pf_wages' => true, 'not_for' => ['esi', 'esi_limit']],
            ['key' => 'new-f', 'name' => 'Other allowance', 'type' => 'earning', 'category' => 'other', 'calculation' => 'balance'],
        ]])
        ->assertSee('50% of Basic + DA')
        ->call('create')
        ->assertHasNoFormErrors();

    $components = collect(SalaryStructure::query()->sole()->components)->keyBy('key');

    expect($components->keys()->all())->toBe(['basic', 'da', 'hra', 'field_incentive', 'food_coupons', 'other_allowance'])
        ->and($components['basic'])->toMatchArray(['calculation' => 'percent_of_ctc', 'value' => 35])
        ->and($components['hra']['of'])->toBe(['basic', 'da'])
        ->and($components['field_incentive'])->toMatchArray(['type' => 'variable', 'value' => 36000, 'category' => null])
        ->and($components['food_coupons'])->toMatchArray(['editable' => true, 'pf_wages' => true, 'not_for' => ['esi', 'esi_limit']])
        ->and($components['other_allowance'])->toMatchArray(['pf_wages' => false])->not->toHaveKey('not_for');
});

test('a new structure can begin as a copy of another one', function (): void {
    $sales = SalaryStructure::factory()->minimumBasic()->create(['name' => 'Sales']);
    $sales->update(['statutory' => array_replace_recursive($sales->statutory, ['pf' => ['on' => false]])]);

    Livewire::test(CreateSalaryStructure::class)
        ->fillForm(['name' => 'Sales, Pune'])
        ->set('data.start_from', "copy:{$sales->id}")
        ->call('create')
        ->assertHasNoFormErrors();

    $copy = SalaryStructure::query()->where('name', 'Sales, Pune')->sole();

    expect($copy->components)->toEqual($sales->components)
        ->and($copy->statutory['pf']['on'])->toBeFalse();
});

test('a component added and then renamed on the same page stays the same component', function (): void {
    $structure = SalaryStructure::factory()->create();
    $page = Livewire::test(EditSalaryStructure::class, ['record' => $structure->getRouteKey()]);

    $page->set('data.components.added', ['key' => 'new-x', 'name' => 'Food', 'type' => 'earning', 'category' => 'other', 'calculation' => 'fixed', 'value' => 1000, 'of' => [], 'editable' => true])
        ->call('save')->assertHasNoFormErrors();

    $place = collect($page->get('data.components'))->search(fn (array $component): bool => $component['name'] === 'Food');
    $page->set("data.components.{$place}.name", 'Meal card')->call('save')->assertHasNoFormErrors();

    expect(collect($structure->refresh()->components)->firstWhere('name', 'Meal card')['key'])->toBe('food');
});

test('switching a statutory item off in the structure is kept', function (): void {
    $structure = SalaryStructure::factory()->create();

    Livewire::test(EditSalaryStructure::class, ['record' => $structure->getRouteKey()])
        ->set('data.statutory.esi.on', false)
        ->call('save')
        ->assertHasNoFormErrors();

    expect($structure->refresh()->statutory)
        ->esi->on->toBeFalse()
        ->pf->on->toBeTrue();
});

test('an administrator chooses whether gratuity and variable pay are part of the CTC', function (): void {
    $structure = SalaryStructure::factory()->create();
    $page = fn () => Livewire::test(EditSalaryStructure::class, ['record' => $structure->getRouteKey()]);
    $gross = fn (array $statutory): string => SalaryBreakupLines::money(app(OfferSalary::class)->withStructure($structure->replicate()->fill(['statutory' => array_replace_recursive($structure->statutory, $statutory)]), 1200000, 200000, null, null, null)->gross()['monthly']);

    // As a browser sends them.
    $page()->assertSee('Part of the CTC, or not')
        ->assertSchemaStateSet(['statutory.gratuity.in_ctc' => 0, 'statutory.variable.in_ctc' => 0])
        ->set('data.try_state', null)
        ->set('data.try_ctc', '12,00,000')
        ->set('data.try_variable', '2,00,000')
        ->assertSee($gross([]))
        ->set('data.statutory.gratuity.in_ctc', '1')
        ->set('data.statutory.variable.in_ctc', '1')
        ->assertSee($gross(['gratuity' => ['in_ctc' => true], 'variable' => ['in_ctc' => true]]))
        ->call('save')
        ->assertHasNoFormErrors();

    expect($structure->refresh()->statutory)
        ->gratuity->in_ctc->toBeTrue()
        ->variable->in_ctc->toBeTrue();

    $page()->assertSchemaStateSet(['statutory.gratuity.in_ctc' => 1, 'statutory.variable.in_ctc' => 1])
        ->set('data.statutory.gratuity.in_ctc', '0')
        ->set('data.statutory.variable.in_ctc', '0')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($structure->refresh()->statutory)
        ->gratuity->in_ctc->toBeFalse()
        ->variable->in_ctc->toBeFalse();
});

test('an administrator puts the company\'s PF over the CTC and the statutory bonus into it', function (): void {
    $structure = SalaryStructure::factory()->create();
    // As saved before there was a choice.
    DB::table('salary_structures')->where('id', $structure->id)->update(['statutory' => json_encode(Arr::except($structure->statutory, ['pf.in_ctc', 'bonus.in_ctc']))]);
    $gross = fn (array $statutory): string => SalaryBreakupLines::money(app(OfferSalary::class)->withStructure($structure->replicate()->fill(['statutory' => array_replace_recursive($structure->statutory, $statutory)]), 360000, 0, null, null, null)->gross()['monthly']);
    $page = Livewire::test(EditSalaryStructure::class, ['record' => $structure->getRouteKey()])
        ->assertSchemaStateSet(['statutory.pf.in_ctc' => 1])
        ->assertFormFieldHidden('statutory.bonus.in_ctc')
        ->set('data.statutory.bonus.on', true)
        ->assertFormFieldVisible('statutory.bonus.in_ctc')
        ->assertSchemaStateSet(['statutory.bonus.in_ctc' => 0])
        ->set('data.try_state', null)
        ->set('data.try_ctc', '3,60,000')
        ->assertSee($gross([]));

    // As a browser sends them.
    $page->set('data.statutory.pf.in_ctc', '0')
        ->set('data.statutory.bonus.in_ctc', '1')
        ->assertSee($gross(['pf' => ['in_ctc' => false], 'bonus' => ['on' => true, 'in_ctc' => true]]))
        ->assertDontSee('its pay slips will be')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($structure->refresh()->statutory)
        ->pf->toMatchArray(['on' => true, 'in_ctc' => false])
        ->bonus->toMatchArray(['on' => true, 'in_ctc' => true]);

    Livewire::test(EditSalaryStructure::class, ['record' => $structure->getRouteKey()])
        ->assertSchemaStateSet(['statutory.pf.in_ctc' => 0, 'statutory.bonus.in_ctc' => 1]);
});

/**
 * Owner, 2026-12-22, as HumIQ's structure builder asks it: the PF administration and insurance charges, only while the
 * company's PF is part of the CTC.
 */
test('an administrator puts the PF charges alone over the CTC', function (): void {
    $structure = SalaryStructure::factory()->create();
    // As saved before there was a choice.
    DB::table('salary_structures')->where('id', $structure->id)->update(['statutory' => json_encode(Arr::except($structure->statutory, ['pf.charges_in_ctc']))]);
    $gross = fn (array $statutory): string => SalaryBreakupLines::money(app(OfferSalary::class)->withStructure($structure->replicate()->fill(['statutory' => array_replace_recursive($structure->statutory, $statutory)]), 1200000, 0, null, null, null)->gross()['monthly']);

    Livewire::test(EditSalaryStructure::class, ['record' => $structure->getRouteKey()])
        ->assertSchemaStateSet(['statutory.pf.in_ctc' => 1, 'statutory.pf.charges_in_ctc' => 1])
        ->assertFormFieldVisible('statutory.pf.charges_in_ctc')
        ->set('data.try_state', null)
        ->set('data.try_ctc', '12,00,000')
        ->assertSee($gross([]))
        // As a browser sends them.
        ->set('data.statutory.pf.in_ctc', '0')
        ->assertFormFieldHidden('statutory.pf.charges_in_ctc')
        ->set('data.statutory.pf.in_ctc', '1')
        ->set('data.statutory.pf.charges_in_ctc', '0')
        ->assertSee($gross(['pf' => ['charges_in_ctc' => false]]))
        ->call('save')
        ->assertHasNoFormErrors();

    expect($structure->refresh()->statutory['pf'])->toMatchArray(['on' => true, 'in_ctc' => true, 'charges_in_ctc' => false]);

    Livewire::test(EditSalaryStructure::class, ['record' => $structure->getRouteKey()])
        ->assertSchemaStateSet(['statutory.pf.charges_in_ctc' => 0]);
});

test('saving an older structure without touching the choice keeps the company\'s PF in the CTC', function (): void {
    $structure = SalaryStructure::factory()->create();
    DB::table('salary_structures')->where('id', $structure->id)->update(['statutory' => json_encode(Arr::except($structure->statutory, ['pf.in_ctc', 'bonus.in_ctc']))]);

    Livewire::test(EditSalaryStructure::class, ['record' => $structure->getRouteKey()])->call('save')->assertHasNoFormErrors();

    expect($structure->refresh()->statutory)->pf->in_ctc->toBeTrue()->bonus->in_ctc->toBeFalse();
});

test('an item is asked for only where it is given, variable pay always', function (): void {
    Livewire::test(CreateSalaryStructure::class)
        ->assertFormFieldVisible('statutory.gratuity.in_ctc')
        ->set('data.statutory.gratuity.on', false)
        ->assertFormFieldHidden('statutory.gratuity.in_ctc')
        ->set('data.statutory.pf.on', false)
        ->assertFormFieldHidden('statutory.pf.in_ctc')
        ->assertFormFieldVisible('statutory.variable.in_ctc');

    $this->tenant->update(['country' => 'AE', 'currency' => 'AED']);

    Livewire::test(CreateSalaryStructure::class)
        ->assertFormFieldHidden('statutory.gratuity.in_ctc')
        ->assertFormFieldVisible('statutory.variable.in_ctc')
        ->assertDontSee('professional tax and the labour welfare fund are always part');
});

test('a structure whose parts cannot add up to the CTC is not saved', function (): void {
    $structure = SalaryStructure::factory()->create();
    $before = $structure->components;
    $page = Livewire::test(EditSalaryStructure::class, ['record' => $structure->getRouteKey()]);
    $rest = array_key_last($page->get('data.components'));

    $page->set("data.components.{$rest}.calculation", 'fixed')
        ->set("data.components.{$rest}.value", 5000)
        ->assertSee(SalaryStructureDefinition::ONE_TAKES_THE_REST)
        ->call('save')
        ->assertHasFormErrors(['components']);

    expect($structure->refresh()->components)->toEqual($before);
});

test('a formula is checked in its own field and names the components as they will be called', function (): void {
    $earning = ['type' => 'earning', 'category' => 'other'];
    $page = Livewire::test(CreateSalaryStructure::class)
        ->fillForm(['name' => 'By formula'])
        ->set('data.start_from', 'empty')
        ->set('data.components', [
            'a' => [...$earning, 'key' => 'new-a', 'name' => 'Basic', 'category' => 'basic', 'calculation' => 'percent_of_ctc', 'value' => 50],
            'b' => [...$earning, 'key' => 'new-b', 'name' => 'House rent allowance (HRA)', 'category' => 'hra', 'calculation' => 'formula', 'formula' => 'basic * 40%'],
            'c' => [...$earning, 'key' => 'new-c', 'name' => 'Special allowance', 'calculation' => 'balance'],
        ])
        ->assertSee('It can use basic, special_allowance, ctc_annual')
        ->call('create')
        ->assertHasFormErrors(['components.b.formula']);

    $page->set('data.components.b.formula', 'if(ctc_monthly > 40000, basic * 50 / 100, basic * 40 / 100)')
        ->set('data.try_ctc', 600000)
        ->assertSee('₹12,500')
        ->call('create')
        ->assertHasNoFormErrors();

    expect(SalaryStructure::query()->sole()->components[1])->toMatchArray(['key' => 'house_rent_allowance', 'calculation' => 'formula', 'formula' => 'if(ctc_monthly > 40000, basic * 50 / 100, basic * 40 / 100)']);
});

test('the guide to formulas lists the components, what is known about the position and the functions', function (): void {
    $structure = SalaryStructure::factory()->create();
    $page = Livewire::test(EditSalaryStructure::class, ['record' => $structure->getRouteKey()]);
    $first = array_key_first($page->get('data.components'));

    $page->set("data.components.{$first}.calculation", 'formula')
        ->mountFormComponentAction("components.{$first}.formula", 'formulaGuide')
        ->assertMountedActionModalSee(['house_rent_allowance', 'ctc_monthly', 'work_city', 'slab(x, up_to1, v1, up_to2, v2, …, above)']);
});

test('an administrator can have the CTC added up from amounts, and go back to splitting it', function (): void {
    $structure = SalaryStructure::factory()->create();
    $page = fn () => Livewire::test(EditSalaryStructure::class, ['record' => $structure->getRouteKey()]);
    $ways = fn (): array => array_column($structure->refresh()->components, 'calculation', 'key');

    $page()->assertSchemaStateSet(['ctc_mode' => 'ctc'])
        ->set('data.ctc_mode', 'components')
        ->assertFormFieldHidden('try_ctc')
        ->assertFormFieldVisible('try_amounts.basic')
        // HRA is half of Basic: 15,000.
        ->set('data.try_amounts.basic', '30,000')
        ->set('data.try_amounts.conveyance_allowance', '1,600')
        ->set('data.try_amounts.special_allowance', '3,400')
        ->assertSee('₹50,000')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($structure->refresh()->addsUp())->toBeTrue()
        ->and($ways())->toBe(['basic' => 'per_offer', 'house_rent_allowance' => 'percent_of_basic', 'conveyance_allowance' => 'per_offer', 'special_allowance' => 'per_offer']);

    $page()->assertSchemaStateSet(['ctc_mode' => 'components'])
        ->set('data.ctc_mode', 'ctc')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($structure->refresh()->addsUp())->toBeFalse()
        ->and($ways()['special_allowance'])->toBe('balance');
});

test('the starting point with amounts typed for each person adds the CTC up', function (): void {
    Livewire::test(CreateSalaryStructure::class)
        ->fillForm(['name' => 'By amounts'])
        ->set('data.start_from', 'amounts')
        ->assertSet('data.ctc_mode', 'components')
        ->call('create')
        ->assertHasNoFormErrors();

    expect(SalaryStructure::query()->sole()->addsUp())->toBeTrue();
});

test('only one structure is the default', function (): void {
    $first = SalaryStructure::factory()->default()->create();
    $second = SalaryStructure::factory()->default()->create();

    expect($first->refresh()->is_default)->toBeFalse()
        ->and($second->refresh()->is_default)->toBeTrue();
});

test('a structure chosen for an offer is switched off, not deleted', function (): void {
    $structure = SalaryStructure::factory()->create();
    Offer::factory()->create(['salary_structure_id' => $structure->id]);

    expect(fn () => $structure->delete())->toThrow(DomainException::class, 'Switch it off');
});

test('the list says which positions a structure is for', function (): void {
    $sales = Department::factory()->create(['name' => 'Field Sales']);
    SalaryStructure::factory()->create(['applies_to' => ['department_ids' => [$sales->id]]]);

    Livewire::test(ListSalaryStructures::class)->assertSee('Field Sales');
});

test('what goes with something a component is left out of is filled in, and can be taken out again', function (): void {
    $structure = SalaryStructure::factory()->create();
    $page = Livewire::test(EditSalaryStructure::class, ['record' => $structure->getRouteKey()]);
    $place = collect($page->get('data.components'))->search(fn (array $component): bool => $component['key'] === 'conveyance_allowance');

    $page->set("data.components.{$place}.not_for", ['gross'])
        ->assertSet("data.components.{$place}.not_for", ['gross', 'pt', 'lwf'])
        ->set("data.components.{$place}.not_for", ['gross', 'lwf'])
        ->assertSet("data.components.{$place}.not_for", ['gross', 'lwf'])
        ->set("data.components.{$place}.not_for", ['gross', 'lwf', 'esi'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(collect($structure->refresh()->components)->firstWhere('key', 'conveyance_allowance')['not_for'])->toBe(['gross', 'esi', 'esi_limit', 'lwf']);
});

test('a structure with the older mark for ESI opens with it in the list, and keeps it', function (): void {
    $structure = SalaryStructure::factory()->create();
    $components = $structure->components;
    $components[2]['esi_exempt'] = true;
    DB::table('salary_structures')->where('id', $structure->id)->update(['components' => json_encode($components)]);

    $page = Livewire::test(EditSalaryStructure::class, ['record' => $structure->getRouteKey()]);

    expect(array_values($page->get('data.components'))[2]['not_for'])->toBe(['esi', 'esi_limit']);

    $page->call('save')->assertHasNoFormErrors();

    expect($structure->refresh()->components[2])->toMatchArray(['not_for' => ['esi', 'esi_limit']])->not->toHaveKey('esi_exempt');
});

test('a reimbursement and a figure for the formulas are components too', function (): void {
    $page = Livewire::test(CreateSalaryStructure::class)
        ->fillForm(['name' => 'Field staff'])
        ->set('data.start_from', 'empty')
        ->set('data.components', [
            'a' => ['key' => 'new-a', 'name' => 'Basic', 'type' => 'earning', 'category' => 'basic', 'calculation' => 'percent_of_ctc', 'value' => 50],
            'b' => ['key' => 'new-b', 'name' => 'Km a month', 'type' => 'earning', 'category' => 'other', 'calculation' => 'percent_of_ctc', 'value' => 1],
            'c' => ['key' => 'new-c', 'name' => 'Travel', 'type' => 'reimbursement', 'calculation' => 'formula', 'formula' => 'km_a_month * 8', 'not_for' => []],
            'd' => ['key' => 'new-d', 'name' => 'Special allowance', 'type' => 'earning', 'category' => 'other', 'calculation' => 'balance'],
        ])
        ->assertFormFieldVisible('components.b.calculation')
        ->set('data.components.b.type', 'input')
        ->assertSet('data.components.b.calculation', 'per_offer')
        ->assertFormFieldHidden('components.b.calculation')
        ->assertFormFieldHidden('components.b.not_for')
        ->set('data.try_state', null)
        ->set('data.try_ctc', '6,00,000')
        ->assertSee('Km a month is typed on each offer and is not yet, so the formulas read it as 0.')
        ->assertFormFieldExists('try_amounts.new-b', fn (AmountInput $field): bool => $field->getPrefixLabel() === null)
        ->set('data.try_amounts.new-b', '500')
        ->assertSee('4,000')
        ->call('create')
        ->assertHasNoFormErrors();

    expect(SalaryStructure::query()->sole()->components)->toHaveCount(4)
        ->sequence(
            fn ($component) => $component->type->toBe('earning'),
            fn ($component) => $component->toMatchArray(['key' => 'km_a_month', 'type' => 'input', 'calculation' => 'per_offer', 'editable' => true, 'category' => null]),
            fn ($component) => $component->toMatchArray(['key' => 'travel', 'type' => 'reimbursement', 'category' => null]),
            fn ($component) => $component->type->toBe('earning'),
        );
});

test('the bonus percentage of the company is kept within what the law allows', function (string $typed, bool $isAllowed): void {
    $structure = SalaryStructure::factory()->create();
    $page = Livewire::test(EditSalaryStructure::class, ['record' => $structure->getRouteKey()])
        ->assertFormFieldHidden('statutory.bonus.percent')
        ->set('data.statutory.bonus.on', true)
        ->set('data.statutory.bonus.percent', $typed)
        ->call('save');

    $isAllowed ? $page->assertHasNoFormErrors() : $page->assertHasFormErrors(['statutory.bonus.percent']);

    expect($structure->refresh()->statutory['bonus']['percent'] ?? null)->toEqual($isAllowed ? (float) $typed : null);
})->with(['the least, as it is shown' => ['8.33', true], 'between' => ['12.5', true], 'the most' => ['20', true], 'less' => ['8', false], 'more' => ['21', false]]);

test('trying a structure says when Basic is a small part of the pay', function (): void {
    $structure = SalaryStructure::factory()->create();

    Livewire::test(EditSalaryStructure::class, ['record' => $structure->getRouteKey()])
        ->set('data.try_ctc', '6,00,000')
        ->assertSee('allowances above 50% of the pay count as wages');
});
