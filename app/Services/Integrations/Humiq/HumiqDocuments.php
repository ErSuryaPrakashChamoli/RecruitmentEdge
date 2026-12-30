<?php

namespace App\Services\Integrations\Humiq;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Models\Candidate;
use App\Models\CandidateDocument;
use App\Models\CandidateInformationSheet;
use App\Models\IntegrationDocumentTransfer;
use App\Models\IntegrationOutboxEvent;
use App\Models\Offer;
use App\Models\OfferAcceptance;
use App\Models\OfferLetter;
use App\Models\OfferLetterConversion;
use App\Services\OfferLetterIssuanceService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * The documents an offer event hands over to HumIQ — never inline, never a public or permanent link:
 *
 * - attach(): inside the event's transaction, one transfer row per file (the offer letter the
 *   candidate signed online, else the letter as issued, the résumé, the photo on the candidate's latest information form (type `photo`, which HumIQ keeps
 *   as their passport-size photograph) and the candidate documents of humiq.documents.types that were
 *   not rejected — never a salary slip or bank details), each
 *   with its SHA-256 and the event's link expiry (at most 24 hours);
 * - forPayload(): at send time, `{id, type, file_name, url, sha256, mime_type, size_bytes, verified}`
 *   per transfer (contract 1.1; a transfer written before 1.1 keeps its original `{type, file_name,
 *   url, sha256}`), the url a signed, read-only, expiring link to the opaque reference — built the
 *   same way on every attempt from what attach() stored, so a retried event carries the same body,
 *   and never stored or logged. `id` is stable per file (source and SHA-256), so HumIQ's
 *   document.correction_requested and status endpoint name the file RMS sent;
 * - file(): the download serves the file only while its link is valid and its content still matches
 *   the announced SHA-256.
 *
 * The links are built from APP_URL, which ProductionPreflight requires to be the public https://
 * origin, so HumIQ (public HTTPS only, no redirects) can fetch them.
 */
class HumiqDocuments
{
    /**
     * Candidate documents that stay in RMS whatever humiq.documents.types lists: pay and bank data, the proofs of what the
     * candidate earned before included.
     *
     * @var list<DocumentType>
     */
    public const array NEVER_HANDED_OVER = [DocumentType::SalarySlip, DocumentType::BankStatement, DocumentType::PreviousOfferLetter, DocumentType::OtherPayProof, DocumentType::BankDetails];

    public function __construct(private readonly OfferLetterIssuanceService $letters) {}

    /**
     * The types of candidate documents that go to HumIQ.
     *
     * @return list<string>
     */
    public static function types(): array
    {
        return array_values(array_diff((array) config('humiq.documents.types', []), array_map(fn (DocumentType $type): string => $type->value, self::NEVER_HANDED_OVER)));
    }

    public static function linkExpiry(): Carbon
    {
        return now()->addHours(min(24, max(1, (int) config('humiq.documents.link_hours', 24))))->startOfSecond();
    }

    /**
     * @param  list<int>|null  $onlyDocuments  the candidate documents that go alone (HumiqLateDocuments); null: everything
     */
    public function attach(IntegrationOutboxEvent $event, Offer $offer, Candidate $candidate, bool $onlySignedLetter = false, ?array $onlyDocuments = null): void
    {
        $expiresAt = $event->documents_expire_at ?? self::linkExpiry();
        $disk = Storage::disk('local');
        $counts = [];

        foreach ($this->files($offer, $candidate) as ['type' => $type, 'source' => $source, 'source_id' => $sourceId, 'path' => $path, 'sha256' => $sha256, 'verified' => $verified]) {
            if ($onlySignedLetter && $source !== IntegrationDocumentTransfer::SOURCE_SIGNED_OFFER_LETTER) {
                continue;
            }

            if ($onlyDocuments !== null && ($source !== IntegrationDocumentTransfer::SOURCE_CANDIDATE_DOCUMENT || ! in_array($sourceId, $onlyDocuments, true))) {
                continue;
            }

            $counts[$type] = ($counts[$type] ?? 0) + 1;
            $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

            $event->documentTransfers()->create([
                'reference' => 'doc_'.Str::lower(Str::random(40)),
                'document_id' => self::documentId((int) $event->tenant_id, $source, $sourceId, $sha256),
                'document_type' => $type,
                'source_type' => $source,
                'source_id' => $sourceId,
                // HumIQ may have the letter as it was sent from an earlier event: the name tells the two apart.
                'file_name' => str_replace('_', '-', $source === IntegrationDocumentTransfer::SOURCE_SIGNED_OFFER_LETTER ? $source : $type).($counts[$type] > 1 ? '-'.$counts[$type] : '').($extension !== '' ? '.'.$extension : ''),
                'mime_type' => $disk->mimeType($path) ?: null,
                'size' => $disk->size($path),
                'sha256' => $sha256,
                'verified' => $verified,
                'expires_at' => $expiresAt,
            ]);
        }
    }

    /**
     * The files an event that carries documents hands over when it is recorded now.
     *
     * @return list<array{type: string, source: string, source_id: int, path: string, sha256: string, verified: bool|null}>
     */
    public function files(Offer $offer, Candidate $candidate): array
    {
        $documents = [];
        $conversion = $this->letters->pendingConversionFor($offer);
        $signed = self::signedLetterOf($offer);

        if ($signed !== null) {
            $documents[] = ['offer_letter', IntegrationDocumentTransfer::SOURCE_SIGNED_OFFER_LETTER, $signed->id, $signed->signed_letter_path, $signed->signed_letter_sha256, null];
        } elseif ($conversion !== null) {
            $documents[] = ['offer_letter', IntegrationDocumentTransfer::SOURCE_OFFER_LETTER_CONVERSION, $conversion->id, $conversion->document_path, null, null];
        } elseif (($letter = $this->letters->latestFor($offer)) !== null) {
            $documents[] = ['offer_letter', IntegrationDocumentTransfer::SOURCE_OFFER_LETTER, $letter->id, $letter->file_path, $letter->sha256, null];
        }

        if (filled($candidate->resume_path)) {
            $documents[] = ['resume', IntegrationDocumentTransfer::SOURCE_RESUME, $candidate->id, $candidate->resume_path, null, null];
        }

        $sheet = $candidate->latestInformationSheet()->first(['candidate_information_sheets.id', 'candidate_information_sheets.photo_path']);

        if (filled($sheet?->photo_path)) {
            $documents[] = ['photo', IntegrationDocumentTransfer::SOURCE_INFORMATION_SHEET_PHOTO, $sheet->id, $sheet->photo_path, null, null];
        }

        CandidateDocument::query()->where('candidate_id', $candidate->id)->whereIn('document_type', self::types())
            ->where(fn ($query) => $query->whereNull('status')->orWhere('status', '!=', DocumentStatus::Rejected->value))
            ->orderBy('id')->get()
            ->each(function (CandidateDocument $document) use (&$documents): void {
                $documents[] = [$document->document_type->value, IntegrationDocumentTransfer::SOURCE_CANDIDATE_DOCUMENT, $document->id, $document->file_path, null, $document->status === DocumentStatus::Verified];
            });

        $files = [];

        foreach ($documents as [$type, $source, $sourceId, $path, $sha256, $verified]) {
            if (blank($path) || ! Storage::disk('local')->exists($path)) {
                continue;
            }

            $files[] = ['type' => $type, 'source' => $source, 'source_id' => (int) $sourceId, 'path' => (string) $path, 'sha256' => $sha256 ?? self::hash($path), 'verified' => $verified];
        }

        return $files;
    }

    /**
     * The verified documents that should go to HumIQ but cannot, because their file is no longer in the storage.
     *
     * @return list<string>
     */
    public static function withoutFile(Candidate $candidate): array
    {
        return CandidateDocument::query()->where('candidate_id', $candidate->id)->whereIn('document_type', self::types())
            ->where('status', DocumentStatus::Verified)->orderBy('id')->get()
            ->reject(fn (CandidateDocument $document): bool => filled($document->file_path) && Storage::disk('local')->exists($document->file_path))
            ->map(fn (CandidateDocument $document): string => $document->document_type->label())->unique()->values()->all();
    }

    /**
     * The acceptance whose signed copy of the letter is there to hand over, or null when there is none (yet).
     */
    public static function signedLetterOf(Offer $offer): ?OfferAcceptance
    {
        $acceptance = OfferAcceptance::latestOf($offer);

        return $acceptance?->signedLetter() !== null ? $acceptance : null;
    }

    /**
     * Why the letter the candidate signed online cannot go to HumIQ yet, or null when it can, or when they signed none
     * online (an answer on paper, or a letter from before letters were signed online): then the letter as issued goes.
     */
    public static function signedLetterProblem(Offer $offer): ?string
    {
        $acceptance = OfferAcceptance::latestOf($offer);

        return match (true) {
            $acceptance === null, $acceptance->signed_letter_status === OfferAcceptance::UNAVAILABLE => null,
            $acceptance->awaitsSignedLetter() => 'The offer letter with the candidate\'s signature is not made yet. Open the offer, press "Make Signed Letter" and try again in a minute.',
            $acceptance->signedLetter() === null => 'The offer letter with the candidate\'s signature is missing from the storage, or was changed. Ask an administrator to restore the file.',
            default => null,
        };
    }

    /**
     * The id RMS gives a handed-over file: opaque (no database id leaves RMS), and the same for the
     * same source file with the same content in every event, so HumIQ — which treats a new SHA-256
     * as a new document — names it back unambiguously.
     */
    public static function documentId(int $tenantId, string $source, int $sourceId, string $sha256): string
    {
        return 'DOC-'.strtoupper(substr(hash('sha256', $tenantId.'|'.$source.'|'.$sourceId.'|'.$sha256), 0, 24));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function forPayload(IntegrationOutboxEvent $event): array
    {
        return $event->documentTransfers()->orderBy('id')->get()
            ->map(fn (IntegrationDocumentTransfer $transfer): array => $transfer->document_id === null
                // Written before contract 1.1: the same body as its earlier attempts (HumIQ compares it).
                ? ['type' => $transfer->document_type, 'file_name' => $transfer->file_name, 'url' => $this->url($transfer), 'sha256' => $transfer->sha256]
                : array_filter([
                    'id' => $transfer->document_id,
                    'type' => $transfer->document_type,
                    'file_name' => $transfer->file_name,
                    'url' => $this->url($transfer),
                    'sha256' => $transfer->sha256,
                    'mime_type' => $transfer->mime_type,
                    'size_bytes' => $transfer->size !== null ? (int) $transfer->size : null,
                    'verified' => $transfer->verified,
                ], fn (mixed $value): bool => $value !== null))
            ->values()->all();
    }

    public function url(IntegrationDocumentTransfer $transfer): string
    {
        return URL::temporarySignedRoute('api.v1.humiq.documents.show', $transfer->expires_at, ['reference' => $transfer->reference]);
    }

    /**
     * The stored file behind a transfer, while it still matches its SHA-256.
     *
     * @return array{path: string, name: string, mime: string}|null
     */
    public function file(IntegrationDocumentTransfer $transfer): ?array
    {
        $path = match ($transfer->source_type) {
            IntegrationDocumentTransfer::SOURCE_OFFER_LETTER => OfferLetter::query()->whereKey($transfer->source_id)->value('file_path'),
            IntegrationDocumentTransfer::SOURCE_OFFER_LETTER_CONVERSION => OfferLetterConversion::query()->whereKey($transfer->source_id)->value('document_path'),
            IntegrationDocumentTransfer::SOURCE_SIGNED_OFFER_LETTER => OfferAcceptance::query()->whereKey($transfer->source_id)->value('signed_letter_path'),
            IntegrationDocumentTransfer::SOURCE_CANDIDATE_DOCUMENT => CandidateDocument::query()->whereKey($transfer->source_id)->value('file_path'),
            IntegrationDocumentTransfer::SOURCE_RESUME => Candidate::query()->withTrashed()->whereKey($transfer->source_id)->value('resume_path'),
            IntegrationDocumentTransfer::SOURCE_INFORMATION_SHEET_PHOTO => CandidateInformationSheet::query()->whereKey($transfer->source_id)->value('photo_path'),
            default => null,
        };

        if (blank($path) || ! Storage::disk('local')->exists($path) || ! hash_equals($transfer->sha256, self::hash($path))) {
            return null;
        }

        return ['path' => (string) $path, 'name' => $transfer->file_name, 'mime' => $transfer->mime_type ?? 'application/octet-stream'];
    }

    public static function hash(string $path): string
    {
        $stream = Storage::disk('local')->readStream($path);
        $context = hash_init('sha256');
        hash_update_stream($context, $stream);
        fclose($stream);

        return hash_final($context);
    }
}
