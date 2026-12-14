<?php

namespace App\Models;

use App\Enums\HumiqEventType;
use App\Enums\IntegrationOutboxStatus;
use App\Models\Concerns\BelongsToTenant;
use Database\Factories\IntegrationOutboxEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One committed recruitment change waiting to reach (or delivered to) HumIQ: written in the same
 * transaction as the change (HumiqOutbox), sent by DeliverHumiqEvent (HumiqDelivery). The event id is
 * fixed at creation and sent unchanged on every attempt (HumIQ's idempotency key). The payload holds
 * personal data, so it is encrypted at rest, hidden from serialisation and purged after
 * humiq.payload_retention_days once the event is finished; the metadata stays as the audit trail.
 */
#[Table('integration_outbox')]
#[Fillable([
    'integration_connection_id', 'event_id', 'event_type', 'aggregate_type', 'aggregate_id', 'ordering_key',
    'candidate_id', 'candidate_application_id', 'offer_id', 'candidate_reference', 'application_reference',
    'payload', 'documents_expire_at', 'occurred_at', 'status', 'next_retry_at',
])]
#[Hidden(['payload'])]
class IntegrationOutboxEvent extends Model
{
    /** @use HasFactory<IntegrationOutboxEventFactory> */
    use BelongsToTenant, HasFactory;

    protected function casts(): array
    {
        return [
            'event_type' => HumiqEventType::class,
            'status' => IntegrationOutboxStatus::class,
            'payload' => 'encrypted:array',
            'payload_purged_at' => 'datetime',
            'documents_expire_at' => 'datetime',
            'occurred_at' => 'datetime',
            'next_retry_at' => 'datetime',
            'claimed_until' => 'datetime',
            'last_attempted_at' => 'datetime',
            'delivered_at' => 'datetime',
            'failed_at' => 'datetime',
            'dismissed_at' => 'datetime',
            'humiq_reasons' => 'array',
            'humiq_outcome_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<IntegrationConnection, $this>
     */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(IntegrationConnection::class, 'integration_connection_id');
    }

    /**
     * Every send of this event, oldest first. Attempt numbers can repeat: a manual retry starts the
     * count again, and an answer that HumIQ is paused does not spend the attempt.
     *
     * @return HasMany<IntegrationOutboxAttempt, $this>
     */
    public function attemptHistory(): HasMany
    {
        return $this->hasMany(IntegrationOutboxAttempt::class, 'integration_outbox_id')->orderBy('id');
    }

    /**
     * @return HasMany<IntegrationDocumentTransfer, $this>
     */
    public function documentTransfers(): HasMany
    {
        return $this->hasMany(IntegrationDocumentTransfer::class, 'integration_outbox_id');
    }

    /**
     * An earlier event of the same candidate on the same connection that is not yet delivered or
     * dismissed: this one waits for it (events of one candidate reach HumIQ in order).
     */
    public function waitsForEarlierEvent(): bool
    {
        return self::query()
            ->where('integration_connection_id', $this->integration_connection_id)
            ->where('ordering_key', $this->ordering_key)
            ->where('id', '<', $this->getKey())
            ->whereIn('status', IntegrationOutboxStatus::blockingValues())
            ->exists();
    }
}
