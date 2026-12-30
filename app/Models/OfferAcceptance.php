<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Services\CandidateSignOff;
use Database\Factories\OfferAcceptanceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * The candidate's own acceptance of an offer, signed on the offer page (owner, 2026-12-23): the letter they read, the consent
 * they ticked, the picture of the signature they drew, and the copy of that letter with their signature in it. Written by
 * OfferResponseService; the signed copy by OfferLetterIssuanceService::makeSignedLetter(), once.
 */
#[Fillable([
    'offer_id', 'offer_letter_id', 'revision', 'consent', 'signature_path', 'signature_sha256', 'proved_by', 'ip_address',
    'user_agent', 'signed_at', 'signed_letter_status', 'signed_letter_path', 'signed_letter_sha256', 'signed_letter_size', 'error',
])]
class OfferAcceptance extends Model
{
    /** @use HasFactory<OfferAcceptanceFactory> */
    use BelongsToTenant, HasFactory;

    /** Where the signatures are kept, inside the organisation's own folder on the local (private) disk. */
    public const string DIRECTORY = 'offer-signatures';

    /** The signed copy is being made from a Word letter, on the documents queue. */
    public const string PENDING = 'pending';

    public const string READY = 'ready';

    public const string FAILED = 'failed';

    /** The letter was issued before signed copies were kept, so there is nothing to put the signature in. */
    public const string UNAVAILABLE = 'unavailable';

    protected function casts(): array
    {
        return [
            'signed_at' => 'datetime',
        ];
    }

    /**
     * The candidate's acceptance of the offer, or null when they did not sign it online.
     */
    public static function latestOf(Offer $offer): ?self
    {
        return self::query()->where('offer_id', $offer->id)->latest('id')->first();
    }

    /**
     * Whether the signed copy is still to be made, or could not be made: it can be made again from what was kept.
     */
    public function awaitsSignedLetter(): bool
    {
        return in_array($this->signed_letter_status, [self::PENDING, self::FAILED], true);
    }

    /**
     * The signed copy, or null while it is not made or when it no longer matches its recorded hash.
     */
    public function signedLetter(): ?string
    {
        if ($this->signed_letter_status !== self::READY || blank($this->signed_letter_path) || ! Storage::disk('local')->exists($this->signed_letter_path)) {
            return null;
        }

        $contents = (string) Storage::disk('local')->get($this->signed_letter_path);

        return hash('sha256', $contents) === $this->signed_letter_sha256 ? $contents : null;
    }

    /**
     * What goes into the candidate's place to sign in the letter.
     */
    public function signOff(): CandidateSignOff
    {
        return new CandidateSignOff(
            Storage::disk('local')->path($this->signature_path),
            (string) $this->offer->candidateApplication->candidate->full_name,
            $this->signed_at->toImmutable(),
        );
    }

    /**
     * @return BelongsTo<Offer, $this>
     */
    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }

    /**
     * The issued letter the candidate read and signed.
     *
     * @return BelongsTo<OfferLetter, $this>
     */
    public function letter(): BelongsTo
    {
        return $this->belongsTo(OfferLetter::class, 'offer_letter_id');
    }
}
