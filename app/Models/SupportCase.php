<?php

namespace App\Models;

use App\Enums\SupportCaseStatus;
use App\Enums\SupportModule;
use App\Enums\SupportSeverity;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Programme PB-015: a support case — a platform record about a tenant (or the platform), never
 * tenant data and never tenant-scoped. Changed only through SupportCaseService; its history is the
 * platform audit. Never deleted.
 */
#[Fillable(['tenant_id', 'title', 'module', 'severity', 'status', 'reporter', 'description', 'reproduction_steps', 'opened_by'])]
class SupportCase extends Model
{
    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('A support case is never deleted: close it.'));
    }

    protected function casts(): array
    {
        return [
            'module' => SupportModule::class,
            'severity' => SupportSeverity::class,
            'status' => SupportCaseStatus::class,
            'verified_at' => 'datetime',
            'resolved_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function opener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function reference(): string
    {
        return 'SC-'.str_pad((string) $this->getKey(), 5, '0', STR_PAD_LEFT);
    }
}
