<?php

namespace App\Enums;

/**
 * The recruitment events RMS sends to HumIQ's Integration Hub (`POST` to config `humiq.events_path`),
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
    // Contract 1.1: RMS's formal hand-over of an accepted offer, approved by an authorised RMS user.
    case CandidateHandedOver = 'candidate.handed_over';
    // Contract 1.4 (owner, 2026-12-22): a person who joined has left; HumIQ's HR approves it, closes the employment and
    // settles the full and final. RMS takes back its own request while HumIQ has not acted on it.
    case SeparationRaised = 'separation.raised';
    case SeparationWithdrawn = 'separation.withdrawn';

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
            self::CandidateHandedOver => 'Candidate handed over',
            self::SeparationRaised => 'Separation raised',
            self::SeparationWithdrawn => 'Separation withdrawn',
        };
    }

    /**
     * Events that hand over the candidate's documents (offer letter and candidate files).
     */
    public function carriesDocuments(): bool
    {
        return in_array($this, [self::OfferReleased, self::OfferAccepted, self::OfferRevised, self::CandidateHandedOver], true);
    }
}
