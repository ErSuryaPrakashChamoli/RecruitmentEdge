<?php

namespace App\Enums;

/**
 * Where RMS's formal hand-over (candidate.handed_over) stands, as HumIQ's acknowledgements and its
 * status endpoint report it:
 *
 * - Sent: approved in RMS and sent (or queued); HumIQ has not reported an outcome yet;
 * - OnHold: HumIQ parked it (handover.on_hold); its reasons say who acts — RMS (`sender`) or HumIQ HR;
 * - Rejected: HumIQ refused it or gave up (handover.rejected): fix it and send it again;
 * - Upcoming: HumIQ recorded it and has an upcoming joiner;
 * - Joined / NotJoined / Closed: over in HumIQ (of a Joined one only the employee code is still read).
 */
enum HumiqHandoverStatus: string
{
    case Sent = 'sent';
    case OnHold = 'on_hold';
    case Rejected = 'rejected';
    case Upcoming = 'upcoming';
    case Joined = 'joined';
    case NotJoined = 'not_joined';
    case Closed = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::Sent => 'Sent to HumIQ',
            self::OnHold => 'On hold in HumIQ',
            self::Rejected => 'Refused by HumIQ',
            self::Upcoming => 'Upcoming joiner in HumIQ',
            self::Joined => 'Joined',
            self::NotJoined => 'Not joining',
            self::Closed => 'Closed in HumIQ',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Sent => 'info',
            self::OnHold => 'warning',
            self::Rejected, self::NotJoined => 'danger',
            self::Upcoming => 'primary',
            self::Joined => 'success',
            self::Closed => 'gray',
        };
    }

    /**
     * Still open: HumIQ's view is reconciled daily and the hand-over may be sent again.
     */
    public function isOpen(): bool
    {
        return ! in_array($this, [self::Joined, self::NotJoined, self::Closed], true);
    }

    /**
     * @return list<string>
     */
    public static function openValues(): array
    {
        return array_values(array_map(fn (self $status): string => $status->value, array_filter(self::cases(), fn (self $status): bool => $status->isOpen())));
    }
}
