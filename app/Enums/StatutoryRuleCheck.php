<?php

namespace App\Enums;

/**
 * How the figures of a statutory rule that comes with the system were checked before the release. None of it is a legal
 * adviser's opinion.
 */
enum StatutoryRuleCheck: string
{
    case OfficialText = 'official';
    case OtherSources = 'secondary';
    case NotConfirmed = 'open';

    public function label(): string
    {
        return match ($this) {
            self::OfficialText => 'Official text',
            self::OtherSources => 'Other sources',
            self::NotConfirmed => 'Not confirmed',
        };
    }

    public function explanation(): string
    {
        return match ($this) {
            self::OfficialText => 'Compared with the act, the notification or the authority\'s own website.',
            self::OtherSources => 'The official text could not be read. Other published sources agree on these figures.',
            self::NotConfirmed => 'No source was found that settles these figures. Ask your payroll adviser before you use them.',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::OfficialText => 'success',
            self::OtherSources => 'warning',
            self::NotConfirmed => 'danger',
        };
    }
}
