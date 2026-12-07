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
 */
#[Fillable(['integration_outbox_id', 'reference', 'document_type', 'source_type', 'source_id', 'file_name', 'mime_type', 'size', 'sha256', 'expires_at'])]
class IntegrationDocumentTransfer extends Model
{
    use BelongsToTenant;

    public const string SOURCE_OFFER_LETTER = 'offer_letter';

    /**
     * A Word offer letter still being converted to PDF: the filled .docx (ConvertOfferLetterJob).
     */
    public const string SOURCE_OFFER_LETTER_CONVERSION = 'offer_letter_conversion';

    public const string SOURCE_CANDIDATE_DOCUMENT = 'candidate_document';

    public const string SOURCE_RESUME = 'resume';

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'first_fetched_at' => 'datetime',
            'last_fetched_at' => 'datetime',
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
