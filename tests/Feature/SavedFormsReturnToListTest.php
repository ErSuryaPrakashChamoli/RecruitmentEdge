<?php

use App\Filament\Resources\Designations\DesignationResource;
use App\Filament\Resources\Designations\Pages\CreateDesignation;
use App\Filament\Resources\Designations\Pages\EditDesignation;
use App\Models\Designation;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    actingAs(User::factory()->create()->assignRole('chro'));
});

test('a created record is saved and the person is back on the list', function (): void {
    Livewire::test(CreateDesignation::class)
        ->fillForm(['name' => 'Sourcing Expert', 'code' => 'SE'])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertRedirect(DesignationResource::getUrl('index'));

    expect(Designation::query()->where('code', 'SE')->value('name'))->toBe('Sourcing Expert');
});

test('an edited record is saved and the person is back on the list', function (): void {
    $designation = Designation::factory()->create();

    Livewire::test(EditDesignation::class, ['record' => $designation->getRouteKey()])
        ->fillForm(['name' => 'Senior Sourcing Expert'])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertRedirect(DesignationResource::getUrl('index'));

    expect($designation->refresh()->name)->toBe('Senior Sourcing Expert');
});

test('a form with errors stays open', function (): void {
    Livewire::test(CreateDesignation::class)
        ->fillForm(['name' => null, 'code' => 'SE'])
        ->call('create')
        ->assertHasFormErrors(['name' => 'required'])
        ->assertNoRedirect();
});

test('every create and edit page in the panel goes back to its own list', function (): void {
    $goesElsewhere = [];
    $checked = 0;

    foreach (Filament::getPanel('admin')->getResources() as $resource) {
        foreach (['create', 'edit'] as $name) {
            if (! $resource::hasPage($name)) {
                continue;
            }

            $page = $resource::getPages()[$name]->getPage();
            $redirectUrl = (fn (): ?string => $this->getRedirectUrl())->call(new $page);
            $checked++;

            if ($redirectUrl !== $resource::getUrl('index')) {
                $goesElsewhere[$page] = $redirectUrl;
            }
        }
    }

    expect($goesElsewhere)->toBe([])
        ->and($checked)->toBeGreaterThan(50);
});
