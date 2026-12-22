<?php

namespace App\Models;

use App\Enums\SalaryApprover;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Services\SalaryApprovals\SalaryApprovalLevels;
use Database\Factories\SalaryApprovalLevelFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One level a salary goes through before it may be offered: who approves there, and after which other levels. Set by the
 * client's administrator and saved through SalaryApprovalLevels. While a client has none, salaries need no approval. A
 * request on its way keeps its levels, so one taken away is only soft deleted; who approves at a level is read live, so a
 * replacement decides on what is already waiting there.
 */
#[Fillable(['position', 'name', 'approver', 'user_ids', 'role_key'])]
class SalaryApprovalLevel extends Model
{
    /** @use HasFactory<SalaryApprovalLevelFactory> */
    use Auditable, BelongsToTenant, HasFactory, SoftDeletes;

    protected static function booted(): void
    {
        static::saved(fn () => app(SalaryApprovalLevels::class)->forget());
        static::deleted(fn () => app(SalaryApprovalLevels::class)->forget());
    }

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'approver' => SalaryApprover::class,
            'user_ids' => 'array',
        ];
    }
}
