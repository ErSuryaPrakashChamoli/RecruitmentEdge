<?php

namespace App\Services\Integrations\Humiq;

use App\Enums\DocumentStatus;
use App\Enums\HumiqHandoverStatus;
use App\Enums\IntegrationOutboxStatus;
use App\Enums\JoiningStatus;
use App\Events\HandoverDocumentUploaded;
use App\Models\AuditLog;
use App\Models\Candidate;
use App\Models\CandidateDocument;
use App\Models\CandidateInformationSheet;
use App\Models\CandidateJoining;
use App\Models\CandidateOnboardingDetail;
use App\Models\HumiqHandover;
use App\Models\IntegrationDocumentTransfer;
use App\Models\IntegrationOutboxEvent;
use App\Models\Offer;
use App\Models\User;
use App\Services\JoiningVerificationService;
use App\Services\Notices\HandoverNotices;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * From "HumIQ needs a correction" to the hand-over that carries it. The recruiter corrects, uploads and verifies, but only
 * somebody who may hand over can send it to HumIQ (HumiqHandovers::mayApprove()), so that person is told as soon as the
 * new copies are in and verified, or when the recruiter asks them to.
 *
 * HumIQ takes a corrected file with the next event that carries documents and knows it by its SHA-256. A request is
 * therefore settled once a later event carried another file of the same type, and its new copy is ready once RMS holds a
 * file of that type it never sent. HumIQ does not say which file replaces which: with several of one type, the first new
 * file settles the first request.
 */
class HumiqCorrections
{
    public function __construct(
        private readonly HumiqDocuments $documents,
        private readonly HumiqHandovers $handovers,
        private readonly HandoverNotices $notices,
        private readonly JoiningVerificationService $verification,
        private readonly HumiqLateDocuments $late,
    ) {}

    /**
     * The files HumIQ still waits for on this application; none once the hand-over is closed, as nothing more is sent.
     *
     * @return Collection<int, HumiqCorrection>
     */
    public function open(int $applicationId): Collection
    {
        $transfers = IntegrationDocumentTransfer::query()
            ->whereIn('integration_outbox_id', IntegrationOutboxEvent::query()->where('candidate_application_id', $applicationId)->select('id'))
            ->orderBy('id')->get()->toBase();

        if (! $transfers->contains('humiq_status', 'rejected') || $this->isClosed($applicationId)) {
            return collect();
        }

        $waiting = $transfers->groupBy('document_type')->flatMap($this->unanswered(...));

        if ($waiting->isEmpty()) {
            return $waiting;
        }

        $neverSent = $this->filesNow($transfers)->reject(fn (array $file): bool => $transfers->contains(fn (IntegrationDocumentTransfer $transfer): bool => $transfer->document_type === $file['type'] && $transfer->sha256 === $file['sha256']))->countBy('type');

        return $waiting->groupBy('document_type')->flatMap(fn (Collection $requests, string $type): Collection => $requests->values()
            ->map(fn (IntegrationDocumentTransfer $request, int $position): HumiqCorrection => new HumiqCorrection($request, $position < ($neverSent[$type] ?? 0))))
            ->values();
    }

    /**
     * @return Collection<int, HumiqCorrection>
     */
    public function forCandidate(Candidate $candidate): Collection
    {
        return IntegrationOutboxEvent::query()
            ->where('candidate_id', $candidate->getKey())
            ->whereIn('id', self::eventsWithRejectedFiles())
            ->distinct()->pluck('candidate_application_id')->filter()
            ->flatMap(fn (int $applicationId): Collection => $this->open($applicationId))
            ->values();
    }

    /**
     * The applications whose hand-over HumIQ sent back, for the recruiters given (null: everybody's).
     *
     * @param  Collection<int, int>|null  $recruiterIds
     * @return Collection<int, int>
     */
    public function applicationsSentBack(?Collection $recruiterIds = null): Collection
    {
        return HumiqHandover::query()
            ->whereIn('status', HumiqHandoverStatus::openValues())
            ->when($recruiterIds !== null, fn (Builder $query) => $query->whereHas('candidateApplication', fn (Builder $application) => $application->whereIn('recruiter_id', $recruiterIds)))
            ->where(fn (Builder $either) => $either->where('action_by', 'sender')
                ->orWhereIn('candidate_application_id', IntegrationOutboxEvent::query()->whereIn('id', self::eventsWithRejectedFiles())->select('candidate_application_id')))
            ->get()->toBase()
            ->filter(fn (HumiqHandover $handover): bool => $handover->action_by === 'sender' || $this->open((int) $handover->candidate_application_id)->isNotEmpty())
            ->map(fn (HumiqHandover $handover): int => (int) $handover->candidate_application_id)
            ->values();
    }

    /**
     * Called for every document saved (ApiServiceProvider): announces only one that may answer HumIQ.
     */
    public function documentSaved(CandidateDocument $document): void
    {
        $isNewFile = $document->wasRecentlyCreated || $document->wasChanged(['file_path', 'status', 'document_type']);

        if ($isNewFile && $document->candidate_id !== null && $document->status !== DocumentStatus::Rejected && filled($document->file_path)) {
            $this->announce((int) $document->candidate_id);
        }
    }

    public function candidateSaved(Candidate $candidate): void
    {
        if ($candidate->wasChanged('resume_path') && filled($candidate->resume_path)) {
            $this->announce((int) $candidate->getKey());
        }
    }

    /**
     * A photo HumIQ sent back is replaced through the information form: the recruiter asks for changes and the candidate
     * sends a new one (ApiServiceProvider).
     */
    public function informationSheetSaved(CandidateInformationSheet $sheet): void
    {
        $isNewPhoto = $sheet->wasRecentlyCreated || $sheet->wasChanged(['photo_path', 'submitted_at', 'candidate_id']);

        if ($isNewPhoto && $sheet->candidate_id !== null && $sheet->submitted_at !== null && filled($sheet->photo_path)) {
            $this->announce((int) $sheet->candidate_id);
        }
    }

    /**
     * Once every file HumIQ asked for is in RMS and verified, tells whoever may hand over to send it; not while one is still
     * missing or to be verified, as the hand-over would be refused.
     */
    public function tellWhenReady(int $candidateId, ?int $uploadedByUserId): void
    {
        $handovers = HumiqHandover::query()->where('candidate_id', $candidateId)->whereIn('status', HumiqHandoverStatus::openValues())->get();

        foreach ($handovers as $handover) {
            $corrections = $this->open((int) $handover->candidate_application_id);

            if ($corrections->isNotEmpty() && $corrections->every->isReplaced && ! $this->awaitsVerification($handover)) {
                $this->notices->correctionsReady($handover, $corrections, $uploadedByUserId);
            }
        }
    }

    /**
     * Whether somebody who may not hand over can ask for it: the person has joined and was never handed over, or
     * HumIQ sent the hand-over back.
     */
    public function mayAsk(User $actor, CandidateJoining $joining): bool
    {
        if ((! $joining->isToCome() && ! $joining->awaitsHumiq()) || ! $actor->can('update', $joining) || $this->handovers->mayApprove($actor, $joining)) {
            return false;
        }

        return HumiqHandovers::forJoining($joining) === null ? $joining->status === JoiningStatus::Joined : $this->needsSendingAgain($joining);
    }

    /**
     * Whether a hand-over already made has to go to HumIQ once more: HumIQ sent it back or asks for a file, the last send
     * did not arrive, the details were verified again since, or a verified document is not in HumIQ (HumiqLateDocuments).
     * Otherwise RMS has nothing more to send.
     */
    public function needsSendingAgain(CandidateJoining $joining): bool
    {
        $handover = HumiqHandovers::forJoining($joining);

        if ($handover === null || ! $handover->status->isOpen() || ($joining->status === JoiningStatus::Joined && ! $joining->awaitsHumiq())) {
            return false;
        }

        return $handover->action_by === 'sender'
            || in_array($handover->outboxEvent?->status, [IntegrationOutboxStatus::Failed, IntegrationOutboxStatus::Dismissed], true)
            || $this->isVerifiedSince($handover)
            || $this->open((int) $joining->candidate_application_id)->isNotEmpty();
    }

    private function isVerifiedSince(HumiqHandover $handover): bool
    {
        return CandidateOnboardingDetail::query()->where('candidate_id', $handover->candidate_id)->where('details_verified_at', '>', $handover->handed_over_at)->exists()
            || $this->late->owed($handover)->isNotEmpty();
    }

    /**
     * The recruiter's part is done: asks whoever may hand over to send it to HumIQ.
     *
     * @return Collection<int, User> who was asked
     *
     * @throws DomainException when the actor may not ask, or something is still missing
     */
    public function askToHandOver(CandidateJoining $joining, User $actor): Collection
    {
        if (! $this->mayAsk($actor, $joining)) {
            throw new DomainException('There is nothing to ask for: the hand-over is on its way, closed, or yours to send, or the person is not marked as joined.');
        }

        $missing = [
            ...$this->handovers->problems($joining),
            ...$this->open((int) $joining->candidate_application_id)->reject->isReplaced->map(fn (HumiqCorrection $correction): string => $correction->line()),
        ];

        if ($missing !== []) {
            throw new DomainException('Not ready for HumIQ: '.implode(' ', $missing));
        }

        $handover = HumiqHandovers::forJoining($joining);
        $asked = $this->notices->askedToHandOver($joining, $handover, $actor);

        if ($asked->isEmpty()) {
            throw new DomainException('Nobody in RMS may hand this person over: it needs the joining.confirm and offers.release permissions.');
        }

        AuditLog::record($joining->candidateApplication->candidate, 'humiq_handover_asked_for', null, [
            'reference' => $handover?->reference,
            'application' => $joining->candidateApplication->application_code,
            'asked_user_ids' => $asked->pluck('id')->all(),
        ]);

        return $asked;
    }

    /**
     * The requests for one type of document that no later event answered, oldest first.
     *
     * @param  Collection<int, IntegrationDocumentTransfer>  $transfers  of one type, in the order they were sent
     * @return Collection<int, IntegrationDocumentTransfer>
     */
    private function unanswered(Collection $transfers): Collection
    {
        $files = $transfers->groupBy('sha256');
        $used = [];

        return $files
            ->filter(fn (Collection $sends): bool => $sends->contains('humiq_status', 'rejected'))
            ->sortBy(fn (Collection $sends): int => (int) $sends->max('integration_outbox_id'))
            ->reject(function (Collection $sends) use ($files, &$used): bool {
                $answer = $files->search(fn (Collection $later, string $sha256): bool => ! in_array($sha256, $used, true)
                    && $later->min('integration_outbox_id') > $sends->max('integration_outbox_id'));

                if ($answer === false) {
                    return false;
                }

                $used[] = $answer;

                return true;
            })
            ->map(fn (Collection $sends): IntegrationDocumentTransfer => $sends->last())
            ->values();
    }

    /**
     * @param  Collection<int, IntegrationDocumentTransfer>  $transfers
     * @return Collection<int, array{type: string, source: string, source_id: int, path: string, sha256: string, verified: bool|null}>
     */
    private function filesNow(Collection $transfers): Collection
    {
        $event = IntegrationOutboxEvent::query()->find($transfers->last()->integration_outbox_id);
        $offer = Offer::query()->find($event?->offer_id);
        $candidate = Candidate::query()->withTrashed()->find($event?->candidate_id);

        return collect($offer !== null && $candidate !== null ? $this->documents->files($offer, $candidate) : []);
    }

    private function awaitsVerification(HumiqHandover $handover): bool
    {
        return HumiqHandovers::needsDocuments() && $handover->candidate !== null && $this->verification->waitingDocuments($handover->candidate)->isNotEmpty();
    }

    private function isClosed(int $applicationId): bool
    {
        $handover = HumiqHandover::query()->where('candidate_application_id', $applicationId)->latest('id')->first();

        return $handover !== null && ! $handover->status->isOpen();
    }

    private function announce(int $candidateId): void
    {
        $isAwaited = IntegrationOutboxEvent::query()->where('candidate_id', $candidateId)->whereIn('id', self::eventsWithRejectedFiles())->exists();

        if ($isAwaited) {
            $uploader = auth()->user();

            HandoverDocumentUploaded::dispatch($candidateId, $uploader instanceof User ? (int) $uploader->getKey() : null);
        }
    }

    /**
     * @return Builder<IntegrationDocumentTransfer>
     */
    private static function eventsWithRejectedFiles(): Builder
    {
        return IntegrationDocumentTransfer::query()->where('humiq_status', 'rejected')->select('integration_outbox_id');
    }
}
