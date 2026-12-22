<?php

namespace App\Services\Integrations\Humiq;

use App\Enums\DocumentStatus;
use App\Enums\HumiqEventType;
use App\Enums\HumiqHandoverStatus;
use App\Models\AuditLog;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\CandidateDocument;
use App\Models\HumiqHandover;
use App\Models\IntegrationConnection;
use App\Models\IntegrationDocumentTransfer;
use App\Models\IntegrationOutboxEvent;
use App\Services\HireSeparationService;
use App\Services\Integrations\Handlers\InvalidPayload;
use App\Services\Notices\HandoverNotices;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * HumIQ's acknowledgements of what RMS sent (contract 1.1 §6), applied on the queue from signed
 * webhooks (HumiqLifecycleHandler):
 *
 * - handover.on_hold: HumIQ parked an event; `reasons` [{code, action_by, message}] — `sender`: RMS
 *   must send it again with the value fixed (e.g. `missing`: a joining date to come); `humiq`: HR
 *   settles it in HumIQ and nothing is needed from RMS;
 * - handover.rejected: refused (`status: rejected`, `reason` = HumIQ's error code: RMS fixes it and
 *   sends a new event) or given up after retries (`status: given_up`: HumIQ's team was told);
 * - document.correction_requested: HR rejected a file RMS sent (`document` {id, type, file_name,
 *   sha256}, `correction`): the file is marked for a new upload — a candidate document becomes
 *   Rejected (so it is not sent again) with HR's note — and the correction shows on the hand-over.
 *
 * The outcome is kept on the event it is about (found by RMS's own event id) and, for the latest
 * candidate.handed_over of a hand-over, on the hand-over itself (status, who must act, reasons).
 * Applying the same acknowledgement again changes nothing; an older one than the last applied is
 * ignored. Acknowledgements carry references only — nothing personal is read from them.
 */
class HumiqAcknowledgements
{
    public function __construct(private readonly HandoverNotices $notices) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function onHold(IntegrationConnection $connection, array $data, string $type, Carbon $occurredAt): array
    {
        $reasons = collect(is_array($data['reasons'] ?? null) ? $data['reasons'] : [])
            ->filter(fn (mixed $reason): bool => is_array($reason) && self::text($reason['code'] ?? null, 60) !== null)
            ->map(fn (array $reason): array => [
                'code' => self::text($reason['code'], 60),
                'action_by' => ($reason['action_by'] ?? null) === 'sender' ? 'sender' : 'humiq',
                'message' => self::text($reason['message'] ?? null, 300),
            ])->values()->all();

        if ($reasons === []) {
            throw new InvalidPayload('handover.on_hold carries no reasons.');
        }

        return $this->outcome($connection, $data, $type, $occurredAt, 'on_hold', $reasons);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function rejected(IntegrationConnection $connection, array $data, string $type, Carbon $occurredAt): array
    {
        $givenUp = ($data['status'] ?? null) === 'given_up';
        $reasons = [[
            'code' => self::text($data['reason'] ?? null, 60) ?? 'processing_failed',
            'action_by' => $givenUp ? 'humiq' : 'sender',
            'message' => self::text($data['message'] ?? null, 300),
        ]];

        return $this->outcome($connection, $data, $type, $occurredAt, $givenUp ? 'given_up' : 'rejected', $reasons);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function correctionRequested(IntegrationConnection $connection, array $data, string $type, Carbon $occurredAt): array
    {
        $document = is_array($data['document'] ?? null) ? $data['document'] : throw new InvalidPayload('document.correction_requested carries no document.');
        $documentId = self::text($document['id'] ?? null, 64);
        $sha256 = is_string($document['sha256'] ?? null) && preg_match('/^[a-f0-9]{64}$/i', $document['sha256']) === 1 ? strtolower($document['sha256']) : null;

        if ($documentId === null && $sha256 === null) {
            throw new InvalidPayload('document.correction_requested names no document id or SHA-256.');
        }

        $correction = self::text($data['correction'] ?? null, 500) ?? 'HumIQ HR asked for a new copy of this document.';
        $transfers = $this->transfers($connection, $documentId, $sha256);

        if ($transfers->isEmpty()) {
            throw new DomainException('HumIQ asked for a corrected document RMS cannot find among the files it handed over ('.($documentId ?? substr((string) $sha256, 0, 12)).').');
        }

        $marked = DB::transaction(fn (): int => $this->markForCorrection($transfers, $correction, $occurredAt));

        $handover = $this->handoverFor($connection, $data, null);

        if ($handover !== null) {
            DB::transaction(function () use ($handover, $type, $occurredAt): void {
                HumiqHandover::query()->whereKey($handover->getKey())
                    ->where(fn ($query) => $query->whereNull('last_acknowledged_at')->orWhere('last_acknowledged_at', '<=', $occurredAt))
                    ->update(['last_acknowledgement' => $type, 'last_acknowledged_at' => $occurredAt, 'updated_at' => now()]);
            });
        }

        return ['outcome' => 'correction_requested', 'document' => $documentId ?? $transfers->first()->document_id, 'type' => $transfers->first()->document_type, 'marked_for_upload' => $marked, 'handover' => $handover?->reference];
    }

    /**
     * Records HR's correction on every transfer of the file and marks its source for a new upload:
     * a candidate document becomes Rejected with HR's note (audited); an offer letter or résumé
     * keeps its file and shows the correction on the hand-over. Returns the documents marked.
     *
     * @param  Collection<int, IntegrationDocumentTransfer>  $transfers
     */
    public function markForCorrection(Collection $transfers, string $correction, Carbon $occurredAt): int
    {
        IntegrationDocumentTransfer::query()->whereKey($transfers->modelKeys())
            ->where(fn ($query) => $query->whereNull('correction_requested_at')->orWhere('correction_requested_at', '<=', $occurredAt))
            ->update(['humiq_status' => 'rejected', 'correction' => $correction, 'correction_requested_at' => $occurredAt, 'updated_at' => now()]);

        $marked = 0;
        $documentIds = $transfers->where('source_type', IntegrationDocumentTransfer::SOURCE_CANDIDATE_DOCUMENT)->pluck('source_id')->unique();

        foreach (CandidateDocument::query()->whereKey($documentIds->all())->lockForUpdate()->get() as $document) {
            $note = 'HumIQ HR asked for a new copy: '.$correction;

            if ($document->status === DocumentStatus::Rejected && str_contains((string) $document->remarks, $note)) {
                continue;
            }

            $before = ['status' => $document->status?->value];
            $document->forceFill([
                'status' => DocumentStatus::Rejected,
                'remarks' => mb_substr(trim(((string) $document->remarks !== '' ? $document->remarks."\n" : '').$note), 0, 2000),
            ])->save();

            AuditLog::record($document, 'humiq_document_correction_requested', $before, [
                'status' => DocumentStatus::Rejected->value,
                'document_id' => $transfers->firstWhere('source_id', $document->id)?->document_id,
                'correction' => $correction,
            ]);
            $marked++;
        }

        if ($transfers->isNotEmpty()) {
            $this->notices->documentCorrection($transfers->first(), $correction);
        }

        return $marked;
    }

    /**
     * The hand-over an acknowledgement is about: the one whose candidate.handed_over event it names,
     * else the one with its `handover_reference`, else (for a document correction) its application.
     *
     * @param  array<string, mixed>  $data
     */
    public function handoverFor(IntegrationConnection $connection, array $data, ?IntegrationOutboxEvent $event): ?HumiqHandover
    {
        $query = fn () => HumiqHandover::query()->where('integration_connection_id', $connection->id);

        if ($event !== null) {
            return $event->aggregate_type === 'handover' ? $query()->whereKey($event->aggregate_id)->first() : null;
        }

        if (($reference = self::text($data['handover_reference'] ?? null, 40)) !== null) {
            return $query()->where('reference', $reference)->first();
        }

        $application = self::text($data['application_id'] ?? null, 64);
        $applicationId = $application !== null ? CandidateApplication::query()->where('application_code', $application)->value('id') : null;

        return $applicationId !== null ? $query()->where('candidate_application_id', $applicationId)->first() : null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<array{code: string, action_by: string, message: string|null}>  $reasons
     * @return array<string, mixed>
     */
    private function outcome(IntegrationConnection $connection, array $data, string $type, Carbon $occurredAt, string $outcome, array $reasons): array
    {
        $eventId = self::text($data['event_id'] ?? null, 64);
        /** @var IntegrationOutboxEvent|null $event */
        $event = $eventId !== null ? IntegrationOutboxEvent::query()->where('integration_connection_id', $connection->id)->where('event_id', $eventId)->first() : null;
        $application = self::text($data['application_id'] ?? null, 64);

        if ($event !== null && $application !== null && $event->application_reference !== null && $event->application_reference !== $application) {
            throw new InvalidPayload('The acknowledgement names an RMS event of another application.');
        }

        $handover = $this->handoverFor($connection, $data, $event);

        if ($event === null && $handover === null) {
            throw new InvalidPayload('No RMS event or hand-over matches the references on this acknowledgement.');
        }

        $actionBy = collect($reasons)->contains('action_by', 'sender') ? 'sender' : 'humiq';

        $applied = DB::transaction(function () use ($event, $handover, $type, $occurredAt, $outcome, $reasons, $actionBy): bool {
            if ($event !== null) {
                IntegrationOutboxEvent::query()->whereKey($event->getKey())
                    ->where(fn ($query) => $query->whereNull('humiq_outcome_at')->orWhere('humiq_outcome_at', '<=', $occurredAt))
                    ->update(['humiq_outcome' => $outcome, 'humiq_reasons' => json_encode($reasons), 'humiq_outcome_at' => $occurredAt, 'updated_at' => now()]);
            }

            // Only the latest send of a hand-over decides its state: an acknowledgement of a send RMS has since replaced is history.
            if ($handover === null || ($event !== null && (int) $handover->outbox_event_id !== (int) $event->getKey())) {
                return false;
            }

            /** @var HumiqHandover $locked */
            $locked = HumiqHandover::query()->whereKey($handover->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->status->isOpen() || ($locked->last_acknowledged_at !== null && $occurredAt->lt($locked->last_acknowledged_at))) {
                return false;
            }

            $status = $outcome === 'on_hold' ? HumiqHandoverStatus::OnHold : HumiqHandoverStatus::Rejected;
            $before = ['status' => $locked->status->value, 'action_by' => $locked->action_by];

            // == on the reasons: MySQL gives the keys of stored JSON back in its own order, which === would take for a change.
            if ($locked->status === $status && $locked->reasons == $reasons && $locked->last_acknowledgement === $type) {
                return false;
            }

            $locked->forceFill([
                'status' => $status,
                'action_by' => $actionBy,
                'reasons' => $reasons,
                'last_acknowledgement' => $type,
                'last_acknowledged_at' => $occurredAt,
            ])->save();

            $candidate = Candidate::query()->withTrashed()->find($locked->candidate_id);

            if ($candidate !== null) {
                AuditLog::record($candidate, $status === HumiqHandoverStatus::OnHold ? 'humiq_handover_on_hold' : 'humiq_handover_rejected', $before, [
                    'reference' => $locked->reference, 'status' => $status->value, 'outcome' => $outcome, 'action_by' => $actionBy,
                    'reasons' => array_map(fn (array $reason): string => $reason['code'], $reasons),
                ]);
            }

            $this->notices->stopped($locked);

            return true;
        });

        // Contract 1.4: a separation HumIQ refused waits for nothing more; whoever raised it may raise it again.
        if ($event?->event_type === HumiqEventType::SeparationRaised && $outcome !== 'on_hold') {
            app(HireSeparationService::class)->notReceivedByHumiq($event, collect($reasons)->pluck('message')->filter()->first());
        }

        return ['outcome' => $outcome, 'event_id' => $event?->event_id ?? $eventId, 'handover' => $handover?->reference, 'action_by' => $actionBy, 'applied_to_handover' => $applied];
    }

    /**
     * The transfers of this connection's events that carried the file: by RMS's document id, else
     * (a file sent before documents had ids) by its SHA-256.
     *
     * @return Collection<int, IntegrationDocumentTransfer>
     */
    private function transfers(IntegrationConnection $connection, ?string $documentId, ?string $sha256): Collection
    {
        $events = IntegrationOutboxEvent::query()->where('integration_connection_id', $connection->id)->select('id');
        $query = fn () => IntegrationDocumentTransfer::query()->whereIn('integration_outbox_id', $events);
        $byId = $documentId !== null ? $query()->where('document_id', $documentId)->get() : collect();

        return $byId->isNotEmpty() || $sha256 === null ? $byId : $query()->where('sha256', $sha256)->get();
    }

    private static function text(mixed $value, int $limit): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? mb_substr(trim((string) $value), 0, $limit) : null;
    }
}
