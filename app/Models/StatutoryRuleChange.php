<?php

namespace App\Models;

use App\Models\Casts\StoredJson;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use Database\Factories\StatutoryRuleChangeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A statutory rule as it stands from a date, recorded by the client's administrator when a law changed. It goes on top of
 * the rules the release ships (Salary\StatutoryRules). Written by Salary\StatutoryRuleChanges only.
 */
#[Fillable(['code', 'state', 'effective_from', 'parameters', 'source', 'created_by'])]
class StatutoryRuleChange extends Model
{
    /** @use HasFactory<StatutoryRuleChangeFactory> */
    use Auditable, BelongsToTenant, HasFactory;

    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'parameters' => StoredJson::class,
        ];
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'created_by');
    }
}
