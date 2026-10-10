<?php

namespace App\Enums;

/**
 * Programme PB-015: a support case's progress — the customer-issue process of the programme:
 * investigate (with read-only diagnostics), reproduce on synthetic data, fix, verify, close.
 */
enum SupportCaseStatus: string
{
    case Open = 'open';
    case Investigating = 'investigating';
    case AwaitingCustomer = 'awaiting_customer';
    case FixInProgress = 'fix_in_progress';
    case AwaitingVerification = 'awaiting_verification';
    case Resolved = 'resolved';
    case Closed = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Open',
            self::Investigating => 'Investigating',
            self::AwaitingCustomer => 'Waiting for the customer',
            self::FixInProgress => 'Fix in progress',
            self::AwaitingVerification => 'Awaiting verification',
            self::Resolved => 'Resolved',
            self::Closed => 'Closed',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Open, self::Investigating => 'warning',
            self::AwaitingCustomer, self::FixInProgress, self::AwaitingVerification => 'info',
            self::Resolved => 'success',
            self::Closed => 'gray',
        };
    }

    public function isOpen(): bool
    {
        return ! in_array($this, [self::Resolved, self::Closed], true);
    }
}
