<?php

namespace App\Services\Identity;

use Illuminate\Support\Facades\DB;

/**
 * The employee_hierarchy closure a tenant should have, computed from employees.reports_to_id — the
 * rows EmployeeObserver writes, soft-deleted employees included (their rows stay on purpose) — and
 * how the stored rows differ from it. Read-only: identity:audit reports the difference and
 * ProductionBaselineSeeder repairs it.
 */
class HierarchyClosure
{
    /**
     * Keys of missing and wrong are "ancestor_id:descendant_id"; missing maps to the expected depth.
     * When a reporting line loops, loop_at names the employee whose line loops and nothing is compared.
     *
     * @return array{loop_at: ?int, missing: array<string, int>, wrong: list<string>}
     */
    public function compare(int $tenantId): array
    {
        $managerOf = DB::table('employees')->where('tenant_id', $tenantId)->pluck('reports_to_id', 'id')
            ->mapWithKeys(fn (mixed $managerId, mixed $employeeId): array => [(int) $employeeId => $managerId === null ? null : (int) $managerId])
            ->all();

        $expected = [];

        foreach (array_keys($managerOf) as $employeeId) {
            $ancestorId = $employeeId;
            $depth = 0;

            while ($ancestorId !== null) {
                if ($depth > count($managerOf)) {
                    return ['loop_at' => $employeeId, 'missing' => [], 'wrong' => []];
                }

                $expected["{$ancestorId}:{$employeeId}"] = $depth;
                $managerId = $managerOf[$ancestorId];
                $ancestorId = $managerId !== null && array_key_exists($managerId, $managerOf) ? $managerId : null;
                $depth++;
            }
        }

        $actual = DB::table('employee_hierarchy')->where('tenant_id', $tenantId)->get(['ancestor_id', 'descendant_id', 'depth'])
            ->mapWithKeys(fn (object $row): array => ["{$row->ancestor_id}:{$row->descendant_id}" => (int) $row->depth])
            ->all();

        return [
            'loop_at' => null,
            'missing' => array_diff_assoc($expected, $actual),
            'wrong' => array_keys(array_diff_assoc($actual, $expected)),
        ];
    }
}
