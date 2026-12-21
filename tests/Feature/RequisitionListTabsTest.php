<?php

use App\Enums\RequisitionStatus;
use App\Filament\Resources\RecruitmentRequisitions\Pages\ListRecruitmentRequisitions;
use App\Filament\Resources\RecruitmentRequisitions\RecruitmentRequisitionResource;
use App\Models\Employee;
use App\Models\RecruitmentRequisition;
use App\Models\SavedTableView;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    $this->travelTo('2026-09-20 10:00:00');

    $this->admin = User::factory()->create(['employee_id' => Employee::factory()->create()->id]);
    $this->admin->assignRole('chro');
});

function listedRequisition(RequisitionStatus $status = RequisitionStatus::Open, array $attributes = []): RecruitmentRequisition
{
    return RecruitmentRequisition::factory()->create([
        'status' => $status,
        'opening_date' => '2026-09-01',
        'closing_date' => '2026-10-30',
        'target_joining_date' => '2026-11-30',
        ...$attributes,
    ]);
}

/**
 * @return array<string, int>
 */
function requisitionTabCounts(): array
{
    return collect(Livewire::test(ListRecruitmentRequisitions::class)->instance()->getCachedTabs())
        ->map(fn ($tab): int => (int) $tab->getBadge())
        ->all();
}

test('the newest requisition is first on the first page, whatever its status, and the older ones follow', function (): void {
    $older = collect(range(1, 11))->map(fn (): RecruitmentRequisition => listedRequisition());
    // Created last, although its opening date is earlier than the others'.
    $newest = listedRequisition(RequisitionStatus::Draft, ['opening_date' => '2026-01-01']);

    actingAs($this->admin);

    Livewire::test(ListRecruitmentRequisitions::class)
        ->assertCanSeeTableRecords([$newest, ...$older->reverse()->take(9)], inOrder: true)
        ->assertCanNotSeeTableRecords($older->take(2))
        ->call('gotoPage', 2)
        ->assertCanSeeTableRecords($older->take(2)->reverse(), inOrder: true);
});

test('every status has a tab that shows only its own requisitions', function (RequisitionStatus $status): void {
    $requisitions = collect(RequisitionStatus::cases())
        ->mapWithKeys(fn (RequisitionStatus $each): array => [$each->value => listedRequisition($each)]);

    actingAs($this->admin);

    Livewire::test(ListRecruitmentRequisitions::class)
        ->assertCanSeeTableRecords($requisitions)
        ->set('activeTab', $status->value)
        ->assertCanSeeTableRecords([$requisitions[$status->value]])
        ->assertCountTableRecords(1);
})->with(RequisitionStatus::cases());

test('the overdue tab shows the open requisitions past their closing date', function (): void {
    $overdue = listedRequisition(attributes: ['closing_date' => '2026-09-19']);
    listedRequisition(attributes: ['closing_date' => '2026-09-20']);
    listedRequisition(RequisitionStatus::Closed, ['closing_date' => '2026-09-10']);

    actingAs($this->admin);

    Livewire::test(ListRecruitmentRequisitions::class)
        ->set('activeTab', 'overdue')
        ->assertCanSeeTableRecords([$overdue])
        ->assertCountTableRecords(1);
});

test('the tabs count only the requisitions the viewer may see', function (): void {
    $manager = User::factory()->create(['employee_id' => Employee::factory()->create()->id]);
    $manager->assignRole('manager');

    listedRequisition(attributes: ['manager_id' => $manager->employee_id]);
    listedRequisition(attributes: ['closing_date' => '2026-09-10']);
    listedRequisition(RequisitionStatus::PendingApproval);

    actingAs($this->admin);
    expect(requisitionTabCounts())->toBe([
        'all' => 3, 'open' => 2, 'overdue' => 1, 'pending_approval' => 1,
        'approved' => 0, 'on_hold' => 0, 'draft' => 0, 'closed' => 0, 'cancelled' => 0,
    ]);

    actingAs($manager);
    expect(array_filter(requisitionTabCounts()))->toBe(['all' => 1, 'open' => 1]);
});

test('a requisition approved on the pending tab leaves it for the approved tab', function (): void {
    $requisition = listedRequisition(RequisitionStatus::PendingApproval);

    actingAs($this->admin);

    $list = Livewire::test(ListRecruitmentRequisitions::class)
        ->set('activeTab', 'pending_approval')
        ->callAction(TestAction::make('approve')->table($requisition), data: ['remarks' => null])
        ->assertNotified('Requisition moved to Approved')
        ->assertCanNotSeeTableRecords([$requisition]);

    expect($list->instance()->getCachedTabs()['approved']->getBadge())->toEqual(1);

    $list->set('activeTab', 'approved')->assertCanSeeTableRecords([$requisition]);
});

test('a button pressed on a requisition somebody else has just closed does nothing', function (): void {
    $requisition = listedRequisition();

    actingAs($this->admin);

    $list = Livewire::test(ListRecruitmentRequisitions::class)->set('activeTab', 'open');

    RecruitmentRequisition::withoutEvents(fn () => $requisition->forceFill(['status' => RequisitionStatus::Closed])->saveQuietly());

    $list->assertActionHidden(TestAction::make('hold')->table($requisition))
        ->call('mountAction', 'hold', [], ['table' => true, 'recordKey' => (string) $requisition->getKey()])
        ->assertActionNotMounted();

    expect($requisition->refresh()->status)->toBe(RequisitionStatus::Closed);
});

test('choosing a tab drops the status filter a link brought along and keeps the other filters', function (): void {
    $pending = listedRequisition(RequisitionStatus::PendingApproval);
    $closed = listedRequisition(RequisitionStatus::Closed, ['department_id' => $pending->department_id]);
    $closedElsewhere = listedRequisition(RequisitionStatus::Closed);

    actingAs($this->admin);

    Livewire::withQueryParams(['filters' => [
        'status' => ['value' => 'pending_approval'],
        'department' => ['value' => $pending->department_id],
    ]])
        ->test(ListRecruitmentRequisitions::class)
        ->assertCanSeeTableRecords([$pending])
        ->assertCanNotSeeTableRecords([$closed, $closedElsewhere])
        ->set('activeTab', 'closed')
        ->assertCanSeeTableRecords([$closed])
        ->assertCanNotSeeTableRecords([$pending, $closedElsewhere]);
});

test('a saved view brings back its tab, and one saved before there were tabs opens on all of them', function (): void {
    $overdue = listedRequisition(attributes: ['closing_date' => '2026-09-10']);
    $closed = listedRequisition(RequisitionStatus::Closed);

    actingAs($this->admin);

    Livewire::test(ListRecruitmentRequisitions::class)
        ->set('activeTab', 'overdue')
        ->callAction(TestAction::make('saveTableView'), data: ['name' => 'Late ones', 'is_default' => true]);

    $older = SavedTableView::factory()->create([
        'user_id' => $this->admin->id,
        'resource' => ListRecruitmentRequisitions::class,
        'filters' => ['status' => ['value' => 'closed']],
        'sort' => null,
        'search' => null,
        'is_default' => false,
    ]);

    Livewire::test(ListRecruitmentRequisitions::class)
        ->assertSet('activeTab', 'overdue')
        ->assertCanSeeTableRecords([$overdue])
        ->assertCanNotSeeTableRecords([$closed])
        ->callAction(TestAction::make('loadTableView'), data: ['view_id' => $older->id])
        ->assertSet('activeTab', 'all')
        ->assertCanSeeTableRecords([$closed])
        ->assertCanNotSeeTableRecords([$overdue]);

    // A link to a tab is stronger than the default view.
    Livewire::withQueryParams(['tab' => 'closed'])
        ->test(ListRecruitmentRequisitions::class)
        ->assertSet('activeTab', 'closed')
        ->assertCanSeeTableRecords([$closed]);
});

test('the page shows the tabs', function (): void {
    listedRequisition();

    actingAs($this->admin)
        ->get(RecruitmentRequisitionResource::getUrl('index'))
        ->assertOk()
        ->assertSeeInOrder(['All', 'Open', 'Overdue', 'Pending Approval', 'Approved', 'On Hold', 'Draft', 'Closed', 'Cancelled']);
});
