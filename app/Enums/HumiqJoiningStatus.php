<?php

namespace App\Enums;

/**
 * Where the candidate stands in HumIQ, as its lifecycle webhooks report it.
 */
enum HumiqJoiningStatus: string
{
    case Upcoming = 'upcoming';
    case Joined = 'joined';
    case NotJoined = 'not_joined';

    public function label(): string
    {
        return match ($this) {
            self::Upcoming => 'Upcoming joiner',
            self::Joined => 'Joined',
            self::NotJoined => 'Not joined',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Joined => 'success',
            self::NotJoined => 'danger',
            self::Upcoming => 'info',
        };
    }
}
