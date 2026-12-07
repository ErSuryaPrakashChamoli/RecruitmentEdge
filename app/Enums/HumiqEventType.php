<?php

namespace App\Enums;

/**
 * The recruitment events RMS sends to HumIQ's Integration Hub (`POST /api/v1/integrations/{system}/events`),
 * named as HumIQ's RMS connection contract names them. One event per committed business change.
 */
enum HumiqEventType: string
{
    case OfferReleased = 'offer.released';
    case OfferAccepted = 'offer.accepted';
    case OfferRevised = 'offer.revised';
    case OfferWithdrawn = 'offer.withdrawn';
    case OfferDeclined = 'offer.declined';
    case JoiningDateChanged = 'joining.date_changed';
    case CandidateUpdated = 'candidate.updated';

    public function label(): string
    {
        return match ($this) {
            self::OfferReleased => 'Offer released',
            self::OfferAccepted => 'Offer accepted',
            self::OfferRevised => 'Offer revised',
            self::OfferWithdrawn => 'Offer withdrawn',
            self::OfferDeclined => 'Offer declined',
            self::JoiningDateChanged => 'Joining date changed',
            self::CandidateUpdated => 'Candidate updated',
        };
    }

    /**
     * Events that hand over the candidate's documents (offer letter and candidate files).
     */
    public function carriesDocuments(): bool
    {
        return in_array($this, [self::OfferReleased, self::OfferAccepted, self::OfferRevised], true);
    }
}
