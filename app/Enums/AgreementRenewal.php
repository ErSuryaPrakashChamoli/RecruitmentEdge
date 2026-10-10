<?php

namespace App\Enums;

/**
 * Programme PB-006: what happens when an agreement's term ends. AutoRenew: the same terms continue
 * period after period until someone amends or cancels them. Expire: the agreement ends and the
 * subscription is cancelled at the end of its paid period.
 */
enum AgreementRenewal: string
{
    case AutoRenew = 'auto_renew';
    case Expire = 'expire';

    public function label(): string
    {
        return match ($this) {
            self::AutoRenew => 'Renews automatically on the same terms',
            self::Expire => 'Ends at the term end (subscription cancelled at period end)',
        };
    }
}
