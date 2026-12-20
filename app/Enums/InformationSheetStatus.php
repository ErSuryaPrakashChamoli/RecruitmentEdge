<?php

namespace App\Enums;

/**
 * Where a candidate's information sheet stands, read from its record (CandidateInformationSheet::status()).
 */
enum InformationSheetStatus: string
{
    case Waiting = 'waiting';
    case Expired = 'expired';
    case NeedsCheck = 'needs_check';
    case Received = 'received';
    case ChangesAsked = 'changes_asked';

    public function label(): string
    {
        return match ($this) {
            self::Waiting => 'Waiting for candidate',
            self::Expired => 'Link expired',
            self::NeedsCheck => 'Check needed',
            self::Received => 'Received',
            self::ChangesAsked => 'Changes asked',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Waiting => 'info',
            self::Expired => 'gray',
            self::NeedsCheck, self::ChangesAsked => 'warning',
            self::Received => 'success',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $status): array => [$status->value => $status->label()])->all();
    }
}
