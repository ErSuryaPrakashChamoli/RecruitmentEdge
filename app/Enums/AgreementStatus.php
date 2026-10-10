<?php

namespace App\Enums;

/**
 * Programme PB-006: where a commercial agreement stands. Proposed → Approved (a second person
 * decided; it waits for its start date) → Active (its terms bill the subscription) → Superseded (an
 * amendment took over) or Expired (its term ended and it does not renew). Rejected and Withdrawn end
 * a proposal that never applied.
 */
enum AgreementStatus: string
{
    case Proposed = 'proposed';
    case Approved = 'approved';
    case Active = 'active';
    case Rejected = 'rejected';
    case Withdrawn = 'withdrawn';
    case Superseded = 'superseded';
    case Expired = 'expired';

    public function label(): string
    {
        return match ($this) {
            self::Proposed => 'Awaiting approval',
            self::Approved => 'Approved, not started',
            self::Active => 'In force',
            self::Rejected => 'Rejected',
            self::Withdrawn => 'Withdrawn',
            self::Superseded => 'Superseded',
            self::Expired => 'Expired',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Proposed, self::Approved => 'warning',
            self::Active => 'success',
            self::Rejected, self::Withdrawn, self::Superseded, self::Expired => 'gray',
        };
    }

    /**
     * Still able to take effect (one per tenant at a time).
     */
    public function isPending(): bool
    {
        return in_array($this, [self::Proposed, self::Approved], true);
    }
}
