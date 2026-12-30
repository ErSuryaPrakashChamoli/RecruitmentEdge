<?php

namespace App\Services\Integrations\Humiq;

use App\Enums\IntegrationOutboxStatus;
use App\Models\AuditLog;
use App\Models\CandidateApplication;
use App\Models\CandidateJoining;
use App\Models\HumiqHandover;
use App\Models\IntegrationOutboxEvent;
use App\Models\Offer;
use App\Models\OfferAcceptance;
use App\Models\User;
use App\Services\Lifecycle\RowLock;
use App\Services\OfferLetterIssuanceService;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The offer letter with the candidate's signature, for people handed over before it went with the hand-over (owner,
 * 2026-12-30). It goes on its own, as the same hand-over with this one document, whether or not HumIQ marked them as joined:
 * HumIQ then takes the letter and changes nothing else. The hand-over itself was approved already and is not touched.
 */
class HumiqSignedLetters
{
    public function __construct(
        private readonly HumiqOutbox $outbox,
        private readonly HumiqHandovers $handovers,
        private readonly OfferLetterIssuanceService $letters,
    ) {}

    /**
     * Whether the person was handed over, signed their letter online, and HumIQ has not got that copy.
     */
    public function isOwed(CandidateJoining $joining): bool
    {
        $acceptance = $this->acceptanceOf($joining);

        return $acceptance !== null && HumiqHandovers::forJoining($joining) !== null && ($acceptance->awaitsSignedLetter() || ! $this->isSent($acceptance));
    }

    public function maySend(User $actor, CandidateJoining $joining): bool
    {
        return $this->isOwed($joining) && $this->handovers->mayApprove($actor, $joining);
    }

    /**
     * Sends the signed letter; one that is not made yet is made first, which can take LibreOffice up to a minute.
     *
     * @throws DomainException when there is nothing to send, or it could not be made
     */
    public function send(CandidateJoining $joining): IntegrationOutboxEvent
    {
        $this->makeIfMissing($joining);

        return DB::transaction(function () use ($joining): IntegrationOutboxEvent {
            RowLock::key(CandidateApplication::class, (int) $joining->candidate_application_id);

            $handover = HumiqHandovers::forJoining($joining);
            $offer = Offer::query()->find($joining->offer_id);

            if ($handover === null || $offer === null || ! $this->isOwed($joining)) {
                throw new DomainException('HumIQ has the signed offer letter already, or the person was not handed over.');
            }

            if (($problem = HumiqDocuments::signedLetterProblem($offer)) !== null) {
                throw new DomainException($problem);
            }

            $event = $this->outbox->signedLetter($handover, $offer, $joining);

            AuditLog::record($joining->candidateApplication->candidate()->withTrashed()->firstOrFail(), 'humiq_signed_letter_sent', null, [
                'reference' => $handover->reference,
                'offer' => $offer->offer_code,
                'event_id' => $event->event_id,
            ]);

            return $event;
        });
    }

    /**
     * The hand-overs whose signed letter may still be owed; isOwed() decides on each.
     *
     * @return Builder<HumiqHandover>
     */
    public static function candidates(): Builder
    {
        return HumiqHandover::query()
            ->where('integration_connection_id', HumiqConnectionService::current()?->id)
            ->whereIn('offer_id', OfferAcceptance::query()->where('signed_letter_status', '!=', OfferAcceptance::UNAVAILABLE)->select('offer_id'))
            ->with('joining.candidateApplication.candidate');
    }

    private function makeIfMissing(CandidateJoining $joining): void
    {
        $acceptance = $this->acceptanceOf($joining);

        if ($acceptance?->awaitsSignedLetter()) {
            $acceptance->update(['signed_letter_status' => OfferAcceptance::PENDING, 'error' => null]);
            $this->letters->signNow((int) $acceptance->getKey());
        }
    }

    private function acceptanceOf(CandidateJoining $joining): ?OfferAcceptance
    {
        $offer = $joining->offer_id !== null ? Offer::query()->find($joining->offer_id) : null;
        $acceptance = $offer !== null ? OfferAcceptance::latestOf($offer) : null;

        return $acceptance?->signed_letter_status === OfferAcceptance::UNAVAILABLE ? null : $acceptance;
    }

    /**
     * HumIQ fetched it, or still can: it is on its way, or its link has not expired. A HumIQ that refused or ignored it
     * never fetched it, so it can be sent again.
     */
    private function isSent(OfferAcceptance $acceptance): bool
    {
        return IntegrationOutboxEvent::query()
            ->where('offer_id', $acceptance->offer_id)
            ->whereHas('documentTransfers', fn (Builder $transfer) => $transfer->where('sha256', $acceptance->signed_letter_sha256)->where('fetch_count', '>', 0))
            ->orWhere(fn (Builder $event) => $event->where('offer_id', $acceptance->offer_id)
                ->whereIn('status', [IntegrationOutboxStatus::Pending, IntegrationOutboxStatus::Processing, IntegrationOutboxStatus::Retrying])
                ->whereHas('documentTransfers', fn (Builder $transfer) => $transfer->where('sha256', $acceptance->signed_letter_sha256)))
            ->orWhere(fn (Builder $event) => $event->where('offer_id', $acceptance->offer_id)
                ->where('status', IntegrationOutboxStatus::Delivered)
                ->whereHas('documentTransfers', fn (Builder $transfer) => $transfer->where('sha256', $acceptance->signed_letter_sha256)->where('expires_at', '>', now())))
            ->exists();
    }
}
