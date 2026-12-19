<?php

namespace App\Enums;

/**
 * Where a website enquiry ("talk to sales") stands with the sales team.
 */
enum WebsiteEnquiryStatus: string
{
    case New = 'new';
    case Contacted = 'contacted';
    case Qualified = 'qualified';
    case Closed = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::New => 'New',
            self::Contacted => 'Contacted',
            self::Qualified => 'Qualified',
            self::Closed => 'Closed',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::New => 'warning',
            self::Contacted => 'info',
            self::Qualified => 'success',
            self::Closed => 'gray',
        };
    }
}
