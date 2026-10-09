<?php

use App\Models\Employee;
use App\Models\Role;
use App\Models\TenantMembership;
use App\Models\User;
use App\Services\HierarchyMemo;
use App\Services\Identity\HierarchyClosure;
use App\Services\Identity\HierarchyIntegrityService;
use App\Services\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concurrency\Race;

/*
 * Organisation configurability §1.4.1: reporting-line moves under real two-transaction concurrency
 * (MySQL 8.4, REPEATABLE READ). Two moves that touch four different people can together close a
 * loop that neither closes alone; the second must decide on the first's committed move.
 * vendor/bin/pest -c phpunit.concurrency.xml
 */
beforeEach(function (): void {
    Race::prepareDatabase();
    Storage::fake('local');
    Mail::fake();

    if (! Role::query()->forCurrentTenant()->exists()) {
        (new RolePermissionSeeder)->run();
    }

    $this->actor = User::factory()->create(['email' => 'actor.'.Str::random(8).'@hierarchy-race.test'])->assignRole('chro');

    // Two separate lines: x2 reports to x1, y2 reports to y1.
    $this->x1 = Employee::factory()->create();
    $this->x2 = Employee::factory()->reportingTo($this->x1)->create();
    $this->y1 = Employee::factory()->create();
    $this->y2 = Employee::factory()->reportingTo($this->y1)->create();
});

afterEach(function (): void {
    $tenantId = TenantContext::current()->requireId();
    $users = User::query()->where('email', 'like', '%@hierarchy-race.test')->pluck('id');
    $employees = collect([$this->x1->id, $this->x2->id, $this->y1->id, $this->y2->id])
        ->merge(TenantMembership::query()->whereIn('user_id', $users)->whereNotNull('employee_id')->pluck('employee_id'));

    DB::table('model_has_roles')->whereIn('model_id', $users)->where('model_type', (new User)->getMorphClass())->delete();
    DB::table('audit_logs')->whereIn('user_id', $users)->update(['user_id' => null]);
    TenantMembership::query()->whereIn('user_id', $users)->delete();
    User::query()->whereKey($users)->delete();
    DB::table('employees')->where('tenant_id', $tenantId)->whereIn('id', $employees)->update(['reports_to_id' => null]);
    DB::table('employees')->where('tenant_id', $tenantId)->whereIn('id', $employees)->delete();
});

function hierarchyRaceMove(Employee $employee, Employee $manager, User $actor): void
{
    // A forked contender inherits the parent's memory: decide on the database, as a new request would.
    app(HierarchyMemo::class)->flush();
    app(HierarchyIntegrityService::class)->reassign(Employee::query()->findOrFail($employee->id), $manager->id, User::query()->findOrFail($actor->id));
}

/**
 * Whether following reports_to_id from $start comes back to someone already visited.
 *
 * @param  list<int>  $ids
 */
function hierarchyRaceLoops(int $start, array $ids): bool
{
    $managerOf = DB::table('employees')->where('tenant_id', TenantContext::current()->requireId())->whereIn('id', $ids)->pluck('reports_to_id', 'id')->all();
    $seen = [];

    for ($at = $start; $at !== null; $at = $managerOf[$at] ?? null) {
        if (in_array($at, $seen, true)) {
            return true;
        }

        $seen[] = $at;
    }

    return false;
}

test('two crossing moves on four different people never close a reporting loop: the second decides on the first', function (): void {
    $race = Race::run(
        holder: fn () => hierarchyRaceMove($this->x1, $this->y2, $this->actor),     // x1 under y2
        contender: fn () => hierarchyRaceMove($this->y1, $this->x2, $this->actor),  // y1 under x2: a loop once both commit
        whileBlocked: fn (): array => collect(DB::select("SELECT DISTINCT OBJECT_NAME AS object, INDEX_NAME AS idx FROM performance_schema.data_locks WHERE LOCK_STATUS = 'WAITING' AND OBJECT_SCHEMA = DATABASE()"))->map(fn (object $row): string => "{$row->object}.{$row->idx}")->all(),
    );

    $ids = [$this->x1->id, $this->x2->id, $this->y1->id, $this->y2->id];

    expect(hierarchyRaceLoops($this->x1->id, $ids))->toBeFalse()
        ->and($race['blocked'])->toBeTrue()
        ->and($race['completed'])->toBeFalse()
        ->and($race['exception'])->toBe(DomainException::class)
        ->and($race['message'])->toContain('own reporting line')
        ->and(app(HierarchyClosure::class)->compare(TenantContext::current()->requireId()))->toBe(['loop_at' => null, 'missing' => [], 'wrong' => []]);
});

test('a move inside a longer transaction (the employee form) that read before waiting still decides on the committed move', function (): void {
    // EditEmployee wraps reassign() in its own transaction; any plain read before the lock wait fixes
    // the REPEATABLE READ snapshot, so the cycle check must not rely on that snapshot.
    $race = Race::run(
        holder: fn () => hierarchyRaceMove($this->x1, $this->y2, $this->actor),
        contender: fn () => DB::transaction(function (): void {
            DB::table('employee_hierarchy')->where('tenant_id', TenantContext::current()->requireId())->count();
            hierarchyRaceMove($this->y1, $this->x2, $this->actor);
        }),
        whileBlocked: fn (): array => collect(DB::select("SELECT DISTINCT OBJECT_NAME AS object, INDEX_NAME AS idx FROM performance_schema.data_locks WHERE LOCK_STATUS = 'WAITING' AND OBJECT_SCHEMA = DATABASE()"))->map(fn (object $row): string => "{$row->object}.{$row->idx}")->all(),
    );

    $ids = [$this->x1->id, $this->x2->id, $this->y1->id, $this->y2->id];

    expect(hierarchyRaceLoops($this->x1->id, $ids))->toBeFalse()
        ->and($race['blocked'])->toBeTrue()
        ->and($race['completed'])->toBeFalse()
        ->and($race['exception'])->toBe(DomainException::class)
        ->and(app(HierarchyClosure::class)->compare(TenantContext::current()->requireId()))->toBe(['loop_at' => null, 'missing' => [], 'wrong' => []]);
});
