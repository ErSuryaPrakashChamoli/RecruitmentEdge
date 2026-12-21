<?php

namespace App\Enums;

/**
 * One level of a request to approve a salary (SalaryApprovalStep).
 */
enum SalaryApprovalStepStatus: string
{
    case Upcoming = 'upcoming';
    case Pending = 'pending';
    case Approved = 'approved';
    case SentBack = 'sent_back';
    case Closed = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::Upcoming => 'Comes later',
            self::Pending => 'Waiting',
            self::Approved => 'Approved',
            self::SentBack => 'Sent back',
            self::Closed => 'Not needed any more',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Upcoming, self::Closed => 'gray',
            self::Pending => 'warning',
            self::Approved => 'success',
            self::SentBack => 'danger',
        };
    }
}
