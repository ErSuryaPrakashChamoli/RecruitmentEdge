<?php

namespace App\Enums;

/**
 * How a rich-text offer letter looks as a PDF. A Word letter brings its own look.
 */
enum OfferLetterDesign: string
{
    case Plain = 'plain';
    case Letterhead = 'letterhead';

    public function label(): string
    {
        return match ($this) {
            self::Plain => 'Plain',
            self::Letterhead => 'With letterhead',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Plain => 'The letter only, as you wrote it.',
            self::Letterhead => 'Your company name on top and a footer below, on every page.',
        };
    }
}
