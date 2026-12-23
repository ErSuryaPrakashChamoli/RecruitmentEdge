<?php

namespace App\Services\Integrations\Humiq;

use App\Enums\ConnectionStatus;
use App\Enums\HumiqEventType;
use App\Enums\IntegrationOutboxStatus;
use App\Jobs\DeliverHumiqEvent;
use App\Models\AuditLog;
use App\Models\IntegrationConnection;
use App\Models\IntegrationOutboxAttempt;
use App\Models\IntegrationOutboxEvent;
use App\Services\HireSeparationService;
use App\Services\Integrations\Connections\HumiqConnection;
use App\Services\Notices\HandoverNotices;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Sends one outbox event to HumIQ.
 *
 * 1. Wait, without claiming or counting an attempt, while the connection is switched off (events
 *    recorded meanwhile are held, then queued when it is switched on) or an earlier event of the
 *    same candidate is not yet delivered or dismissed (one candidate's events reach HumIQ in commit
 *    order). The earlier event's delivery releases this one.
 * 2. Claim: one conditional update moves a due Pending/Retrying event to Processing and counts the
 *    attempt — a duplicate job, the sweep and a manual retry never send the same attempt twice.
 * 3. The first attempt fixes the document links' expiry (humiq.documents.link_hours from now); every
 *    later attempt sends the identical body, with the same event id as the Idempotency-Key.
 * 4. POST outside any transaction (HumiqClient). Then record the attempt and decide:
 *    - 200/201/202 (or HumIQ replaying its stored outcome) → Delivered, HumIQ's event id kept;
 *    - no answer, 429 or 5xx → Retrying after min(cap, 2^(n-1)) minutes (1, 2, 4, 8 … 60) — for a
 *      429 never before its Retry-After (up to the cap) — Failed after humiq.delivery.max_attempts;
 *    - 409 integration_inactive (HumIQ paused its side of the connection) → Retrying for as long as
 *      HumIQ stays paused, the n-th such answer waiting min(cap, 2^(n-1)) minutes, without spending
 *      one of the event's attempts. HumIQ stored nothing, so when no earlier attempt can have reached
 *      it the document links are fixed afresh on the next send (a long pause outlives them);
 *    - any other answer (401, 403, 404, 409 idempotency_conflict, 422 …) → Failed at once, HumIQ's
 *      code and message kept.
 *    A failed event is audited, stays on the HumIQ page with Retry / Dismiss, and holds back the
 *    candidate's later events until it is retried successfully or dismissed.
 */
class HumiqDelivery
{
    /**
     * The attempt-history code of a send whose worker stopped before HumIQ's answer was recorded.
     */
    public const string WORKER_LOST = 'worker_lost';

    private const string WORKER_LOST_MESSAGE = 'The worker stopped while sending this event.';

    public function __construct(
        private readonly HumiqClient $client,
        private readonly HumiqDocuments $documents,
        private readonly HandoverNotices $notices,
    ) {}

    public function deliver(int $eventId): string
    {
        /** @var IntegrationOutboxEvent|null $event */
        $event = IntegrationOutboxEvent::query()->find($eventId);

        if ($event === null || ! in_array($event->status, [IntegrationOutboxStatus::Pending, IntegrationOutboxStatus::Retrying], true) || $event->next_retry_at?->isFuture()) {
            return 'not due';
        }

        $connection = IntegrationConnection::query()->find($event->integration_connection_id);

        if ($connection === null || $connection->type !== HumiqConnection::KEY || $connection->status !== ConnectionStatus::Active) {
            return 'paused';
        }

        if ($event->waitsForEarlierEvent()) {
            return 'waiting';
        }

        $claimed = IntegrationOutboxEvent::query()->whereKey($eventId)
            ->whereIn('status', [IntegrationOutboxStatus::Pending->value, IntegrationOutboxStatus::Retrying->value])
            ->where(fn ($query) => $query->whereNull('next_retry_at')->orWhere('next_retry_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('claimed_until')->orWhere('claimed_until', '<', now()))
            ->update([
                'status' => IntegrationOutboxStatus::Processing->value,
                'claimed_until' => now()->addSeconds((int) config('humiq.delivery.claim_seconds', 120)),
                'attempts' => DB::raw('attempts + 1'),
                'last_attempted_at' => now(),
                'updated_at' => now(),
            ]);

        if ($claimed !== 1) {
            return 'not due';
        }

        $event->refresh();

        if ($event->payload === null) {
            return $this->finish($event, $connection, HumiqResponse::refusedLocally('payload_purged', 'The event\'s data was purged; it cannot be sent.'));
        }

        $this->fixDocumentLinks($event);

        $body = (string) json_encode([
            'event_id' => $event->event_id,
            'event_type' => $event->event_type->value,
            'occurred_at' => $event->occurred_at->toIso8601String(),
            'data' => [...$event->payload, 'documents' => $this->documents->forPayload($event)],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $this->finish($event, $connection, $this->client->send($connection, $body, $event->event_id));
    }

    /**
     * Queues the candidate's next waiting event once $event no longer holds them back.
     */
    public static function releaseNext(IntegrationOutboxEvent $event): void
    {
        $next = IntegrationOutboxEvent::query()
            ->where('integration_connection_id', $event->integration_connection_id)
            ->where('ordering_key', $event->ordering_key)
            ->where('id', '>', $event->getKey())
            ->whereIn('status', [IntegrationOutboxStatus::Pending->value, IntegrationOutboxStatus::Retrying->value])
            ->orderBy('id')
            ->value('id');

        if ($next !== null) {
            DeliverHumiqEvent::dispatch((int) $next);
        }
    }

    /**
     * Queues every due event of the current tenant's switched-on connection (oldest first); ordering
     * is re-checked on delivery. Events held by a switched-off connection are queued when it is
     * switched on (HumiqConnectionService::enable), not on every sweep.
     */
    public static function dispatchDue(int $limit = 500): int
    {
        $due = IntegrationOutboxEvent::query()
            ->whereIn('status', [IntegrationOutboxStatus::Pending->value, IntegrationOutboxStatus::Retrying->value])
            ->where(fn ($query) => $query->whereNull('next_retry_at')->orWhere('next_retry_at', '<=', now()))
            ->whereIn('integration_connection_id', IntegrationConnection::query()->where('type', HumiqConnection::KEY)->where('status', ConnectionStatus::Active->value)->select('id'))
            ->orderBy('id')->limit($limit)->pluck('id');

        foreach ($due as $id) {
            DeliverHumiqEvent::dispatch((int) $id);
        }

        return $due->count();
    }

    /**
     * Events whose worker stopped while sending (claim expired) go back to Retrying at once — the
     * resend carries the same event id, so HumIQ applies it once — or fail when that was the last attempt.
     * The lost send is kept in the attempt history as worker_lost: HumIQ may have stored it, so a later
     * paused answer must not renew the document links (mayBeStoredByHumiq).
     */
    public static function recoverStalled(): int
    {
        $maxAttempts = (int) config('humiq.delivery.max_attempts', 10);
        $stalledEvents = IntegrationOutboxEvent::query()
            ->where('status', IntegrationOutboxStatus::Processing->value)->where('claimed_until', '<', now())
            ->orderBy('id')->get(['id', 'attempts', 'last_attempted_at']);

        $recovered = 0;

        foreach ($stalledEvents as $event) {
            $recovered += DB::transaction(function () use ($event, $maxAttempts): int {
                $wasLastAttempt = (int) $event->attempts >= $maxAttempts;

                $released = IntegrationOutboxEvent::query()->whereKey($event->getKey())
                    ->where('status', IntegrationOutboxStatus::Processing->value)->where('claimed_until', '<', now())
                    ->update([
                        'claimed_until' => null,
                        'last_error_code' => self::WORKER_LOST,
                        'last_error_message' => self::WORKER_LOST_MESSAGE,
                        'updated_at' => now(),
                        ...($wasLastAttempt
                            ? ['status' => IntegrationOutboxStatus::Failed->value, 'failed_at' => now()]
                            : ['status' => IntegrationOutboxStatus::Retrying->value, 'next_retry_at' => now()]),
                    ]);

                if ($released !== 1) {
                    return 0;
                }

                IntegrationOutboxAttempt::query()->create([
                    'integration_outbox_id' => $event->getKey(),
                    'attempt' => (int) $event->attempts,
                    'error_code' => self::WORKER_LOST,
                    'error_message' => self::WORKER_LOST_MESSAGE,
                    'retryable' => ! $wasLastAttempt,
                    'attempted_at' => $event->last_attempted_at ?? now(),
                ]);

                if ($wasLastAttempt) {
                    app(HandoverNotices::class)->sendFailed(IntegrationOutboxEvent::query()->findOrFail($event->getKey()));
                }

                return 1;
            });
        }

        return $recovered;
    }

    /**
     * Drops the (encrypted) data of events delivered or dismissed more than humiq.payload_retention_days
     * ago; the row, its attempts and its document transfers stay as the integration history.
     */
    public static function purgePayloads(): int
    {
        $cutoff = now()->subDays((int) config('humiq.payload_retention_days', 30));

        return IntegrationOutboxEvent::query()->whereNull('payload_purged_at')
            ->where(fn ($query) => $query->where(fn ($delivered) => $delivered->where('status', IntegrationOutboxStatus::Delivered->value)->where('delivered_at', '<', $cutoff))
                ->orWhere(fn ($dismissed) => $dismissed->where('status', IntegrationOutboxStatus::Dismissed->value)->where('dismissed_at', '<', $cutoff)))
            ->update(['payload' => null, 'payload_purged_at' => now(), 'updated_at' => now()]);
    }

    /**
     * Retry n (after the n-th failed attempt) waits min(cap, 2^(n-1)) minutes.
     */
    public static function backoffMinutes(int $attempts): int
    {
        return (int) min((int) config('humiq.delivery.backoff_cap_minutes', 60), 2 ** max(0, $attempts - 1));
    }

    private function fixDocumentLinks(IntegrationOutboxEvent $event): void
    {
        if ($event->documents_expire_at !== null || ! $event->documentTransfers()->exists()) {
            return;
        }

        $expiresAt = HumiqDocuments::linkExpiry();
        $event->forceFill(['documents_expire_at' => $expiresAt])->save();
        $event->documentTransfers()->update(['expires_at' => $expiresAt, 'updated_at' => now()]);
    }

    private function finish(IntegrationOutboxEvent $event, IntegrationConnection $connection, HumiqResponse $response): string
    {
        $attempts = (int) $event->attempts;
        $paused = $response->receiverPaused();
        $retrying = ! $response->accepted() && $response->retryable() && ($paused || $attempts < (int) config('humiq.delivery.max_attempts', 10));

        $outcome = match (true) {
            $response->accepted() => IntegrationOutboxStatus::Delivered,
            $retrying => IntegrationOutboxStatus::Retrying,
            default => IntegrationOutboxStatus::Failed,
        };

        $next = match (true) {
            ! $retrying => null,
            $paused => now()->addMinutes(self::backoffMinutes($event->attemptHistory()->where('error_code', HumiqResponse::RECEIVER_PAUSED)->count() + 1)),
            // 429: never before HumIQ's Retry-After (capped at the backoff cap).
            default => now()->addSeconds(max(self::backoffMinutes($attempts) * 60, min((int) $response->retryAfterSeconds, (int) config('humiq.delivery.backoff_cap_minutes', 60) * 60))),
        };
        $renewLinks = $paused && $event->documents_expire_at !== null && ! $this->mayBeStoredByHumiq($event);

        DB::transaction(function () use ($event, $connection, $response, $outcome, $next, $attempts, $paused, $renewLinks): void {
            IntegrationOutboxAttempt::query()->create([
                'integration_outbox_id' => $event->getKey(),
                'attempt' => $attempts,
                'response_status' => $response->status,
                'error_code' => $response->code,
                'error_message' => $response->message,
                'retryable' => ! $response->accepted() && $response->retryable(),
                'duration_ms' => $response->durationMs,
                'attempted_at' => now(),
            ]);

            IntegrationOutboxEvent::query()->whereKey($event->getKey())->where('status', IntegrationOutboxStatus::Processing->value)->update([
                'status' => $outcome->value,
                'claimed_until' => null,
                'next_retry_at' => $next,
                'last_response_status' => $response->status,
                'last_error_code' => $response->code,
                'last_error_message' => $response->message,
                ...($paused ? ['attempts' => $attempts - 1] : []),
                ...($renewLinks ? ['documents_expire_at' => null] : []),
                ...($outcome === IntegrationOutboxStatus::Delivered ? ['delivered_at' => now(), 'humiq_event_id' => $response->humiqEventId(), 'humiq_status' => $response->humiqStatus()] : []),
                'failed_at' => $outcome === IntegrationOutboxStatus::Failed ? now() : null,
                'updated_at' => now(),
            ]);

            IntegrationConnection::query()->whereKey($connection->getKey())->update($outcome === IntegrationOutboxStatus::Delivered
                ? ['last_delivered_at' => now(), 'last_connected_at' => now(), 'consecutive_failures' => 0, 'updated_at' => now()]
                : ['last_failure_at' => now(), 'last_error' => mb_substr((string) $response->message, 0, 255), 'consecutive_failures' => DB::raw('consecutive_failures + 1'), 'updated_at' => now()]);

            if ($outcome === IntegrationOutboxStatus::Failed) {
                AuditLog::record($event, 'humiq_event_failed', null, ['event_id' => $event->event_id, 'event_type' => $event->event_type->value, 'attempts' => $attempts, 'status' => $response->status, 'code' => $response->code]);
                $this->notices->sendFailed($event);

                // Contract 1.4: a separation HumIQ never took waits for nothing more; whoever raised it may raise it again.
                if ($event->event_type === HumiqEventType::SeparationRaised) {
                    DB::afterCommit(fn () => app(HireSeparationService::class)->notReceivedByHumiq($event, $response->message));
                }
            }
        });

        if ($next !== null) {
            DB::afterCommit(function () use ($event, $next): void {
                DeliverHumiqEvent::dispatch((int) $event->getKey())->delay($next);
            });
        }

        if ($outcome === IntegrationOutboxStatus::Delivered) {
            DB::afterCommit(fn () => self::releaseNext($event));

            if ($event->event_type === HumiqEventType::CandidateHandedOver) {
                HumiqReconciliation::readBackAfterResend($event);
            }
        }

        Log::log($outcome === IntegrationOutboxStatus::Delivered ? 'info' : 'warning', 'humiq.delivery', [
            'outbox_id' => $event->getKey(), 'event_type' => $event->event_type->value, 'outcome' => $outcome->value, 'status' => $response->status, 'code' => $response->code, 'attempt' => $attempts,
        ]);

        return $outcome->value;
    }

    /**
     * Whether HumIQ may already hold this event: an earlier attempt went unanswered, met a server
     * error (HumIQ may have stored it before failing) or lost its worker before HumIQ's answer was
     * recorded, or HumIQ reported the event id already used. Such an event must be resent byte for
     * byte, document links included.
     */
    private function mayBeStoredByHumiq(IntegrationOutboxEvent $event): bool
    {
        return $event->attemptHistory()
            ->where(fn ($query) => $query->where('response_status', '>=', 500)->orWhereIn('error_code', ['network_error', 'idempotency_conflict', self::WORKER_LOST]))
            ->exists();
    }
}
