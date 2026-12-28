<?php

namespace App\Services\Integrations\Humiq;

use App\Models\AuditLog;
use App\Models\Candidate;
use App\Models\Employee;
use App\Models\HumiqEmployeeLink;
use App\Services\Lifecycle\RowLock;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The employee code of a hire is HumIQ's: made there when its HR marks the person as joined, and changed only there. RMS
 * takes it from employee.joined and from the daily read (HumiqReconciliation), and never makes one.
 */
class HumiqEmployeeCodes
{
    /**
     * Gives the linked employee the code HumIQ has now, audited; the RMS login made from the candidate, if there is one,
     * carries the same code.
     *
     * @throws DomainException when another candidate still holds the code in RMS (HumIQ moved it between two people)
     */
    public function follow(HumiqEmployeeLink $link, string $code): void
    {
        try {
            DB::transaction(function () use ($link, $code): void {
                RowLock::key(Candidate::class, (int) $link->candidate_id);
                $link->refresh();
                $before = $link->humiq_employee_code;

                if ($before === $code) {
                    return;
                }

                $link->update(['humiq_employee_code' => $code]);
                AuditLog::record(Candidate::query()->withTrashed()->findOrFail($link->candidate_id), 'humiq_employee_code_changed', ['employee_code' => $before], ['employee_code' => $code]);

                $employee = Employee::withTrashed()->where('candidate_id', $link->candidate_id)->where('employee_code', $before)->first();

                if ($employee !== null && ! Employee::withTrashed()->where('employee_code', $code)->exists()) {
                    $employee->update(['employee_code' => $code]);
                }
            });
        } catch (UniqueConstraintViolationException) {
            throw new DomainException("HumIQ's employee code {$code} still belongs to another candidate in RMS. Update that candidate from HumIQ first.");
        }
    }
}
