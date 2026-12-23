<?php

namespace App\Enums;

/**
 * Structured separation reason (Phase 8.2 minimal separation record). Deliberately coarse: this
 * is not an HR separation module and records no detailed policy.
 */
enum SeparationReason: string
{
    case Resignation = 'resignation';
    case Termination = 'termination';
    case Abandoned = 'abandoned';
    case Layoff = 'layoff';
    case ContractEnd = 'contract_end';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Resignation => 'Resignation',
            self::Termination => 'Termination',
            self::Abandoned => 'Abandoned',
            self::Layoff => 'Layoff',
            self::ContractEnd => 'Contract end',
            self::Other => 'Other',
        };
    }

    /**
     * The kind of exit HumIQ opens for it (HumIQ's exit types). HumIQ's HR may choose another when approving.
     */
    public function humiqType(): string
    {
        return match ($this) {
            self::Resignation => 'resignation',
            self::Termination => 'termination',
            self::Abandoned => 'absconding',
            self::ContractEnd => 'contract_expiry',
            self::Layoff, self::Other => 'other',
        };
    }

    /**
     * The nearest reason for one of HumIQ's exit types (retirement, death and a mutual exit are "other" here).
     */
    public static function fromHumiqType(?string $type): self
    {
        return match ($type) {
            'resignation' => self::Resignation,
            'termination' => self::Termination,
            'absconding' => self::Abandoned,
            'contract_expiry' => self::ContractEnd,
            default => self::Other,
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $case) => [$case->value => $case->label()])->all();
    }
}
