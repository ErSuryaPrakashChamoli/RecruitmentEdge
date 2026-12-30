<?php

namespace App\Services\Integrations\Humiq;

use App\Enums\DocumentStatus;
use App\Enums\HumiqHandoverStatus;
use App\Enums\IntegrationOutboxStatus;
use App\Models\AuditLog;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\CandidateDocument;
use App\Models\CandidateJoining;
use App\Models\HumiqHandover;
use App\Models\IntegrationDocumentTransfer;
use App\Models\IntegrationOutboxEvent;
use App\Models\Offer;
use App\Models\User;
use App\Services\JoiningVerificationService;
use App\Services\Lifecycle\RowLock;
use App\Services\Notices\HandoverNotices;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The verified documents of somebody already handed over that HumIQ has not got (owner, 2026-12-30: HumIQ's HR did not see
 * experience letters that were verified in RMS): verified after the hand-over, never fetched while their link was valid, or
 * reported by HumIQ as not taken.
 *
 * While HumIQ still waits for the person, they go with the hand-over sent again (HumiqCorrections::needsSendingAgain()). Once
 * HumIQ marked them as joined the hand-over is closed, and send() hands over these files alone: HumIQ takes them for its HR
 * to verify and changes nothing else.
 */
class HumiqLateDocuments
{
    public function __construct(
        private readonly HumiqOutbox $outbox,
        private readonly HumiqHandovers $handovers,
        private readonly HandoverNotices $notices,
        private readonly JoiningVerificationService $verification,
    ) {}

    /**
     * The files are read only where the document changed after it was sent: this is asked for every joining on a list.
     *
     * @return Collection<int, CandidateDocument>
     */
    public function owed(HumiqHandover $handover): Collection
    {
        // Nothing is owed for a person who does not join.
        if (! $handover->status->isOpen() && $handover->status !== HumiqHandoverStatus::Joined) {
            return collect();
        }

        $documents = CandidateDocument::query()->where('candidate_id', $handover->candidate_id)->whereIn('document_type', HumiqDocuments::types())
            ->where('status', DocumentStatus::Verified)->whereNotNull('file_path')->orderBy('id')->get()->toBase();

        if ($documents->isEmpty()) {
            return $documents;
        }

        $settled = IntegrationDocumentTransfer::query()
            ->whereIn('integration_outbox_id', IntegrationOutboxEvent::query()->where('integration_connection_id', $handover->integration_connection_id)
                ->where('candidate_application_id', $handover->candidate_application_id)->select('id'))
            ->with('event')->get()->filter(self::isSettled(...));

        return $documents
            ->reject(function (CandidateDocument $document) use ($settled): bool {
                $sameKind = $settled->where('document_type', $document->document_type->value);

                return $sameKind->contains(fn (IntegrationDocumentTransfer $transfer): bool => $transfer->source_type === IntegrationDocumentTransfer::SOURCE_CANDIDATE_DOCUMENT
                        && (int) $transfer->source_id === (int) $document->id && $transfer->created_at > $document->updated_at)
                    || ! Storage::disk('local')->exists($document->file_path)
                    || ($sameKind->isNotEmpty() && $sameKind->contains('sha256', HumiqDocuments::hash($document->file_path)));
            })
            ->values();
    }

    /**
     * Whether they are sent on their own: HumIQ marked the person as joined, so the hand-over is not sent again.
     */
    public function maySend(User $actor, CandidateJoining $joining): bool
    {
        $handover = HumiqHandovers::forJoining($joining);

        return $handover?->status === HumiqHandoverStatus::Joined && $this->handovers->mayApprove($actor, $joining) && $this->owed($handover)->isNotEmpty();
    }

    /**
     * @return Collection<int, string> the names of the documents sent
     *
     * @throws DomainException when HumIQ has them all
     */
    public function send(HumiqHandover $handover): Collection
    {
        return DB::transaction(function () use ($handover): Collection {
            RowLock::key(CandidateApplication::class, (int) $handover->candidate_application_id);

            $owed = $this->owed($handover);
            $joining = $handover->joining;
            $offer = Offer::query()->find($handover->offer_id);

            if ($owed->isEmpty() || $joining === null || $offer === null) {
                throw new DomainException('HumIQ has every verified document already.');
            }

            $names = self::names($owed);
            $event = $this->outbox->lateDocuments($handover, $offer, $joining, $owed->map(fn (CandidateDocument $document): int => (int) $document->id)->all());

            AuditLog::record(Candidate::query()->withTrashed()->findOrFail($handover->candidate_id), 'humiq_late_documents_sent', null, [
                'reference' => $handover->reference,
                'documents' => $names->all(),
                'event_id' => $event->event_id,
            ]);

            return $names;
        });
    }

    /**
     * Called for every document saved: once all of them are verified, whoever may hand over is told what is still to send. A
     * copy HumIQ asked for has its own notice (HumiqCorrections::tellWhenReady()).
     */
    public function documentSaved(CandidateDocument $document): void
    {
        if ($document->candidate_id === null || ! ($document->wasRecentlyCreated || $document->wasChanged(['status', 'file_path', 'document_type']))) {
            return;
        }

        $actor = auth()->user();

        HumiqHandover::query()->where('candidate_id', $document->candidate_id)->get()
            ->reject(fn (HumiqHandover $handover): bool => $handover->status->isOpen() && IntegrationDocumentTransfer::query()->where('humiq_status', 'rejected')
                ->whereIn('integration_outbox_id', IntegrationOutboxEvent::query()->where('candidate_application_id', $handover->candidate_application_id)->select('id'))->exists())
            ->each(fn (HumiqHandover $handover) => $this->tell($handover, $actor instanceof User ? (int) $actor->getKey() : null));
    }

    /**
     * Tells whoever may hand over; not while another document waits for its check, as they go together.
     */
    public function tell(HumiqHandover $handover, ?int $exceptUserId = null, bool $byEmail = true): void
    {
        $candidate = $handover->candidate;

        if ($candidate === null || $this->verification->waitingDocuments($candidate)->isNotEmpty() || ($owed = $this->owed($handover))->isEmpty()) {
            return;
        }

        $this->notices->documentsOwed($handover, self::names($owed), $owed->map(fn (CandidateDocument $document): string => "{$document->id}:{$document->document_type->value}:{$document->file_path}")->implode('|'), $exceptUserId, $byEmail);
    }

    /**
     * @param  Collection<int, CandidateDocument>  $documents
     * @return Collection<int, string>
     */
    public static function names(Collection $documents): Collection
    {
        return $documents->map(fn (CandidateDocument $document): string => $document->document_type->label())->unique()->values();
    }

    /**
     * The hand-overs that may still lack a document; owed() decides on each.
     *
     * @return Builder<HumiqHandover>
     */
    public static function candidates(): Builder
    {
        return HumiqHandover::query()
            ->where('integration_connection_id', HumiqConnectionService::current()?->id)
            ->whereIn('status', [...HumiqHandoverStatus::openValues(), HumiqHandoverStatus::Joined->value]);
    }

    /**
     * HumIQ fetched the file, refuses its kind for good, or can still fetch it.
     */
    private static function isSettled(IntegrationDocumentTransfer $transfer): bool
    {
        return match (true) {
            $transfer->humiq_transfer === 'refused' => true,
            $transfer->humiq_transfer === 'failed' => false,
            $transfer->fetch_count > 0 => true,
            in_array($transfer->event?->status, [IntegrationOutboxStatus::Pending, IntegrationOutboxStatus::Processing, IntegrationOutboxStatus::Retrying, IntegrationOutboxStatus::Failed], true) => true,
            default => $transfer->event?->status === IntegrationOutboxStatus::Delivered && $transfer->expires_at->isFuture(),
        };
    }
}
