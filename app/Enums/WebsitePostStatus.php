<?php

namespace App\Enums;

/**
 * A blog post: a draft only the website team sees, or published (live once its publish date has come).
 */
enum WebsitePostStatus: string
{
    case Draft = 'draft';
    case Published = 'published';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Published => 'Published',
        };
    }
}
