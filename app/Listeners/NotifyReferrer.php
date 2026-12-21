<?php

namespace App\Listeners;

use App\Enums\ReferralStatus;
use App\Events\ReferralStatusChanged;
use App\Listeners\Concerns\TellsStaff;
use App\Services\Notices\StaffNotices;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Tells the employee who referred someone how it went, at the steps that mean something to them. Why a candidate was
 * rejected stays with the recruiters. Discovered automatically.
 */
class NotifyReferrer implements ShouldBeEncrypted, ShouldQueue
{
    use TellsStaff;

    public function __construct(private readonly StaffNotices $notices) {}

    public function shouldQueue(object $event): bool
    {
        return $event instanceof ReferralStatusChanged && self::words($event->to) !== null;
    }

    public function handle(ReferralStatusChanged $event): void
    {
        $referral = $event->referral;
        $words = self::words($event->to);

        // The recruiter of the application hears of every step as its recruiter.
        if ($words === null || $referral->status !== $event->to || $referral->referrer_id === $referral->candidateApplication?->recruiter_id) {
            return;
        }

        [$title, $body, $color] = $words;

        $this->notices->tell(
            [$referral->referrer?->user],
            'Referrals',
            $title,
            "{$referral->candidate->full_name}, whom you referred".($referral->requisition !== null ? ' for '.StaffNotices::position($referral->requisition) : '').", {$body}",
            $color,
            $referral,
            "referral-{$referral->id}-{$event->to->value}",
            $event->actor?->user?->id,
        );
    }

    /**
     * @return array{0: string, 1: string, 2: string}|null
     */
    private static function words(ReferralStatus $status): ?array
    {
        return match ($status) {
            ReferralStatus::InProcess => ['Your referral is being considered', 'is now in the hiring process.', 'info'],
            ReferralStatus::Selected => ['Your referral was selected', 'was selected. Thank you.', 'success'],
            ReferralStatus::Joined => ['Your referral joined', 'has joined. Thank you.', 'success'],
            ReferralStatus::Rejected => ['Your referral was not selected', 'was not selected this time. Thank you for the referral.', 'info'],
            ReferralStatus::DidNotJoin => ['Your referral did not join', 'will not be joining.', 'info'],
            default => null,
        };
    }
}
