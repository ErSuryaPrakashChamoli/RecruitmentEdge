<?php

namespace App\Services\Integrations\Humiq;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Models\Candidate;
use App\Models\CandidateDocument;
use App\Models\IntegrationDocumentTransfer;
use App\Models\IntegrationOutboxEvent;
use App\Models\Offer;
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
 * - attach(): inside the event's transaction, one transfer row per file (the offer letter as issued,
 *   the résumé and the candidate documents of humiq.documents.types that were not rejected — never
 *   a salary slip or bank details), each
 *   with its SHA-256 and the event's link expiry (at most 24 hours);
 * - forPayload(): at send time, `{type, file_name, url, sha256}` per transfer, the url a signed,
 *   read-only, expiring link to the opaque reference — built the same way on every attempt, so a
 *   retried event carries the same body, and never stored or logged;
 * - file(): the download serves the file only while its link is valid and its content still matches
 *   the announced SHA-256.
 */
class HumiqDocuments
{
    /**
     * Candidate documents that stay in RMS whatever humiq.documents.types lists: pay and bank data.
     *
     * @var list<DocumentType>
     */
    public const array NEVER_HANDED_OVER = [DocumentType::SalarySlip, DocumentType::BankDetails];

    public function __construct(private readonly OfferLetterIssuanceService $letters) {}

    public static function linkExpiry(): Carbon
    {
        return now()->addHours(min(24, max(1, (int) config('humiq.documents.link_hours', 24))))->startOfSecond();
    }

    public function attach(IntegrationOutboxEvent $event, Offer $offer, Candidate $candidate): void
    {
        $expiresAt = $event->documents_expire_at ?? self::linkExpiry();
        $documents = [];
        $conversion = $this->letters->pendingConversionFor($offer);

        if ($conversion !== null) {
            $documents[] = ['offer_letter', IntegrationDocumentTransfer::SOURCE_OFFER_LETTER_CONVERSION, $conversion->id, $conversion->document_path, null];
        } elseif (($letter = $this->letters->latestFor($offer)) !== null) {
            $documents[] = ['offer_letter', IntegrationDocumentTransfer::SOURCE_OFFER_LETTER, $letter->id, $letter->file_path, $letter->sha256];
        }

        if (filled($candidate->resume_path)) {
            $documents[] = ['resume', IntegrationDocumentTransfer::SOURCE_RESUME, $candidate->id, $candidate->resume_path, null];
        }

        $types = array_values(array_diff((array) config('humiq.documents.types', []), array_map(fn (DocumentType $type): string => $type->value, self::NEVER_HANDED_OVER)));

        CandidateDocument::query()->where('candidate_id', $candidate->id)->whereIn('document_type', $types)
            ->where(fn ($query) => $query->whereNull('status')->orWhere('status', '!=', DocumentStatus::Rejected->value))
            ->orderBy('id')->get()
            ->each(function (CandidateDocument $document) use (&$documents): void {
                $documents[] = [$document->document_type->value, IntegrationDocumentTransfer::SOURCE_CANDIDATE_DOCUMENT, $document->id, $document->file_path, null];
            });

        $disk = Storage::disk('local');
        $counts = [];

        foreach ($documents as [$type, $source, $sourceId, $path, $sha256]) {
            if (blank($path) || ! $disk->exists($path)) {
                continue;
            }

            $counts[$type] = ($counts[$type] ?? 0) + 1;
            $extension = strtolower(pathinfo((string) $path, PATHINFO_EXTENSION));

            $event->documentTransfers()->create([
                'reference' => 'doc_'.Str::lower(Str::random(40)),
                'document_type' => $type,
                'source_type' => $source,
                'source_id' => $sourceId,
                'file_name' => str_replace('_', '-', $type).($counts[$type] > 1 ? '-'.$counts[$type] : '').($extension !== '' ? '.'.$extension : ''),
                'mime_type' => $disk->mimeType($path) ?: null,
                'size' => $disk->size($path),
                'sha256' => $sha256 ?? self::hash($path),
                'expires_at' => $expiresAt,
            ]);
        }
    }

    /**
     * @return list<array{type: string, file_name: string, url: string, sha256: string}>
     */
    public function forPayload(IntegrationOutboxEvent $event): array
    {
        return $event->documentTransfers()->orderBy('id')->get()
            ->map(fn (IntegrationDocumentTransfer $transfer): array => [
                'type' => $transfer->document_type,
                'file_name' => $transfer->file_name,
                'url' => $this->url($transfer),
                'sha256' => $transfer->sha256,
            ])->values()->all();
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
            IntegrationDocumentTransfer::SOURCE_CANDIDATE_DOCUMENT => CandidateDocument::query()->whereKey($transfer->source_id)->value('file_path'),
            IntegrationDocumentTransfer::SOURCE_RESUME => Candidate::query()->withTrashed()->whereKey($transfer->source_id)->value('resume_path'),
            default => null,
        };

        if (blank($path) || ! Storage::disk('local')->exists($path) || ! hash_equals($transfer->sha256, self::hash($path))) {
            return null;
        }

        return ['path' => (string) $path, 'name' => $transfer->file_name, 'mime' => $transfer->mime_type ?? 'application/octet-stream'];
    }

    private static function hash(string $path): string
    {
        $stream = Storage::disk('local')->readStream($path);
        $context = hash_init('sha256');
        hash_update_stream($context, $stream);
        fclose($stream);

        return hash_final($context);
    }
}
