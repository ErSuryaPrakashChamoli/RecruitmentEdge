<?php

use App\Enums\RequisitionStatus;
use App\Filament\Resources\RecruitmentRequisitions\Pages\EditRecruitmentRequisition;
use App\Filament\Resources\RecruitmentRequisitions\Pages\ListRecruitmentRequisitions;
use App\Filament\Resources\RecruitmentRequisitions\RecruitmentRequisitionResource;
use App\Models\Employee;
use App\Models\RecruitmentRequisition;
use App\Models\User;
use App\Services\RecruitmentActionCenterService;
use Database\Seeders\RolePermissionSeeder;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    // 20 September, 02:00 in India; still 19 September in UTC.
    $this->travelTo('2026-09-19 20:30:00');

    $this->admin = User::factory()->create(['employee_id' => Employee::factory()->create()->id]);
    $this->admin->assignRole('chro');
});

function requisitionClosingOn(?string $closingDate, RequisitionStatus $status = RequisitionStatus::Open, array $attributes = []): RecruitmentRequisition
{
    return RecruitmentRequisition::factory()->create([
        'status' => $status,
        'opening_date' => '2026-09-01',
        'target_joining_date' => '2026-10-30',
        'closing_date' => $closingDate,
        ...$attributes,
    ]);
}

function closingDateAlertsFor(User $user): array
{
    return $user->fresh()->notifications()
        ->where('data->title', '[Recruitment] Requisition past its closing date')
        ->get()
        ->map(fn ($notification): string => $notification->data['body'])
        ->all();
}

test('only an open requisition is overdue, from the day after its closing date in the client\'s timezone', function (?string $closingDate, RequisitionStatus $status, int $days): void {
    $requisition = requisitionClosingOn($closingDate, $status);

    expect($requisition->daysPastClosingDate())->toBe($days)
        ->and(RecruitmentRequisition::query()->pastClosingDate()->count())->toBe($days > 0 ? 1 : 0);
})->with([
    'closed for a day' => ['2026-09-19', RequisitionStatus::Open, 1],
    'ten days late' => ['2026-09-10', RequisitionStatus::Open, 10],
    'the closing day itself' => ['2026-09-20', RequisitionStatus::Open, 0],
    'no closing date' => [null, RequisitionStatus::Open, 0],
    'on hold' => ['2026-09-10', RequisitionStatus::OnHold, 0],
    'already closed' => ['2026-09-10', RequisitionStatus::Closed, 0],
    'not opened yet' => ['2026-09-10', RequisitionStatus::Approved, 0],
]);

test('the list marks an overdue requisition, names its recruiter and can show only the overdue ones', function (): void {
    $recruiter = Employee::factory()->create(['first_name' => 'Asha', 'last_name' => 'Verma']);
    $overdue = requisitionClosingOn('2026-09-17');
    $overdue->recruiters()->attach($recruiter);
    $onTime = requisitionClosingOn('2026-09-30');

    actingAs($this->admin);

    Livewire::test(ListRecruitmentRequisitions::class)
        ->assertTableColumnStateSet('assigned_recruiters', ['Asha Verma'], $overdue)
        ->assertTableColumnHasDescription('closing_date', 'Overdue by 3 days', $overdue)
        ->assertTableColumnDoesNotHaveDescription('closing_date', 'Overdue by 3 days', $onTime)
        ->filterTable('past_closing_date')
        ->assertCanSeeTableRecords([$overdue])
        ->assertCanNotSeeTableRecords([$onTime]);
});

test('extending the closing date on the requisition clears the overdue mark', function (): void {
    $requisition = requisitionClosingOn('2026-09-19', attributes: ['hiring_manager_id' => Employee::factory()->create()->id]);

    actingAs($this->admin);

    Livewire::test(EditRecruitmentRequisition::class, ['record' => $requisition->getRouteKey()])
        ->assertSee('Overdue by 1 day')
        ->fillForm(['closing_date' => '2026-10-15'])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertRedirect();

    expect($requisition->refresh()->closing_date->toDateString())->toBe('2026-10-15');

    Livewire::test(EditRecruitmentRequisition::class, ['record' => $requisition->getRouteKey()])
        ->assertDontSee('Overdue by');
});

test('the menu badge and the action center count only the overdue requisitions the viewer may see', function (): void {
    $managerEmployee = Employee::factory()->create();
    $manager = User::factory()->create(['employee_id' => $managerEmployee->id]);
    $manager->assignRole('manager');

    requisitionClosingOn('2026-09-10', attributes: ['manager_id' => $managerEmployee->id]);
    requisitionClosingOn('2026-09-10');
    requisitionClosingOn('2026-09-30', attributes: ['manager_id' => $managerEmployee->id]);

    $count = fn (User $user): array => app(RecruitmentActionCenterService::class)->pendingWork($user)->firstWhere('key', 'requisitions_past_closing_date');

    expect($count($this->admin)['count'])->toBe(2)
        ->and($count($manager)['count'])->toBe(1)
        ->and($count($manager)['priority'])->toBe('critical')
        ->and(urldecode($count($manager)['url']))->toContain('filters[past_closing_date][isActive]=1');

    actingAs($this->admin);
    expect(RecruitmentRequisitionResource::getNavigationBadge())->toBe('2');

    actingAs($manager);
    expect(RecruitmentRequisitionResource::getNavigationBadge())->toBe('1');
});

test('administrators are told once which recruiter has the overdue requisition, and again when a new date passes', function (): void {
    $recruiter = Employee::factory()->create(['first_name' => 'Asha', 'last_name' => 'Verma']);

    $requisition = requisitionClosingOn('2026-09-18');
    $requisition->recruiters()->attach($recruiter);
    requisitionClosingOn('2026-09-30');

    $this->artisan('notifications:dispatch-alerts')->assertSuccessful();
    $this->travel(1)->days();
    $this->artisan('notifications:dispatch-alerts')->assertSuccessful();

    $alerts = closingDateAlertsFor($this->admin);

    expect($alerts)->toHaveCount(1)
        ->and($alerts[0])->toContain($requisition->code, 'given to Asha Verma', '18 Sep 2026');

    $requisition->update(['closing_date' => '2026-09-25']);
    $this->travelTo('2026-09-26 10:00:00');
    $this->artisan('notifications:dispatch-alerts')->assertSuccessful();

    expect(closingDateAlertsFor($this->admin))->toHaveCount(2);
});

test('the recruiter and managers on the requisition are told, each with what they can do about it', function (): void {
    $staff = function (string $role): User {
        $user = User::factory()->create(['employee_id' => Employee::factory()->create()->id]);
        $user->assignRole($role);

        return $user;
    };
    $recruiter = $staff('recruiter');
    $manager = $staff('manager');
    $hiringManagerWithoutAccess = $staff('employee');
    $otherRecruiter = $staff('recruiter');
    $otherManager = $staff('manager');

    $requisition = requisitionClosingOn('2026-09-18', attributes: [
        'manager_id' => $manager->employee_id,
        'hiring_manager_id' => $hiringManagerWithoutAccess->employee_id,
        'vp_hr_id' => $this->admin->employee_id,
    ]);
    $requisition->recruiters()->attach($recruiter->employee_id);

    $this->artisan('notifications:dispatch-alerts')->assertSuccessful();
    $this->artisan('notifications:dispatch-alerts')->assertSuccessful();

    $linkFor = fn (User $user): string => $user->fresh()->notifications()
        ->where('data->title', '[Recruitment] Requisition past its closing date')->sole()->data['actions'][0]['url'];

    expect(closingDateAlertsFor($recruiter))->toHaveCount(1)
        ->and(closingDateAlertsFor($recruiter)[0])->toContain('Ask your manager to extend the closing date')
        ->and($linkFor($recruiter))->toBe(RecruitmentRequisitionResource::getUrl('view', ['record' => $requisition]))
        ->and(closingDateAlertsFor($manager))->toHaveCount(1)
        ->and(closingDateAlertsFor($manager)[0])->toContain('Extend the closing date, put it on hold or close it.')
        ->and($linkFor($manager))->toBe(RecruitmentRequisitionResource::getUrl('edit', ['record' => $requisition]))
        ->and(closingDateAlertsFor($this->admin))->toHaveCount(1)
        ->and(closingDateAlertsFor($hiringManagerWithoutAccess))->toBe([])
        ->and(closingDateAlertsFor($otherRecruiter))->toBe([])
        ->and(closingDateAlertsFor($otherManager))->toBe([]);
});

test('an administrator is not told about a requisition outside their team', function (): void {
    $vpEmployee = Employee::factory()->create();
    $vp = User::factory()->create(['employee_id' => $vpEmployee->id]);
    $vp->assignRole('vp_hr');

    requisitionClosingOn('2026-09-10');
    $own = requisitionClosingOn('2026-09-10', attributes: ['vp_hr_id' => $vpEmployee->id]);

    $this->artisan('notifications:dispatch-alerts')->assertSuccessful();

    $alerts = closingDateAlertsFor($vp);

    expect($alerts)->toHaveCount(1)
        ->and($alerts[0])->toContain($own->code, 'with no recruiter assigned');
});
