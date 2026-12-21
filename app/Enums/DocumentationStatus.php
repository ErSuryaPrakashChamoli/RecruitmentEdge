<?php

namespace App\Enums;

/**
 * How far the joining details and documents of a person who is still to join have come
 * (CandidateJoining::documentationStatus()).
 */
enum DocumentationStatus: string
{
    case NotAsked = 'not_asked';
    case Waiting = 'waiting';
    case ToVerify = 'to_verify';
    case Verified = 'verified';
    case HandedOver = 'handed_over';

    public function label(): string
    {
        return match ($this) {
            self::NotAsked => 'Not asked yet',
            self::Waiting => 'Waiting for candidate',
            self::ToVerify => 'To verify',
            self::Verified => 'Verified',
            self::HandedOver => 'Handed over',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::NotAsked => 'gray',
            self::Waiting => 'info',
            self::ToVerify => 'warning',
            self::Verified, self::HandedOver => 'success',
        };
    }
}
