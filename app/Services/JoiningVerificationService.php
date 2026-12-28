<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Models\AuditLog;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\CandidateDocument;
use App\Models\CandidateJoining;
use App\Models\User;
use App\Services\Integrations\Humiq\HumiqDocuments;
use App\Services\Integrations\Humiq\HumiqHandovers;
use App\Services\Lifecycle\RowLock;
use Closure;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The recruiter's check of what a selected candidate sent in, without which nobody is marked as joined (owner,
 * 2026-12-26) or handed over to HumIQ (owner, 2026-12-21): every document that goes to HumIQ, and the details themselves.
 *
 * - A refused document goes back to the candidate with the reason: their form opens again and they are emailed.
 * - Details that change after they were verified have to be verified again (CandidateOnboardingService::save()).
 * - CandidateJoining::documents_status follows the documents for as long as the person is still to join. Where the
 *   papers are not kept in RMS, staff set it on the joining.
 */
class JoiningVerificationService
{
    public function __construct(private readonly CandidateOnboardingService $onboarding) {}

    /**
     * The documents that go to HumIQ and nobody has verified or refused yet.
     *
     * @return Collection<int, CandidateDocument>
     */
    public function waitingDocuments(Candidate $candidate): Collection
    {
        return $this->documents((int) $candidate->id)->reject(fn (CandidateDocument $document): bool => $document->status === DocumentStatus::Verified)->values();
    }

    /**
     * What still has to be done about the joining's documents before the hand-over, or null. A document nobody has given
     * yet is not named here (CandidateOnboardingService::missing()).
     */
    public function documentProblem(CandidateJoining $joining, Candidate $candidate): ?string
    {
        $waiting = $this->waitingDocuments($candidate);

        return match (true) {
            $waiting->isNotEmpty() => 'Not verified yet: '.$waiting->map(fn (CandidateDocument $document): string => $document->document_type->label())->unique()->implode(', ').'.',
            $joining->documents_status === DocumentStatus::Verified,
            $this->documents((int) $candidate->id)->isNotEmpty(),
            $this->isMissingDocuments($candidate) => null,
            default => 'The joining documents are not verified yet.',
        };
    }

    /**
     * @throws DomainException when the actor may not
     */
    public function verifyDocument(CandidateDocument $document, User $actor): void
    {
        $this->authorise($document, $actor);

        $this->locked($document, function () use ($document, $actor): void {
            $document->update(['status' => DocumentStatus::Verified, 'verified_by' => $actor->employee_id, 'verified_at' => now()]);

            AuditLog::record($document, 'document_verified', null, ['document_type' => $document->document_type->value]);
        });
    }

    /**
     * Refuses a document. A person who is still to join is asked for a new copy by email.
     *
     * @param  string  $reason  in words the candidate reads
     * @return string|null why the candidate could not be asked, or null when they were
     *
     * @throws DomainException when the actor may not
     */
    public function rejectDocument(CandidateDocument $document, User $actor, string $reason): ?string
    {
        $this->authorise($document, $actor);

        $this->locked($document, function () use ($document, $reason): void {
            $document->update(['status' => DocumentStatus::Rejected, 'rejection_reason' => trim($reason), 'verified_by' => null, 'verified_at' => null]);

            AuditLog::record($document, 'document_rejected', null, ['document_type' => $document->document_type->value, 'reason' => trim($reason)]);
        });

        $joining = $this->onboarding->askableJoining((int) $document->candidate_id);

        if ($joining === null) {
            return 'This person is not about to join or already has, so nobody was asked for a new copy. Upload it here yourself.';
        }

        try {
            $this->onboarding->request($joining, $actor->employee);
        } catch (DomainException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /**
     * The recruiter read the details and they are right.
     *
     * @throws DomainException when the actor may not, or something is still missing
     */
    public function verifyDetails(CandidateJoining $joining, User $actor): void
    {
        if (! $actor->can('update', $joining)) {
            throw new DomainException('You cannot verify the details of this joining.');
        }

        // Once joined, details that change before HumIQ has the person are verified again for the hand-over.
        if (! $joining->isToCome() && ! $joining->awaitsHumiq()) {
            throw new DomainException("The joining is {$joining->status->label()}: there is nothing left to verify.");
        }

        $this->onboarding->markVerified($joining->candidateApplication->candidate, $actor->employee);
        $this->settleDocuments($joining);
    }

    /**
     * Called for every document saved or deleted.
     */
    public function documentChanged(CandidateDocument $document): void
    {
        // A document filed anew under another type counts no longer for the one it had.
        $before = $document->wasChanged('document_type') ? $document->getPrevious()['document_type'] ?? null : null;

        if ($document->candidate_id === null || array_intersect([$document->document_type?->value, $before], HumiqDocuments::types()) === []) {
            return;
        }

        if ($document->candidate !== null) {
            $this->onboarding->noteWhetherAllIn($document->candidate);
        }

        if (($joining = $this->onboarding->openJoining((int) $document->candidate_id)) !== null) {
            $this->settleDocuments($joining);
        }
    }

    /**
     * Brings documents_status in step with the documents: Verified once each is and none is missing, and no longer once
     * that has changed. What staff set by hand otherwise stays.
     */
    public function settleDocuments(CandidateJoining $joining): void
    {
        $candidate = $joining->candidateApplication?->candidate;

        if ($candidate === null || ! $joining->isToCome()) {
            return;
        }

        $documents = $this->documents((int) $candidate->id);
        $now = $joining->documents_status;
        $isWaiting = $documents->contains(fn (CandidateDocument $document): bool => $document->status !== DocumentStatus::Verified);
        $isMissing = $this->isMissingDocuments($candidate);

        $status = match (true) {
            $isMissing => in_array($now, [DocumentStatus::Submitted, DocumentStatus::Verified], true) ? DocumentStatus::Pending : $now,
            $isWaiting => $now === DocumentStatus::Verified ? DocumentStatus::Submitted : $now,
            $documents->isNotEmpty() || ! HumiqHandovers::needsDocuments() => DocumentStatus::Verified,
            default => $now,
        };

        if ($status !== $now) {
            $joining->update(['documents_status' => $status]);
        }
    }

    private function isMissingDocuments(Candidate $candidate): bool
    {
        $isRequired = in_array(OnboardingSections::DOCUMENTS, $this->onboarding->requiredSections(), true);

        return $isRequired && $this->onboarding->missing($candidate, [OnboardingSections::DOCUMENTS]) !== [];
    }

    /**
     * The documents that go to HumIQ, those refused left out.
     *
     * @return Collection<int, CandidateDocument>
     */
    private function documents(int $candidateId): Collection
    {
        return CandidateDocument::query()->where('candidate_id', $candidateId)->whereIn('document_type', HumiqDocuments::types())
            ->where(fn (Builder $query) => $query->whereNull('status')->orWhere('status', '!=', DocumentStatus::Rejected))
            ->orderBy('id')->get();
    }

    private function authorise(CandidateDocument $document, User $actor): void
    {
        if (! $actor->can('update', $document)) {
            throw new DomainException('You cannot verify or reject this document.');
        }
    }

    /**
     * Two documents of one person are decided one after the other, so the last one sees that all are verified.
     */
    private function locked(CandidateDocument $document, Closure $change): void
    {
        DB::transaction(function () use ($document, $change): void {
            $joining = $this->onboarding->openJoining((int) $document->candidate_id);

            if ($joining !== null) {
                RowLock::key(CandidateApplication::class, (int) $joining->candidate_application_id);
            }

            $change();
        });
    }
}
