<?php

namespace App\Services\SalaryApprovals;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Models\Candidate;
use App\Models\CandidateDocument;
use App\Models\Offer;
use App\Services\Tenancy\TenantStorage;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The papers that support a proposed salary (owner, 2026-12-25): a salary slip, a bank statement, the offer letter of the
 * last employer or another document. The salary of a candidate who has worked before goes for approval only with one of them;
 * a fresher's needs none (owner, 2026-12-26). Its approvers open them on the request (CandidateDocumentPolicy::view()). They
 * are the candidate's documents, kept in RMS and never handed over to HumIQ (HumiqDocuments::NEVER_HANDED_OVER).
 */
final class SalaryProofs
{
    public const string MISSING = 'This candidate has worked before, so their salary goes for approval with at least one supporting document: a salary slip, a bank statement, the offer letter of their last employer or another document. Add one under "Supporting documents for the salary", or on the candidate\'s Documents tab.';

    private const string DIRECTORY = 'candidate-documents';

    /**
     * Whether the candidate has worked before, so that their salary needs a supporting document: as their latest information
     * form says, else as their record does.
     */
    public static function hasWorkedBefore(Candidate $candidate): bool
    {
        $details = $candidate->informationSheets()->first()?->details() ?? [];

        if (array_key_exists('is_fresher', $details)) {
            return ! $details['is_fresher'];
        }

        return (float) $candidate->total_experience > 0 || (float) $candidate->current_salary > 0;
    }

    /**
     * @return Collection<int, CandidateDocument> the latest first
     */
    public static function of(Candidate $candidate): Collection
    {
        return self::query($candidate)->latest('id')->get();
    }

    /**
     * Whether the candidate has worked before and nothing supports their salary yet: a refused paper does not count.
     */
    public static function areMissingFor(Candidate $candidate): bool
    {
        return self::hasWorkedBefore($candidate) && ! self::query($candidate)->where('status', '!=', DocumentStatus::Rejected->value)->exists();
    }

    /**
     * @throws DomainException when the candidate has worked before and nothing supports their salary yet
     */
    public static function ensureProvided(Candidate $candidate): void
    {
        if (self::areMissingFor($candidate)) {
            throw new DomainException(self::MISSING);
        }
    }

    /**
     * Keeps the papers sent with the salary of an offer as the candidate's documents. Inside the transaction that sends it:
     * when that is undone, the files go too.
     *
     * @param  list<array{document_type?: DocumentType|string|null, file?: UploadedFile|list<UploadedFile>|null}>  $proofs
     *
     * @throws DomainException when one is not a proof of pay, or no file of a kind staff may upload
     */
    public static function attach(Offer $offer, array $proofs): void
    {
        $candidate = $offer->candidateApplication->candidate;

        foreach ($proofs as $proof) {
            $type = ($proof['document_type'] ?? null) instanceof DocumentType ? $proof['document_type'] : DocumentType::tryFrom((string) ($proof['document_type'] ?? ''));
            $file = Arr::first(Arr::wrap($proof['file'] ?? null));

            if ($type === null || ! $type->isPayProof()) {
                throw new DomainException('Say what each supporting document is: a salary slip, a bank statement, the offer letter of the last employer or another document.');
            }

            if (! $file instanceof UploadedFile || ! in_array($file->getMimeType(), CandidateDocument::STAFF_UPLOAD_MIME_TYPES, true) || $file->getSize() > CandidateDocument::STAFF_UPLOAD_MAX_KB * 1024) {
                throw new DomainException('Each supporting document is a PDF, a Word file or a JPEG or PNG picture of up to 10 MB.');
            }

            $path = $file->store(TenantStorage::path(self::DIRECTORY), 'local');

            if (! is_string($path)) {
                throw new DomainException('A supporting document could not be saved. Choose it again.');
            }

            DB::afterRollBack(fn () => Storage::disk('local')->delete($path));

            $candidate->documents()->create([
                'document_type' => $type,
                'file_path' => $path,
                'status' => DocumentStatus::Submitted,
                'remarks' => "Sent with the salary of offer {$offer->offer_code}.",
            ]);
        }
    }

    /**
     * The candidate's proofs of pay that have a file, whether added with a salary or on their Documents tab.
     *
     * @return Builder<CandidateDocument>
     */
    private static function query(Candidate $candidate): Builder
    {
        return CandidateDocument::query()
            ->where('candidate_id', $candidate->id)
            ->whereNotNull('file_path')
            ->whereIn('document_type', array_map(fn (DocumentType $type): string => $type->value, DocumentType::payProofs()));
    }
}
