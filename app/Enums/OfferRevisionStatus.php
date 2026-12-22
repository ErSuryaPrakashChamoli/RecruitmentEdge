<?php

namespace App\Enums;

/**
 * Phase 8.3: lifecycle of a set of offer terms. Released is the terms currently in force;
 * Superseded is an earlier release replaced by a later one; Pending awaits release; Cancelled was
 * withdrawn before release. AwaitingApproval comes before Pending where the revised salary has to be approved first
 * (SalaryApprovals): only then may its terms still change, by the approvers.
 */
enum OfferRevisionStatus: string
{
    case AwaitingApproval = 'awaiting_approval';
    case Pending = 'pending';
    case Released = 'released';
    case Superseded = 'superseded';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::AwaitingApproval => 'Salary waiting for approval',
            self::Pending => 'Awaiting release',
            self::Released => 'Released (in force)',
            self::Superseded => 'Superseded',
            self::Cancelled => 'Cancelled',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::AwaitingApproval, self::Pending => 'warning',
            self::Released => 'success',
            self::Superseded, self::Cancelled => 'gray',
        };
    }

    /**
     * Proposed, and neither released nor cancelled yet.
     *
     * @return array<int, self>
     */
    public static function open(): array
    {
        return [self::AwaitingApproval, self::Pending];
    }
}
