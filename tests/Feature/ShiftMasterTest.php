<?php

use App\Enums\RequisitionStatus;
use App\Enums\ShiftType;
use App\Filament\Resources\RecruitmentRequisitions\Pages\CreateRecruitmentRequisition;
use App\Filament\Resources\Shifts\Pages\CreateShift;
use App\Filament\Resources\Shifts\Pages\EditShift;
use App\Filament\Resources\Shifts\Pages\ListShifts;
use App\Filament\Resources\Shifts\ShiftResource;
use App\Models\RecruitmentRequisition;
use App\Models\Shift;
use App\Models\User;
use App\Services\MasterDataLifecycleService;
use Database\Seeders\RolePermissionSeeder;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->create()->assignRole('chro');
    actingAs($this->admin);
});

test('a shift is created under Organisation with the timings it has in HumIQ', function (array $data, string $timing): void {
    Livewire::test(CreateShift::class)
        ->fillForm(['name' => 'My shift', 'code' => 'MY-1', ...$data])
        ->call('create')
        ->assertHasNoFormErrors();

    $shift = Shift::query()->where('code', 'MY-1')->sole();

    expect($shift->timingLabel())->toBe($timing)
        ->and(ShiftResource::getNavigationGroup())->toBe('Organisation');

    Livewire::test(ListShifts::class)->assertCanSeeTableRecords([$shift])->assertSee($timing);
})->with([
    'a day shift' => [['start_time' => '09:00', 'end_time' => '18:00'], '09:00 AM – 06:00 PM'],
    'a night shift' => [['start_time' => '22:00', 'end_time' => '07:00'], '10:00 PM – 07:00 AM (next day)'],
    'flexible hours' => [['type' => ShiftType::Flexible->value, 'full_day_minutes' => 450], 'Flexible · 7.5 h'],
]);

test('a fixed shift needs its timings, and a code is used once', function (): void {
    Shift::factory()->create(['code' => 'GEN']);

    Livewire::test(CreateShift::class)
        ->fillForm(['name' => 'General', 'code' => 'GEN', 'start_time' => null, 'end_time' => null])
        ->call('create')
        ->assertHasFormErrors(['code', 'start_time' => 'required', 'end_time' => 'required']);
});

test('a shift that becomes flexible loses its timings', function (): void {
    $shift = Shift::factory()->create();

    Livewire::test(EditShift::class, ['record' => $shift->getRouteKey()])
        ->assertSchemaStateSet(['type' => ShiftType::Fixed->value])
        ->fillForm(['type' => ShiftType::Flexible->value])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($shift->fresh()->only(['type', 'start_time', 'end_time']))->toBe(['type' => ShiftType::Flexible, 'start_time' => null, 'end_time' => null]);
});

test('only settings.manage may add or change shifts', function (): void {
    $recruiter = User::factory()->create()->assignRole('recruiter');

    expect($recruiter->can('viewAny', Shift::class))->toBeTrue()
        ->and($recruiter->can('create', Shift::class))->toBeFalse()
        ->and($recruiter->can('update', Shift::factory()->create()))->toBeFalse();
});

test('a requisition offers the active shifts by name, with their timings', function (): void {
    // Codes in another order than the names: the list must not come out in the order of the codes.
    $general = Shift::factory()->create(['name' => 'General Shift', 'code' => 'C']);
    $flexible = Shift::factory()->flexible()->create(['code' => 'B']);
    $night = Shift::factory()->night()->create(['code' => 'A']);
    Shift::factory()->create(['name' => 'Old shift', 'is_active' => false]);

    Livewire::test(CreateRecruitmentRequisition::class)
        ->assertFormFieldExists('shift_id', function (Select $field) use ($flexible, $general, $night): bool {
            expect($field->getOptions())->toBe([
                $flexible->id => 'Flexible · 8 h a day',
                $general->id => 'General Shift · 09:00 AM – 06:00 PM',
                $night->id => 'Night · 10:00 PM – 07:00 AM (next day)',
            ]);

            return true;
        });
});

test('a shift in use by open work is not archived, and an inactive one is not taken up', function (): void {
    $shift = Shift::factory()->create();
    $requisition = lifecycleFixture(fn () => RecruitmentRequisition::factory()->create(['shift_id' => $shift->id, 'status' => RequisitionStatus::Open]));
    $lifecycle = app(MasterDataLifecycleService::class);

    expect(fn () => $lifecycle->archive($this->admin, $shift, 'Not used'))->toThrow(DomainException::class, '1 open requisitions');

    $lifecycle->deactivate($this->admin, $shift, 'Not used');

    expect($requisition->fresh()->workShift->is($shift))->toBeTrue()
        ->and(fn () => RecruitmentRequisition::factory()->create(['shift_id' => $shift->id]))->toThrow(ValidationException::class);
});

test('shifts typed as text before become shifts, one per name and tenant, and stay on their requisitions', function (): void {
    $requisitions = RecruitmentRequisition::factory()->count(4)->create(['shift_id' => null]);
    $migration = require database_path('migrations/2026_12_19_100000_create_shifts_table.php');
    $migration->down();

    foreach (['General Shift', 'general  shift', 'Night / Rotational', ''] as $i => $typed) {
        DB::table('recruitment_requisitions')->where('id', $requisitions[$i]->id)->update(['shift' => $typed]);
    }

    $migration->up();

    $shifts = $requisitions->map(fn (RecruitmentRequisition $requisition): ?Shift => $requisition->fresh()->workShift);

    expect(Shift::query()->count())->toBe(2)
        ->and($shifts[0]->name)->toBe('General Shift')
        ->and($shifts[0]->code)->toBe('GENERAL-SHIFT')
        ->and($shifts[0]->optionLabel())->toBe('General Shift')
        ->and($shifts[1]->is($shifts[0]))->toBeTrue()
        ->and($shifts[2]->name)->toBe('Night / Rotational')
        ->and($shifts[3])->toBeNull();
})->skip(fn (): bool => DB::getDriverName() !== 'sqlite', 'DDL would commit the test transaction');
