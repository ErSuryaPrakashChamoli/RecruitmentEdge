<?php

namespace App\Enums;

/**
 * Where a request to approve a salary stands (SalaryApproval).
 */
enum SalaryApprovalStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case SentBack = 'sent_back';
    case Closed = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Waiting for approval',
            self::Approved => 'Approved',
            self::SentBack => 'Sent back',
            self::Closed => 'Closed',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::Approved => 'success',
            self::SentBack => 'danger',
            self::Closed => 'gray',
        };
    }

    /**
     * While the salary is with the approvers, and once they agreed to it, nobody else changes it.
     */
    public function holdsTheSalary(): bool
    {
        return in_array($this, [self::Pending, self::Approved], true);
    }
}
