<?php

namespace App\Listeners;

use App\Enums\ApplicationStatus;
use App\Enums\OfferRevisionStatus;
use App\Enums\OfferStatus;
use App\Events\OfferRevisionReleased;
use App\Events\OfferRevisionRequested;
use App\Events\OfferStatusChanged;
use App\Listeners\Concerns\TellsStaff;
use App\Models\Offer;
use App\Models\OfferRevision;
use App\Models\User;
use App\Services\Notices\StaffAudience;
use App\Services\Notices\StaffNotices;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Collection;

/**
 * Tells whoever may release an offer that one is waiting, the recruiter what became of it, and the manager how the
 * candidate answered. Never the amount: a notice is read over someone's shoulder. Discovered automatically.
 */
class NotifyOfferTeam implements ShouldBeEncrypted, ShouldQueue
{
    use TellsStaff;

    private const string CATEGORY = 'Offers';

    public function __construct(
        private readonly StaffNotices $notices,
        private readonly StaffAudience $audience,
    ) {}

    public function shouldQueue(object $event): bool
    {
        return ! $event instanceof OfferStatusChanged || $event->to !== OfferStatus::Draft;
    }

    public function handleStatusChanged(OfferStatusChanged $event): void
    {
        $offer = $event->offer;

        if ($offer->status !== $event->to) {
            return;
        }

        $application = $offer->candidateApplication;
        $name = $application->candidate->full_name;
        $position = StaffNotices::position($application->requisition);
        $recruiter = $application->recruiter?->user;
        $actor = $event->actor?->user;
        $by = $event->actor !== null ? " by {$event->actor->fullName()}" : '';
        $change = (int) $offer->statusHistory()->reorder()->where('to_status', $event->to->value)->max('id');
        $tell = fn (iterable $people, string $title, string $body, string $color, bool $alsoByEmail = false) => $this->notices->tell(
            $people, self::CATEGORY, $title, $body, $color, $offer, "offer-{$event->to->value}-{$offer->id}-{$change}", $actor?->id, alsoByEmail: $alsoByEmail,
        );

        match ($event->to) {
            OfferStatus::Initiated => $tell($this->releasersFor($offer, $actor), 'Offer waiting for you to release', "The offer for {$name}, for {$position}, is ready{$by}. The candidate receives it once you release it.", 'warning', alsoByEmail: true),
            OfferStatus::Released => $tell([$recruiter], 'Offer released', "The offer for {$name}, for {$position}, has been released and is awaiting a response.", 'info'),
            OfferStatus::Accepted => $tell([$recruiter, $this->audience->managerOf($application)], 'Offer accepted', "{$name} has accepted the offer for {$position}.", 'success'),
            OfferStatus::Rejected => $tell([$recruiter, $this->audience->managerOf($application)], 'Offer rejected', "{$name} has rejected the offer for {$position}.".$this->comment($event->remarks), 'danger'),
            OfferStatus::Expired => $tell([$recruiter, $this->audience->managerOf($application)], 'Offer expired', "{$name} did not answer the offer for {$position} in time. Raise a new offer, or close the application.", 'warning'),
            OfferStatus::Withdrawn => $this->isWithdrawnOnItsOwn($offer)
                ? $tell([$recruiter], 'Offer withdrawn', "The offer for {$name}, for {$position}, was withdrawn{$by}.".StaffNotices::reason($event->remarks), 'warning')
                : null,
            default => null,
        };
    }

    public function handleRevisionRequested(OfferRevisionRequested $event): void
    {
        $offer = Offer::query()->find($event->offerId);
        $revision = OfferRevision::query()->find($event->revisionId);

        if ($offer === null || $revision?->status !== OfferRevisionStatus::Pending) {
            return;
        }

        $application = $offer->candidateApplication;
        $actor = $event->actorUserId !== null ? User::query()->find($event->actorUserId) : null;

        $this->notices->tell(
            $this->releasersFor($offer, $actor),
            self::CATEGORY,
            'Revised offer waiting for you to release',
            "The offer for {$application->candidate->full_name}, for ".StaffNotices::position($application->requisition).', was revised. The candidate receives it once you release it.'.StaffNotices::reason($revision->reason),
            'warning',
            $offer,
            "offer-revision-requested-{$revision->id}",
            $event->actorUserId,
            alsoByEmail: true,
        );
    }

    public function handleRevisionReleased(OfferRevisionReleased $event): void
    {
        $offer = Offer::query()->find($event->offerId);

        if ($offer === null) {
            return;
        }

        $application = $offer->candidateApplication;

        $this->notices->tell(
            [$application->recruiter?->user],
            self::CATEGORY,
            'Revised offer released',
            "The revised offer for {$application->candidate->full_name}, for ".StaffNotices::position($application->requisition).', has been released and is awaiting a response.',
            'info',
            $offer,
            "offer-revision-released-{$event->revisionId}",
            $event->actorUserId,
        );
    }

    /**
     * Nobody is asked when the person who prepared the offer may release it too.
     *
     * @return Collection<int, User>
     */
    private function releasersFor(Offer $offer, ?User $actor): Collection
    {
        return $actor?->can('release', $offer) ? collect() : $this->audience->releasersOf($offer);
    }

    /**
     * An offer is also withdrawn when its application closes or another offer is accepted: those have their own notice.
     */
    private function isWithdrawnOnItsOwn(Offer $offer): bool
    {
        return $offer->candidateApplication->status === ApplicationStatus::Active
            && $offer->candidateApplication->offers()->where('status', OfferStatus::Accepted->value)->doesntExist();
    }

    /**
     * What the candidate, or the colleague who recorded the answer, wrote with it.
     */
    private function comment(?string $remarks): string
    {
        $comment = str((string) $remarks)->after('Declined by the candidate through the offer link')->ltrim(': ')->trim();

        return $comment->isNotEmpty() ? ' Comment: '.$comment->squish()->limit(200) : '';
    }
}
