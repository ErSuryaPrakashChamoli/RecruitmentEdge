<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A document an outbox event hands over to HumIQ: which file (an issued offer letter, a candidate
 * document or the résumé), its SHA-256 when the event was written, the expiry of its signed link,
 * and whether HumIQ fetched it. HumIQ reaches the file only through a signed, expiring,
 * read-only link built from the opaque reference; the link itself is never stored or logged.
 *
 * Contract 1.1: document_id is the id RMS sends with the file (one per file: the same source and
 * SHA-256 always carry the same id); HumIQ returns it in document.correction_requested and its
 * status endpoint. humiq_status / correction are HumIQ HR's verdict (pending, verified, rejected
 * with HR's note); humiq_transfer / humiq_problem whether the file arrived there at all (queued, stored,
 * failed, refused) and why not; `verified` is whether RMS had verified the file when it was handed over.
 */
#[Fillable([
    'integration_outbox_id', 'reference', 'document_id', 'document_type', 'source_type', 'source_id', 'file_name', 'mime_type', 'size', 'sha256', 'verified', 'expires_at',
    'humiq_status', 'humiq_transfer', 'humiq_problem', 'correction', 'correction_requested_at',
])]
class IntegrationDocumentTransfer extends Model
{
    use BelongsToTenant;

    public const string SOURCE_OFFER_LETTER = 'offer_letter';

    /**
     * A Word offer letter still being converted to PDF: the filled .docx (ConvertOfferLetterJob).
     */
    public const string SOURCE_OFFER_LETTER_CONVERSION = 'offer_letter_conversion';

    /**
     * The copy of the offer letter with the candidate's signature (OfferAcceptance; owner, 2026-12-30).
     */
    public const string SOURCE_SIGNED_OFFER_LETTER = 'signed_offer_letter';

    public const string SOURCE_CANDIDATE_DOCUMENT = 'candidate_document';

    public const string SOURCE_RESUME = 'resume';

    /**
     * The photo on the candidate's latest information form (owner, 2026-12-23: HumIQ shows it beside the employee's name).
     */
    public const string SOURCE_INFORMATION_SHEET_PHOTO = 'information_sheet_photo';

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'first_fetched_at' => 'datetime',
            'last_fetched_at' => 'datetime',
            'verified' => 'boolean',
            'correction_requested_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<IntegrationOutboxEvent, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(IntegrationOutboxEvent::class, 'integration_outbox_id');
    }

    /**
     * offered (link live, not fetched) | fetched | expired (link ended, never fetched)
     */
    public function transferStatus(): string
    {
        return match (true) {
            $this->fetch_count > 0 => 'fetched',
            $this->expires_at->isPast() => 'expired',
            default => 'offered',
        };
    }
}
