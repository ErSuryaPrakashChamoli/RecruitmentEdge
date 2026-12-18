<?php

namespace App\Services\Integrations\Humiq;

use App\Enums\DocumentStatus;
use App\Enums\HumiqHandoverStatus;
use App\Enums\HumiqJoiningStatus;
use App\Enums\IntegrationOutboxStatus;
use App\Enums\JoiningStatus;
use App\Enums\OfferStatus;
use App\Models\AuditLog;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\CandidateDocument;
use App\Models\CandidateJoining;
use App\Models\HumiqEmployeeLink;
use App\Models\HumiqHandover;
use App\Models\IntegrationConnection;
use App\Models\IntegrationOutboxEvent;
use App\Models\Offer;
use App\Models\User;
use App\Services\HierarchyService;
use App\Services\Lifecycle\RowLock;
use App\Services\Metrics\MetricPeriod;
use App\Services\OfferService;
use App\Services\SequenceCodeGenerator;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * RMS's formal hand-over of an accepted offer to HumIQ (contract 1.1 §3–4): an authorised user
 * approves it on the joining record once RMS's own steps are complete, and RMS sends
 * candidate.handed_over with `handover` {reference, handed_over_at, preboarding_completed_at}.
 *
 * Who may approve: a member holding joining.confirm and offers.release (the authority that releases
 * offers) with the application in their team (HierarchyService). Who approved stays in RMS (the hand-
 * over row and the audit trail); HumIQ hears only the reference and the times.
 *
 * Checks (contract §3), re-read under the application's lock:
 * - the joining's offer is this application's accepted offer, with the yearly CTC HumIQ works out the
 *   salary breakup from, the joining still pending;
 * - RMS's preboarding is complete, as the connection's hand-over settings say: the candidate
 *   confirmed joining (on by default) and the joining documents are submitted (default), verified,
 *   or not required;
 * - an expected joining date is set and not past (business calendar) — HumIQ parks it otherwise;
 * - HumIQ has not reported this hire joined or not joining, the hand-over is still open in HumIQ,
 *   and no earlier send of it is still on its way or failed.
 * - once HumIQ has given its lists (contract 1.2): the company, place, department, designation and
 *   employment type stand for HumIQ records, and one salary structure applies (HumiqPlacement) — so
 *   HumIQ works the salary out from the CTC with exactly what RMS approved. The approver may settle
 *   these in the hand-over itself ($choices).
 * Without the lists the company is not checked in RMS: RMS sends its organisation's legal name, and
 * a refusal comes back as handover.rejected.
 *
 * One hand-over per application per connection, reference HO-<year>-<n>. Sending it again after
 * HumIQ put it on hold or refused it (or after a change) keeps the reference, records a new event
 * (new event id) and a new approval.
 */
class HumiqHandovers
{
    public const string DOCUMENTS_NONE = 'none';

    public const string DOCUMENTS_SUBMITTED = 'submitted';

    public const string DOCUMENTS_VERIFIED = 'verified';

    public function __construct(
        private readonly HumiqOutbox $outbox,
        private readonly HierarchyService $hierarchy,
        private readonly SequenceCodeGenerator $codes,
        private readonly HumiqCatalogues $catalogues,
        private readonly OfferService $offers,
    ) {}

    /**
     * The connection's hand-over checks (Administration → HumIQ HRMS → Edit settings), with defaults.
     *
     * @return array{requires_confirmed_joining: bool, documents: string}
     */
    public static function checks(?IntegrationConnection $connection): array
    {
        $config = (array) ($connection?->config ?? []);
        $documents = $config['handover_documents'] ?? null;

        return [
            'requires_confirmed_joining' => (bool) ($config['handover_requires_confirmed_joining'] ?? true),
            'documents' => array_key_exists((string) $documents, self::documentOptions()) ? (string) $documents : self::DOCUMENTS_SUBMITTED,
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function documentOptions(): array
    {
        return [
            self::DOCUMENTS_SUBMITTED => 'Submitted or verified',
            self::DOCUMENTS_VERIFIED => 'Verified',
            self::DOCUMENTS_NONE => 'Not required',
        ];
    }

    public static function forJoining(CandidateJoining $joining): ?HumiqHandover
    {
        $connection = HumiqConnectionService::current();

        return $connection === null ? null : HumiqHandover::query()->where('integration_connection_id', $connection->id)
            ->where('candidate_application_id', $joining->candidate_application_id)->first();
    }

    public function mayApprove(User $actor, CandidateJoining $joining): bool
    {
        return $actor->can('joining.confirm') && $actor->can('offers.release')
            && $this->hierarchy->canView($actor, $joining->candidateApplication?->recruiter);
    }

    /**
     * The hire in HumIQ's terms, or null when HumIQ has not given its lists or there is no offer.
     */
    public function placement(CandidateJoining $joining): ?HumiqPlacement
    {
        $lists = $this->catalogues->lists();
        $offer = $joining->offer_id !== null ? Offer::query()->find($joining->offer_id) : null;

        return $lists !== null && $offer !== null ? HumiqPlacement::of($offer, $lists, $joining->expected_doj?->toDateString()) : null;
    }

    /**
     * What keeps the joining from being handed over now, HumIQ's choices (placement()) apart; empty when it is ready.
     *
     * @return list<string>
     */
    public function problems(CandidateJoining $joining, ?IntegrationConnection $connection = null): array
    {
        $connection ??= HumiqConnectionService::current();

        if ($connection === null) {
            return ['Set up the HumIQ connection first (Administration → HumIQ HRMS).'];
        }

        $problems = [];
        $checks = self::checks($connection);
        $offer = $joining->offer_id !== null ? Offer::query()->find($joining->offer_id) : null;

        if ($offer === null || $offer->status !== OfferStatus::Accepted || (int) $offer->candidate_application_id !== (int) $joining->candidate_application_id) {
            $problems[] = 'The offer is not accepted (or it was withdrawn, declined or lapsed).';
        } elseif ((float) $offer->offered_ctc <= 0) {
            $problems[] = 'The offer has no CTC: HumIQ works out the salary from it.';
        }

        if (! in_array($joining->status, [JoiningStatus::Expected, JoiningStatus::Confirmed], true)) {
            $problems[] = "The joining is {$joining->status->label()}.";
        } elseif ($checks['requires_confirmed_joining'] && $joining->status !== JoiningStatus::Confirmed) {
            $problems[] = 'The candidate has not confirmed joining yet.';
        }

        $documents = $joining->documents_status;

        if ($checks['documents'] === self::DOCUMENTS_VERIFIED && $documents !== DocumentStatus::Verified) {
            $problems[] = 'The joining documents are not verified yet.';
        } elseif ($checks['documents'] === self::DOCUMENTS_SUBMITTED && ! in_array($documents, [DocumentStatus::Submitted, DocumentStatus::Verified], true)) {
            $problems[] = 'The joining documents are not submitted yet.';
        }

        if ($joining->expected_doj === null) {
            $problems[] = 'Set the expected joining date.';
        } elseif ($joining->expected_doj->toDateString() < MetricPeriod::now()->toDateString()) {
            $problems[] = 'The expected joining date has passed: set a date to come.';
        }

        $settled = HumiqEmployeeLink::query()->where('integration_connection_id', $connection->id)
            ->where('candidate_application_id', $joining->candidate_application_id)->first()?->joining_status;

        if (in_array($settled, [HumiqJoiningStatus::Joined, HumiqJoiningStatus::NotJoined], true)) {
            $problems[] = "HumIQ reports this hire as {$settled->label()}.";
        }

        $handover = HumiqHandover::query()->where('integration_connection_id', $connection->id)
            ->where('candidate_application_id', $joining->candidate_application_id)->first();

        if ($handover !== null && ! $handover->status->isOpen()) {
            $problems[] = "The hand-over {$handover->reference} is closed in HumIQ ({$handover->status->label()}).";
        }

        // Eloquent's value() gives the cast status (an enum), not the stored string.
        $lastSend = $handover?->outbox_event_id !== null ? IntegrationOutboxEvent::query()->whereKey($handover->outbox_event_id)->value('status') : null;

        if (in_array($lastSend, [IntegrationOutboxStatus::Pending, IntegrationOutboxStatus::Processing, IntegrationOutboxStatus::Retrying], true)) {
            $problems[] = "The hand-over {$handover->reference} is still being sent to HumIQ.";
        } elseif ($lastSend === IntegrationOutboxStatus::Failed) {
            $problems[] = "The last send of {$handover->reference} did not reach HumIQ: retry or dismiss it on the HumIQ HRMS page first.";
        }

        return $problems;
    }

    /**
     * Approves and sends the hand-over (the approval is the authorised user's action itself).
     *
     * @param  array<string, mixed>  $choices  what the approver settled with it: any of Offer::HUMIQ, and `matches` (list => HumIQ code) for RMS values HumIQ did not know
     *
     * @throws DomainException when the actor may not, or RMS's steps are not complete
     */
    public function handOver(CandidateJoining $joining, User $actor, array $choices = []): HumiqHandover
    {
        if (! $this->mayApprove($actor, $joining)) {
            throw new DomainException('Handing a candidate over to HumIQ needs the joining.confirm and offers.release permissions, with the candidate in your team.');
        }

        $connection = HumiqConnectionService::current() ?? throw new DomainException('Set up the HumIQ connection first (Administration → HumIQ HRMS).');

        try {
            return DB::transaction(fn (): HumiqHandover => $this->approve($joining, $actor, $connection, $choices));
        } catch (Throwable $e) {
            // Matches made in this hand-over went with it.
            $this->catalogues->forget();

            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $choices
     */
    private function approve(CandidateJoining $joining, User $actor, IntegrationConnection $connection, array $choices): HumiqHandover
    {
        RowLock::key(CandidateApplication::class, (int) $joining->candidate_application_id);
        RowLock::fresh($joining);
        $this->settle($joining, $choices);

        $placement = $this->placement($joining);
        $problems = [...$this->problems($joining, $connection), ...($placement?->problems() ?? [])];

        if ($problems !== []) {
            throw new DomainException('Not ready for HumIQ: '.implode(' ', $problems));
        }

        /** @var Offer $offer */
        $offer = Offer::query()->findOrFail($joining->offer_id);

        if ($placement !== null) {
            $this->keepOnOffer($offer, $placement->offerColumns());
        }

        /** @var CandidateApplication $application */
        $application = CandidateApplication::query()->findOrFail($joining->candidate_application_id);
        /** @var HumiqHandover|null $handover */
        $handover = HumiqHandover::query()->where('integration_connection_id', $connection->id)
            ->where('candidate_application_id', $application->id)->lockForUpdate()->first();
        $before = $handover !== null ? ['status' => $handover->status->value, 'offer_id' => $handover->offer_id, 'times_sent' => $handover->times_sent] : null;

        $attributes = [
            'offer_id' => $offer->id,
            'candidate_joining_id' => $joining->id,
            'status' => HumiqHandoverStatus::Sent,
            'action_by' => null,
            'reasons' => null,
            'handed_over_at' => now()->startOfSecond(),
            'preboarding_completed_at' => self::preboardingCompletedAt($joining),
            'approved_by' => $actor->getKey(),
            'next_reconcile_at' => HumiqReconciliation::nextRun(),
            'reconcile_error' => null,
        ];

        if ($handover === null) {
            $handover = HumiqHandover::query()->create([
                ...$attributes,
                'integration_connection_id' => $connection->id,
                'reference' => $this->codes->next('HO'),
                'candidate_id' => $application->candidate_id,
                'candidate_application_id' => $application->id,
                'times_sent' => 1,
            ]);
        } else {
            $handover->forceFill([...$attributes, 'times_sent' => (int) $handover->times_sent + 1])->save();
        }

        $event = $this->outbox->handedOver($connection, $handover, $offer, $joining);
        $handover->forceFill(['outbox_event_id' => $event->id])->save();

        /** @var Candidate $candidate */
        $candidate = Candidate::query()->withTrashed()->findOrFail($application->candidate_id);
        AuditLog::record($candidate, 'humiq_handover_approved', $before, [
            'reference' => $handover->reference,
            'application' => $application->application_code,
            'offer' => $offer->offer_code,
            'event_id' => $event->event_id,
            'approved_by_user_id' => $actor->getKey(),
            'preboarding_completed_at' => $handover->preboarding_completed_at?->toIso8601String(),
            'times_sent' => $handover->times_sent,
            ...($placement !== null ? ['humiq_codes' => array_filter([...$placement->positionCodes(), 'salary_structure' => $placement->structure])] : []),
        ]);

        return $handover;
    }

    /**
     * Keeps what the approver chose in the hand-over window: the codes on the offer, the matches for every later hire.
     *
     * @param  array<string, mixed>  $choices
     */
    private function settle(CandidateJoining $joining, array $choices): void
    {
        $offer = $joining->offer_id !== null ? Offer::query()->find($joining->offer_id) : null;

        if ($choices === [] || $offer === null || $this->catalogues->lists() === null) {
            return;
        }

        // The company first: which values HumIQ does not know depends on it.
        $this->keepOnOffer($offer, array_intersect_key($choices, Offer::HUMIQ));
        $unmatched = $this->placement($joining)->unmatched ?? [];

        foreach (array_intersect_key((array) ($choices['matches'] ?? []), $unmatched) as $list => $code) {
            if (filled($code)) {
                $this->catalogues->link($list, $unmatched[$list]['value'], (string) $code);
            }
        }
    }

    /**
     * Part of the hand-over that carries them, so not a change HumIQ hears of separately.
     *
     * @param  array<string, string|null>  $columns
     */
    private function keepOnOffer(Offer $offer, array $columns): void
    {
        HumiqOutbox::withoutRecording(fn (): Offer => $this->offers->updateTerms($offer, $columns));
    }

    /**
     * When RMS's own preboarding was complete: the latest of the candidate's joining confirmation and
     * the verification of the joining's documents, as RMS recorded them. Null when RMS has neither.
     */
    public static function preboardingCompletedAt(CandidateJoining $joining): ?Carbon
    {
        $verified = CandidateDocument::query()->where('candidate_joining_id', $joining->id)
            ->where('status', DocumentStatus::Verified->value)->max('verified_at');

        $latest = collect([$joining->confirmed_at, $verified !== null ? Carbon::parse($verified) : null])->filter()->max();

        return $latest !== null ? Carbon::parse($latest)->startOfSecond() : null;
    }
}
