<?php

namespace App\Models;

use App\Enums\SalaryApprovalStepStatus;
use App\Models\Casts\StoredJson;
use App\Models\Concerns\BelongsToTenant;
use App\Services\SalaryApprovals\OfferedSalary;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One level of a request to approve a salary: who decided there, when, what they said and, where they changed it, the
 * salary from then on. The levels are decided one after the other, in the order of `position`.
 */
#[Fillable(['salary_approval_id', 'level_id', 'position', 'name', 'status', 'changed_salary', 'remarks', 'decided_by', 'decided_at'])]
class SalaryApprovalStep extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'status' => SalaryApprovalStepStatus::class,
            'changed_salary' => StoredJson::class,
            'decided_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<SalaryApproval, $this>
     */
    public function approval(): BelongsTo
    {
        return $this->belongsTo(SalaryApproval::class, 'salary_approval_id');
    }

    /**
     * Still there when the administrator has taken the level away meanwhile.
     *
     * @return BelongsTo<SalaryApprovalLevel, $this>
     */
    public function level(): BelongsTo
    {
        return $this->belongsTo(SalaryApprovalLevel::class, 'level_id')->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /**
     * The salary this level changed it to, or null when it agreed to it as it was.
     */
    public function changedTo(): ?OfferedSalary
    {
        return $this->changed_salary !== null ? OfferedSalary::fromArray($this->changed_salary) : null;
    }
}
