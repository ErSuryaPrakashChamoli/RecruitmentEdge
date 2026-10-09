<?php

use App\Models\Employee;
use Illuminate\Support\Facades\DB;

/*
 * Organisation configurability §1.4.4 / Client #1 PB-7: identity:audit compares the whole
 * employee_hierarchy closure (self links and every depth) with employees.reports_to_id, not only the
 * direct links, and reports a loop. It stays read-only.
 */
beforeEach(function (): void {
    $this->chro = Employee::factory()->create();
    $this->vp = Employee::factory()->reportingTo($this->chro)->create();
    $this->recruiter = Employee::factory()->reportingTo($this->vp)->create();
    $this->outsider = Employee::factory()->create();
});

/**
 * @return list<string> the write statements run by $callback
 */
function identityAuditHierarchyWrites(Closure $callback): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $callback();

    return collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql): bool => preg_match('/^\s*(insert|update|delete)/i', $sql) === 1)->values()->all();
}

test('identity:audit finds a missing deeper link and a wrong link that the direct-link checks cannot see, and writes nothing', function (): void {
    // The direct links stay correct: only the depth-2 link and an extra depth-2 link are wrong.
    DB::table('employee_hierarchy')->where('tenant_id', $this->tenant->id)->where('ancestor_id', $this->chro->id)->where('descendant_id', $this->recruiter->id)->delete();
    DB::table('employee_hierarchy')->insert(['tenant_id' => $this->tenant->id, 'ancestor_id' => $this->outsider->id, 'descendant_id' => $this->recruiter->id, 'depth' => 2, 'created_at' => now()]);

    $writes = identityAuditHierarchyWrites(fn () => $this->artisan('identity:audit')
        ->expectsOutputToContain('closure_missing_links')
        ->expectsOutputToContain('closure_wrong_links')
        ->doesntExpectOutputToContain('closure_out_of_sync')
        ->assertFailed());

    expect($writes)->toBe([]);
});

test('identity:audit reports a missing self link', function (): void {
    DB::table('employee_hierarchy')->where('tenant_id', $this->tenant->id)->where('ancestor_id', $this->outsider->id)->where('descendant_id', $this->outsider->id)->delete();

    $this->artisan('identity:audit')->expectsOutputToContain('closure_missing_links')->assertFailed();
});

test('identity:audit reports a reporting line that loops instead of comparing the closure', function (): void {
    DB::table('employees')->where('tenant_id', $this->tenant->id)->where('id', $this->chro->id)->update(['reports_to_id' => $this->recruiter->id]);

    $this->artisan('identity:audit')
        ->expectsOutputToContain('hierarchy_loop')
        ->doesntExpectOutputToContain('closure_missing_links')
        ->assertFailed();
});

test('a closure in line with the reporting lines raises no closure finding', function (): void {
    $this->artisan('identity:audit')
        ->doesntExpectOutputToContain('closure_missing_links')
        ->doesntExpectOutputToContain('closure_wrong_links')
        ->doesntExpectOutputToContain('hierarchy_loop');
});
