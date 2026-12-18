<?php

namespace App\Models;

use App\Enums\HumiqHandoverStatus;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * RMS's formal hand-over of an accepted offer to HumIQ (contract 1.1): its reference (HO-…) — the
 * `handover.reference` HumIQ keeps — who in RMS approved it and when, when RMS's own preboarding was
 * complete, and what HumIQ reported back (acknowledgements, reconciliation). Written only by
 * HumiqHandovers (approval, sending), HumiqAcknowledgements (signed webhooks) and
 * HumiqReconciliation (the authenticated status endpoint). One per application per connection.
 * HumIQ never learns who approved it: that stays here and in the audit trail.
 */
#[Fillable([
    'integration_connection_id', 'reference', 'candidate_id', 'candidate_application_id', 'offer_id', 'candidate_joining_id', 'outbox_event_id',
    'status', 'action_by', 'reasons', 'handed_over_at', 'preboarding_completed_at', 'approved_by', 'times_sent',
    'last_acknowledgement', 'last_acknowledged_at', 'humiq_status', 'humiq_employee_code', 'humiq_readiness',
    'reconciled_at', 'next_reconcile_at', 'reconcile_error', 'closed_at',
])]
class HumiqHandover extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return [
            'status' => HumiqHandoverStatus::class,
            'reasons' => 'array',
            'humiq_readiness' => 'array',
            'handed_over_at' => 'datetime',
            'preboarding_completed_at' => 'datetime',
            'last_acknowledged_at' => 'datetime',
            'reconciled_at' => 'datetime',
            'next_reconcile_at' => 'datetime',
            'closed_at' => 'datetime',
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
     * @return BelongsTo<Candidate, $this>
     */
    public function candidate(): BelongsTo
    {
        return $this->belongsTo(Candidate::class)->withTrashed();
    }

    /**
     * @return BelongsTo<CandidateApplication, $this>
     */
    public function candidateApplication(): BelongsTo
    {
        return $this->belongsTo(CandidateApplication::class);
    }

    /**
     * @return BelongsTo<Offer, $this>
     */
    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }

    /**
     * @return BelongsTo<CandidateJoining, $this>
     */
    public function joining(): BelongsTo
    {
        return $this->belongsTo(CandidateJoining::class, 'candidate_joining_id');
    }

    /**
     * The latest candidate.handed_over event sent for this hand-over.
     *
     * @return BelongsTo<IntegrationOutboxEvent, $this>
     */
    public function outboxEvent(): BelongsTo
    {
        return $this->belongsTo(IntegrationOutboxEvent::class, 'outbox_event_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * HumIQ's reasons in one line each: "who acts — code: message".
     *
     * @return list<string>
     */
    public function reasonLines(): array
    {
        return array_values(array_map(fn (array $reason): string => (($reason['action_by'] ?? null) === 'sender' ? 'RMS must act' : 'Waiting on HumIQ HR')
            .' — '.($reason['code'] ?? 'unknown').(filled($reason['message'] ?? null) ? ': '.$reason['message'] : ''), array_filter((array) $this->reasons, 'is_array')));
    }
}
