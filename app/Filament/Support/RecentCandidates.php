<?php

namespace App\Filament\Support;

use App\Services\Tenancy\TenantContext;

/**
 * The candidates a person opened last, for the command search. Only ids, kept in their session per organisation; names
 * are read through the candidate scope each time, so someone who lost access sees nothing.
 */
class RecentCandidates
{
    private const int KEPT = 6;

    public static function remember(int $candidateId): void
    {
        session()->put(self::key(), array_slice([$candidateId, ...array_diff(self::ids(), [$candidateId])], 0, self::KEPT));
    }

    /**
     * @return list<int>
     */
    public static function ids(): array
    {
        return array_values(array_filter((array) session()->get(self::key(), []), is_int(...)));
    }

    private static function key(): string
    {
        return 'recent_candidates.'.(TenantContext::current()->id() ?? 0);
    }
}
