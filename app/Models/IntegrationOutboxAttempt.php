<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One attempt to deliver an outbox event: HumIQ's HTTP status and its error code and message (never
 * the request, the payload or a document link).
 */
#[Fillable(['integration_outbox_id', 'attempt', 'response_status', 'error_code', 'error_message', 'retryable', 'duration_ms', 'attempted_at'])]
class IntegrationOutboxAttempt extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return [
            'retryable' => 'boolean',
            'attempted_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<IntegrationOutboxEvent, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(IntegrationOutboxEvent::class, 'integration_outbox_id');
    }
}
