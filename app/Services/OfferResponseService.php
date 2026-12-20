<?php

namespace App\Services;

use App\Enums\ApplicationStatus;
use App\Enums\OfferRevisionStatus;
use App\Enums\OfferStatus;
use App\Enums\OpeningStep;
use App\Enums\RejectionCategory;
use App\Mail\CandidateOfferLink;
use App\Models\AuditLog;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\CandidatePortalAccount;
use App\Models\Offer;
use App\Models\OfferLetter;
use App\Models\RecruitmentRejectionReason;
use App\Services\Lifecycle\RowLock;
use App\Services\Metrics\MetricPeriod;
use App\Services\Openings\RequisitionOpenings;
use Carbon\CarbonImmutable;
use Closure;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

/**
 * The candidate's own answer to an offer (owner, 2026-12-19; decision D8.10-016). A released offer is emailed as a
 * private signed link; the candidate reads it there and accepts or declines, and OfferService::moveTo() does the rest
 * (stage, joining record, alerts), so nobody marks the answer by hand.
 *
 * - The link is the credential and is never shown to staff: an answer through it counts as the candidate's own.
 * - An answer is to the terms the candidate was shown. release() numbers them; a revision released meanwhile is refused.
 * - Who answered, when, from which address and on which letter is audited. An answer given on paper is still recorded by
 *   staff on the offer, under their own name.
 */
class OfferResponseService
{
    /**
     * How long the link works for an offer without a last date.
     */
    public const int VALID_DAYS = 30;

    public function __construct(
        private readonly OfferService $offers,
        private readonly OfferLetterIssuanceService $letters,
        private readonly RequisitionOpenings $openings,
    ) {}

    /**
     * Emails the candidate the link to read and answer their released offer.
     *
     * @throws DomainException when there is nothing to answer, or nowhere to send it
     */
    public function sendLink(Offer $offer): void
    {
        if ($offer->status !== OfferStatus::Released) {
            throw new DomainException("The offer is {$offer->status->label()}: there is nothing for the candidate to answer.");
        }

        if ($this->hasLapsed($offer)) {
            throw new DomainException('The last date of this offer has passed. Request a revision with a new date first.');
        }

        $candidate = $offer->candidateApplication->candidate;

        if (blank($candidate->email)) {
            throw new DomainException('The candidate has no email address. Add it to their record, then send the link.');
        }

        Mail::to($candidate->email)->send(new CandidateOfferLink(
            $candidate->full_name,
            $this->link($offer),
            $this->position($offer),
            $offer->offer_expiry?->format('j F Y'),
        ));

        AuditLog::record($offer, 'offer_link_sent', null, ['email' => $candidate->email, 'release' => $this->release($offer)]);
    }

    public function link(Offer $offer): string
    {
        return URL::temporarySignedRoute('portal.offers.show', $this->linkExpiry($offer), ['offer' => $offer->offer_code]);
    }

    public function linkExpiry(Offer $offer): CarbonImmutable
    {
        return $offer->offer_expiry !== null
            ? CarbonImmutable::parse($offer->offer_expiry->toDateString(), MetricPeriod::timezone())->endOfDay()
            : CarbonImmutable::now()->addDays(self::VALID_DAYS);
    }

    /**
     * Why the candidate cannot answer now, in words for the candidate, or null when they can.
     */
    public function blocker(Offer $offer): ?string
    {
        return match (true) {
            $offer->status === OfferStatus::Accepted => 'You have already accepted this offer.',
            $offer->status === OfferStatus::Rejected => 'This offer was declined.',
            $offer->status !== OfferStatus::Released || $this->hasLapsed($offer) => 'This offer is no longer open. Please contact your recruiter.',
            $offer->candidateApplication->status !== ApplicationStatus::Active => 'This offer cannot be answered right now. Please contact your recruiter.',
            $this->openings->blocker($offer->candidateApplication, OpeningStep::Accepted) !== null => 'This position has been filled in the meantime. Please contact your recruiter.',
            default => null,
        };
    }

    /**
     * Which release of the offer is in force: the first is 1, every released revision counts on.
     */
    public function release(Offer $offer): int
    {
        return $offer->statusHistory()->where('to_status', OfferStatus::Released->value)->count();
    }

    /**
     * The issued letter of the terms in force, or null while it is being made or could not be made. Never the letter of
     * an earlier release.
     */
    public function letter(Offer $offer): ?OfferLetter
    {
        $revision = (int) ($offer->revisions()->where('status', OfferRevisionStatus::Released->value)->max('revision') ?? 1);
        $letter = $this->letters->latestFor($offer);

        return $letter !== null && (int) $letter->revision === $revision ? $letter : null;
    }

    public function position(Offer $offer): string
    {
        return $offer->designation?->name ?? $offer->candidateApplication->requisition?->designation?->name ?? 'your new role';
    }

    /**
     * @throws DomainException in words for the candidate
     */
    public function accept(Offer $offer, int $release): void
    {
        $this->answer($offer, $release, 'offer_accepted_by_candidate', fn () => $this->offers->moveTo($offer, OfferStatus::Accepted, remarks: 'Accepted by the candidate through the offer link'));
    }

    /**
     * @throws DomainException in words for the candidate
     */
    public function decline(Offer $offer, int $release, ?string $comment = null): void
    {
        $reason = $this->declineReason();

        if ($reason === null) {
            throw new DomainException('Your answer could not be saved. Please tell your recruiter.');
        }

        $remarks = 'Declined by the candidate through the offer link'.(filled($comment) ? ': '.trim($comment) : '');

        $this->answer($offer, $release, 'offer_declined_by_candidate', fn () => $this->offers->moveTo($offer, OfferStatus::Rejected, remarks: $remarks, rejectionReason: $reason));
    }

    /**
     * Decided on the latest committed offer, under the same locks and in the same order as OfferService::moveTo().
     */
    private function answer(Offer $offer, int $release, string $action, Closure $move): void
    {
        $application = $offer->candidateApplication;

        DB::transaction(function () use ($offer, $application, $release, $action, $move): void {
            $this->openings->lock($application->requisition_id);
            RowLock::fresh($application);
            RowLock::fresh($offer);

            if (($blocker = $this->blocker($offer)) !== null) {
                throw new DomainException($blocker);
            }

            if ($this->release($offer) !== $release) {
                throw new DomainException('This offer was changed after you opened it. Please read it again before you answer.');
            }

            AuditLog::asCandidate($this->candidateActor($offer->candidateApplication), function () use ($offer, $release, $action, $move): void {
                $move();

                AuditLog::record($offer, $action, null, ['release' => $release, 'letter_sha256' => $this->letter($offer)?->sha256]);
            });
        });
    }

    private function candidateActor(CandidateApplication $application): CandidatePortalAccount|Candidate
    {
        return CandidatePortalAccount::query()->where('candidate_id', $application->candidate_id)->first() ?? $application->candidate;
    }

    /**
     * The reason a declined offer is filed under: the client's oldest active Offer reason ("Offer Rejected" as
     * delivered), or any active one when they have none.
     */
    private function declineReason(): ?RecruitmentRejectionReason
    {
        $reasons = RecruitmentRejectionReason::query()->where('is_active', true)->orderBy('id')->get();

        return $reasons->firstWhere('category', RejectionCategory::Offer) ?? $reasons->first();
    }

    private function hasLapsed(Offer $offer): bool
    {
        return $offer->offer_expiry !== null && $offer->offer_expiry->toDateString() < MetricPeriod::now()->toDateString();
    }
}
