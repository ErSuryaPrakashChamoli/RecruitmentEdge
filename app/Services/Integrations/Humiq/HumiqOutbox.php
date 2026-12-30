<?php

namespace App\Services\Integrations\Humiq;

use App\Enums\HumiqEventType;
use App\Enums\HumiqJoiningStatus;
use App\Enums\IntegrationOutboxStatus;
use App\Enums\JoiningStatus;
use App\Enums\OfferStatus;
use App\Jobs\DeliverHumiqEvent;
use App\Models\Candidate;
use App\Models\CandidateJoining;
use App\Models\HireSeparation;
use App\Models\HumiqEmployeeLink;
use App\Models\HumiqHandover;
use App\Models\IntegrationConnection;
use App\Models\IntegrationOutboxEvent;
use App\Models\Offer;
use App\Models\User;
use App\Services\Tenancy\TenantContext;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The outbox side of the HumIQ integration: one outbox row per committed recruitment change, written
 * inside the change's own transaction, so the row exists exactly when the change committed (a
 * rollback leaves none) and nothing is lost if HumIQ is down. DeliverHumiqEvent sends it after commit.
 *
 * Where the changes come from:
 * - OfferService::moveTo(): released → offer.released; accepted → offer.accepted; rejected by the
 *   candidate → offer.declined; withdrawn after release, or lapsed (expired) → offer.withdrawn;
 * - OfferService::releaseRevision() → offer.revised;
 * - a joining's expected date edited → joining.date_changed; a joining closed after acceptance —
 *   dropout or no-show → offer.declined, cancelled → offer.withdrawn (HumIQ would otherwise keep an
 *   upcoming joiner who will never join);
 * - the candidate's name, e-mail or mobile edited, or their onboarding details once handed over → candidate.updated;
 * - an authorised user approves RMS's formal hand-over (HumiqHandovers) → candidate.handed_over
 *   (handedOver(): written inside the hand-over's own transaction and not guarded — a hand-over that
 *   cannot be recorded for HumIQ is not approved either);
 * - a separation of a joined hire raised or withdrawn in RMS (HireSeparationService) → separation.raised /
 *   separation.withdrawn (contract 1.4; not guarded either: a separation HumIQ cannot be told of is not raised). These
 *   are about the employee HumIQ owns on purpose: HumIQ's HR decides on them.
 *
 * Recorded whenever the tenant has a HumIQ connection, switched on or off: a switched-off connection
 * holds its events (HumiqDelivery sends nothing while it is off) and sends them, oldest first, with
 * their own event ids and times, once it is switched on — a pause never loses a change. Events that
 * only change something HumIQ already has (withdrawn, declined, a date, candidate details) are
 * recorded only for an offer HumIQ was told about. Changes applied from HumIQ's own webhooks are not
 * echoed back (withoutRecording()).
 *
 * Once HumIQ reports how a hire ended, RMS stops changing it there: nothing more is sent about an
 * application whose employee HumIQ reports joined (HumIQ owns the employee), and no closing event
 * (withdrawn, declined, a date) about one HumIQ reports will not join. Candidate details go only for
 * a hand-over still open — offer released, or accepted with the joining still pending — and never
 * for a person HumIQ reports joined.
 *
 * Recording never breaks the business change: it runs in a savepoint, and any error is reported
 * and logged (ids only) while the offer, joining or candidate change commits as usual. The one
 * exception is a deadlock or lock timeout, which the database has already turned into a failure
 * of the whole change: it is rethrown, so the change fails as one instead of half-committing.
 */
class HumiqOutbox
{
    private static int $suppressed = 0;

    public function __construct(private readonly HumiqDocuments $documents) {}

    /**
     * Runs $callback without recording events: changes RMS applies because HumIQ reported them.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function withoutRecording(callable $callback): mixed
    {
        self::$suppressed++;

        try {
            return $callback();
        } finally {
            self::$suppressed--;
        }
    }

    public function offerMoved(Offer $offer, OfferStatus $from, OfferStatus $to): void
    {
        $type = match (true) {
            $to === OfferStatus::Released => HumiqEventType::OfferReleased,
            $to === OfferStatus::Accepted => HumiqEventType::OfferAccepted,
            $to === OfferStatus::Rejected => HumiqEventType::OfferDeclined,
            $to === OfferStatus::Withdrawn && $from === OfferStatus::Released, $to === OfferStatus::Expired => HumiqEventType::OfferWithdrawn,
            default => null,
        };

        if ($type !== null) {
            $this->record($type, $offer, 'offer', (int) $offer->id);
        }
    }

    public function offerRevised(Offer $offer): void
    {
        $this->record(HumiqEventType::OfferRevised, $offer, 'offer', (int) $offer->id);
    }

    /**
     * RMS's formal hand-over (contract 1.1), inside the hand-over's own transaction: the event carries
     * the offer as it stands, the joining's date and `handover` {reference, handed_over_at,
     * preboarding_completed_at}, with the candidate's documents. Unlike the hooks above it is not
     * guarded: when it cannot be recorded the hand-over fails with it.
     */
    public function handedOver(IntegrationConnection $connection, HumiqHandover $handover, Offer $offer, CandidateJoining $joining): IntegrationOutboxEvent
    {
        return $this->write($connection, HumiqEventType::CandidateHandedOver, $offer, 'handover', (int) $handover->id, $joining, [
            'reference' => $handover->reference,
            'handed_over_at' => $handover->handed_over_at->toIso8601String(),
            'preboarding_completed_at' => $handover->preboarding_completed_at?->toIso8601String(),
        ]);
    }

    /**
     * The offer letter the candidate signed, on its own, for somebody handed over without it (HumiqSignedLetters): the same
     * hand-over with its own times, also for a person HumIQ reports joined, of whom it takes nothing but this letter.
     */
    public function signedLetter(HumiqHandover $handover, Offer $offer, CandidateJoining $joining): IntegrationOutboxEvent
    {
        return $this->write($handover->connection, HumiqEventType::CandidateHandedOver, $offer, 'handover', (int) $handover->id, $joining, [
            'reference' => $handover->reference,
            'handed_over_at' => $handover->handed_over_at->toIso8601String(),
            'preboarding_completed_at' => $handover->preboarding_completed_at?->toIso8601String(),
        ], onlySignedLetter: true);
    }

    /**
     * Verified documents HumIQ has not got, on their own (HumiqLateDocuments): the same hand-over with its own times, also for
     * a person HumIQ reports joined, of whom it takes nothing but these.
     *
     * @param  list<int>  $documentIds
     */
    public function lateDocuments(HumiqHandover $handover, Offer $offer, CandidateJoining $joining, array $documentIds): IntegrationOutboxEvent
    {
        return $this->write($handover->connection, HumiqEventType::CandidateHandedOver, $offer, 'handover', (int) $handover->id, $joining, [
            'reference' => $handover->reference,
            'handed_over_at' => $handover->handed_over_at->toIso8601String(),
            'preboarding_completed_at' => $handover->preboarding_completed_at?->toIso8601String(),
        ], onlyDocuments: $documentIds);
    }

    /**
     * A separation raised in RMS, for HumIQ's HR to approve (contract 1.4). Written in the separation's own transaction.
     */
    public function separationRaised(IntegrationConnection $connection, HireSeparation $separation, HumiqEmployeeLink $link, User $by): IntegrationOutboxEvent
    {
        return $this->separationEvent($connection, HumiqEventType::SeparationRaised, $separation, $link, $by);
    }

    /**
     * RMS withdrew its separation before HumIQ acted on it.
     */
    public function separationWithdrawn(IntegrationConnection $connection, HireSeparation $separation, HumiqEmployeeLink $link, User $by): IntegrationOutboxEvent
    {
        return $this->separationEvent($connection, HumiqEventType::SeparationWithdrawn, $separation, $link, $by);
    }

    private function separationEvent(IntegrationConnection $connection, HumiqEventType $type, HireSeparation $separation, HumiqEmployeeLink $link, User $by): IntegrationOutboxEvent
    {
        $offer = Offer::query()->findOrFail($separation->joining()->value('offer_id'));

        return $this->write($connection, $type, $offer, 'separation', (int) $separation->id, null, payload: HumiqPayload::separation($separation, $offer, $link, $by));
    }

    /**
     * A joining was saved (model hook, inside the saving transaction when there is one).
     */
    public function joiningSaved(CandidateJoining $joining): void
    {
        // Re-linked to a newly accepted offer: part of that acceptance (offer.accepted), not a change of its own.
        if (! $joining->wasChanged(['status', 'expected_doj']) || $joining->wasChanged('offer_id') || $joining->offer_id === null) {
            return;
        }

        $type = match (true) {
            $joining->wasChanged('status') => match ($joining->status) {
                JoiningStatus::Dropout, JoiningStatus::NoShow => HumiqEventType::OfferDeclined,
                JoiningStatus::Cancelled => HumiqEventType::OfferWithdrawn,
                default => null,
            },
            in_array($joining->status, [JoiningStatus::Expected, JoiningStatus::Confirmed], true) => HumiqEventType::JoiningDateChanged,
            default => null,
        };

        $offer = $type !== null ? Offer::query()->find($joining->offer_id) : null;

        if ($offer !== null) {
            $this->record($type, $offer, 'offer', (int) $offer->id, $joining);
        }
    }

    /**
     * A candidate was saved (model hook): HumIQ hears about new personal details for the offer it has.
     */
    public function candidateSaved(Candidate $candidate): void
    {
        if ($candidate->wasChanged(['full_name', 'email', 'mobile'])) {
            $this->candidateUpdated($candidate);
        }
    }

    /**
     * The candidate's onboarding details changed (CandidateOnboardingService): HumIQ hears of it once they were handed
     * over. Before that the hand-over itself carries them.
     */
    public function onboardingDetailsSaved(Candidate $candidate): void
    {
        if (HumiqHandover::query()->where('candidate_id', $candidate->id)->exists()) {
            $this->candidateUpdated($candidate);
        }
    }

    private function candidateUpdated(Candidate $candidate): void
    {
        $this->guarded(HumiqEventType::CandidateUpdated, function (IntegrationConnection $connection) use ($candidate): void {
            // HumIQ owns the person once they joined: RMS's copy of their details no longer updates HumIQ's.
            $joined = HumiqEmployeeLink::query()->where('integration_connection_id', $connection->id)->where('candidate_id', $candidate->id)
                ->where('joining_status', HumiqJoiningStatus::Joined->value)->exists();

            if ($joined) {
                return;
            }

            // The latest offer HumIQ heard of that is still an open hand-over; before any offer HumIQ has no one to update.
            $offerIds = IntegrationOutboxEvent::query()->where('integration_connection_id', $connection->id)->where('candidate_id', $candidate->id)
                ->where('status', '!=', IntegrationOutboxStatus::Dismissed->value)->whereNotNull('offer_id')
                ->orderByDesc('id')->pluck('offer_id')->unique()->values();
            $offers = Offer::query()->whereIn('id', $offerIds)->get()->keyBy('id');
            $offer = $offerIds->map(fn (int|string $id): ?Offer => $offers->get((int) $id))
                ->first(fn (?Offer $offer): bool => $offer !== null && $this->handOverOpen($offer)
                    && $this->humiqJoiningStatus($connection, (int) $offer->candidate_application_id) !== HumiqJoiningStatus::NotJoined);

            if ($offer === null) {
                return;
            }

            $this->write($connection, HumiqEventType::CandidateUpdated, $offer, 'candidate', (int) $candidate->id, null);
        }, ['candidate_id' => $candidate->id]);
    }

    private function record(HumiqEventType $type, Offer $offer, string $aggregateType, int $aggregateId, ?CandidateJoining $joining = null): void
    {
        $this->guarded($type, function (IntegrationConnection $connection) use ($type, $offer, $aggregateType, $aggregateId, $joining): void {
            if (! $type->carriesDocuments() && ! $this->humiqKnowsOffer($connection, $offer)) {
                return;
            }

            $settled = $this->humiqJoiningStatus($connection, (int) $offer->candidate_application_id);

            // HumIQ reports this hire joined (it owns the employee now), or will not join (a closing event would only repeat it).
            if ($settled === HumiqJoiningStatus::Joined || ($settled === HumiqJoiningStatus::NotJoined && ! $type->carriesDocuments())) {
                return;
            }

            $this->write($connection, $type, $offer, $aggregateType, $aggregateId, $joining);
        }, ['offer_id' => $offer->id]);
    }

    /**
     * @param  callable(IntegrationConnection): void  $work
     * @param  array<string, int|null>  $ids  logged on failure (ids only)
     */
    private function guarded(HumiqEventType $type, callable $work, array $ids): void
    {
        if (self::$suppressed > 0) {
            return;
        }

        try {
            // Switched on or off: a switched-off connection holds its events until it is switched on.
            $connection = HumiqConnectionService::current();

            if ($connection !== null) {
                DB::transaction(fn () => $work($connection));
            }
        } catch (DeadlockException $e) {
            // Inside a savepoint Laravel turns a deadlock or lock timeout into this without rolling the
            // savepoint back: MySQL has already rolled back the whole change (deadlock) or left this
            // savepoint half-written (timeout). Swallowing it would let the change go on outside a
            // transaction, so the change fails as one, like any other deadlock.
            throw $e;
        } catch (Throwable $e) {
            report($e);
            Log::error('humiq.outbox_record_failed', ['event_type' => $type->value, ...$ids, 'exception' => $e::class]);
        }
    }

    /**
     * @param  array{reference: string, handed_over_at: string, preboarding_completed_at: string|null}|null  $handover
     * @param  array<string, mixed>|null  $payload  an event that is not about the offer brings its own (a separation)
     * @param  list<int>|null  $onlyDocuments
     */
    private function write(IntegrationConnection $connection, HumiqEventType $type, Offer $offer, string $aggregateType, int $aggregateId, ?CandidateJoining $joining, ?array $handover = null, ?array $payload = null, bool $onlySignedLetter = false, ?array $onlyDocuments = null): IntegrationOutboxEvent
    {
        $application = $offer->candidateApplication()->with('candidate')->firstOrFail();
        $candidate = $application->candidate()->withTrashed()->firstOrFail();

        $event = IntegrationOutboxEvent::query()->create([
            'integration_connection_id' => $connection->id,
            'event_id' => (string) Str::uuid(),
            'event_type' => $type,
            'aggregate_type' => $aggregateType,
            'aggregate_id' => $aggregateId,
            // One queue per candidate: every event about a person (and so every event of each of their
            // offers) reaches HumIQ in the order it was committed.
            'ordering_key' => 'candidate:'.$candidate->id,
            'candidate_id' => $candidate->id,
            'candidate_application_id' => $application->id,
            'offer_id' => $offer->id,
            'candidate_reference' => $candidate->candidate_code,
            'application_reference' => $application->application_code,
            'payload' => $payload ?? HumiqPayload::data($offer, $joining, $handover),
            'occurred_at' => now(),
            'status' => IntegrationOutboxStatus::Pending,
            'next_retry_at' => now(),
        ]);

        if ($type->carriesDocuments()) {
            $this->documents->attach($event, $offer, $candidate, $onlySignedLetter, $onlyDocuments);
        }

        DB::afterCommit(fn () => self::queueDelivery($event));

        return $event;
    }

    /**
     * Queues the committed event's delivery in the event's own tenant (the model hooks record in the
     * changed record's tenant, which need not be the one active when the transaction commits). The
     * change has committed by now, so a queue that cannot take the job must not fail it: the event
     * stays Pending, the job's uniqueness lock is freed, and integrations:sweep queues it at its next run.
     */
    private static function queueDelivery(IntegrationOutboxEvent $event): void
    {
        $job = new DeliverHumiqEvent((int) $event->getKey());

        try {
            TenantContext::current()->run((int) $event->tenant_id, function () use ($job): void {
                dispatch($job);
            });
        } catch (Throwable $e) {
            // Acquired before the push that failed: left held, it would keep the sweep from queueing this event for an hour.
            (new UniqueLock(app(Cache::class)))->release($job);
            report($e);
            Log::warning('humiq.outbox_queue_failed', ['outbox_id' => $event->getKey(), 'exception' => $e::class]);
        }
    }

    /**
     * The offer is still an open hand-over for HumIQ: released, or accepted with its joining still
     * pending, or joined in RMS and handed over while HumIQ has not closed it. After a withdrawal, a decline, a lapse or a
     * closed joining, HumIQ has no upcoming joiner left to update.
     */
    private function handOverOpen(Offer $offer): bool
    {
        return match ($offer->status) {
            OfferStatus::Released => true,
            OfferStatus::Accepted => CandidateJoining::query()->where('offer_id', $offer->id)->get()
                ->every(fn (CandidateJoining $joining): bool => $joining->isToCome() || ($joining->awaitsHumiq() && HumiqHandovers::forJoining($joining) !== null)),
            default => false,
        };
    }

    /**
     * What HumIQ last reported about the employee it created for this application, if anything.
     */
    private function humiqJoiningStatus(IntegrationConnection $connection, int $applicationId): ?HumiqJoiningStatus
    {
        return HumiqEmployeeLink::query()->where('integration_connection_id', $connection->id)
            ->where('candidate_application_id', $applicationId)->first()?->joining_status;
    }

    private function humiqKnowsOffer(IntegrationConnection $connection, Offer $offer): bool
    {
        return IntegrationOutboxEvent::query()->where('integration_connection_id', $connection->id)->where('offer_id', $offer->id)
            ->whereIn('event_type', [HumiqEventType::OfferReleased->value, HumiqEventType::OfferAccepted->value, HumiqEventType::OfferRevised->value, HumiqEventType::CandidateHandedOver->value])
            ->where('status', '!=', IntegrationOutboxStatus::Dismissed->value)->exists();
    }
}
