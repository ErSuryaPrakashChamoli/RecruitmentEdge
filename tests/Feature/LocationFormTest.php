<?php

use App\Filament\Resources\Locations\Pages\CreateLocation;
use App\Filament\Resources\Locations\Pages\EditLocation;
use App\Filament\Support\ProfileOptionLists;
use App\Models\Location;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Forms\Components\Select;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    actingAs(User::factory()->create()->assignRole('chro'));
});

test('choosing a city fills in its state and country, and all three are saved', function (string $city, ?string $state, string $country): void {
    Livewire::test(CreateLocation::class)
        ->fillForm(['name' => 'Head office', 'code' => 'HO-1', 'state' => 'Kerala', 'country' => 'India'])
        ->fillForm(['city' => $city])
        ->assertSchemaStateSet(['state' => $state, 'country' => $country])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Location::query()->where('code', 'HO-1')->sole()->only(['city', 'state', 'country']))->toBe(['city' => $city, 'state' => $state, 'country' => $country]);
})->with([
    'listed under its state' => ['Lucknow', 'Uttar Pradesh', 'India'],
    'listed under Delhi NCR' => ['Noida', 'Uttar Pradesh', 'India'],
    'listed under metro cities' => ['Bengaluru', 'Karnataka', 'India'],
    'outside India, with a state' => ['Dubai', 'Dubai', 'United Arab Emirates'],
    'outside India, without a state' => ['Singapore', null, 'Singapore'],
]);

test('every listed city leads to a listed country, and in India to a listed state', function (): void {
    $countries = array_merge(...array_values(ProfileOptionLists::COUNTRIES));

    foreach (array_merge(...array_values(ProfileOptionLists::CITIES)) as $city) {
        $country = ProfileOptionLists::countryOf($city);

        expect(in_array($country, $countries, true))->toBeTrue("{$city} has no listed country")
            ->and($country !== 'India' || in_array(ProfileOptionLists::stateOf($city), ProfileOptionLists::statesIn('India'), true))->toBeTrue("{$city} has no listed state");
    }
});

test('a city that is not on the list changes nothing, so the state and country stay as chosen', function (): void {
    Livewire::test(CreateLocation::class)
        ->fillForm(['state' => 'Uttar Pradesh', 'country' => 'India'])
        ->fillForm(['city' => 'Dadri'])
        ->assertSchemaStateSet(['state' => 'Uttar Pradesh', 'country' => 'India']);
});

test('the state of an earlier city does not stay with a new one', function (string $city, ?string $state): void {
    $location = Location::factory()->create(['name' => 'Noida', 'city' => 'Bengaluru', 'state' => 'Karnataka', 'country' => 'India']);

    Livewire::test(EditLocation::class, ['record' => $location->getRouteKey()])
        ->fillForm(['city' => $city])
        ->assertSchemaStateSet(['state' => $state]);
})->with([
    'chosen from the list' => ['Noida', 'Uttar Pradesh'],
    'typed with its sector' => ['Noida Sector 62', 'Uttar Pradesh'],
    'not on the list' => ['Dadri', null],
]);

test('a state the city is not in is refused', function (): void {
    Livewire::test(CreateLocation::class)
        ->fillForm(['name' => 'Noida', 'code' => 'NOI', 'city' => 'Noida', 'country' => 'India'])
        ->fillForm(['state' => 'Karnataka'])
        ->call('create')
        ->assertHasFormErrors(['state' => ['Noida is in Uttar Pradesh. Choose that state, or correct the city.']]);

    expect(Location::query()->where('code', 'NOI')->exists())->toBeFalse();
});

test('a town that shares its name with a listed city keeps its own state', function (): void {
    Livewire::test(CreateLocation::class)
        ->fillForm(['name' => 'Hill office', 'code' => 'BIL', 'city' => 'Bilaspur', 'country' => 'India'])
        ->fillForm(['state' => 'Himachal Pradesh'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Location::query()->where('code', 'BIL')->sole()->state)->toBe('Himachal Pradesh');
});

test('state and country keep to each other when they are chosen by hand', function (): void {
    Livewire::test(CreateLocation::class)
        ->fillForm(['state' => 'Goa'])
        ->assertSchemaStateSet(['country' => 'India'])
        ->fillForm(['country' => 'Nepal'])
        ->assertSchemaStateSet(['state' => null])
        ->fillForm(['country' => 'United Arab Emirates'])
        ->assertFormFieldExists('state', fn (Select $field): bool => array_keys($field->getOptions()) === ['Emirates'] && isset($field->getOptions()['Emirates']['Ajman']));
});

test('the state and country lists are searched by the names people type', function (): void {
    Livewire::test(CreateLocation::class)
        ->assertFormFieldExists('state', fn (Select $field): bool => array_key_first($field->getSearchResults('UP')) === 'Uttar Pradesh' && $field->getSearchResults('orissa') === ['Odisha' => 'Odisha'])
        ->assertFormFieldExists('country', fn (Select $field): bool => array_key_first($field->getSearchResults('uae')) === 'United Arab Emirates');
});

test('a location saved before the lists existed opens and saves with its own words', function (): void {
    $location = Location::factory()->create(['city' => 'Noida', 'state' => 'U.P.', 'country' => 'Bharat']);

    Livewire::test(EditLocation::class, ['record' => $location->getRouteKey()])
        ->fillForm(['name' => 'Noida office'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($location->fresh()->only(['name', 'state', 'country']))->toBe(['name' => 'Noida Office', 'state' => 'U.P.', 'country' => 'Bharat']);
});
