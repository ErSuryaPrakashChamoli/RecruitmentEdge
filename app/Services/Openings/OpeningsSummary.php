<?php

namespace App\Services\Openings;

use App\Enums\OpeningStep;
use Illuminate\Support\Collection;

/**
 * A requisition's openings and who takes them up (RequisitionOpenings::summary()).
 */
final readonly class OpeningsSummary
{
    /**
     * @param  Collection<int, OpeningStep>  $holders  application id => how far that candidate has come
     */
    public function __construct(
        public int $openings,
        public Collection $holders,
    ) {}

    public function taken(): int
    {
        return $this->holders->count();
    }

    public function free(): int
    {
        return max(0, $this->openings - $this->taken());
    }

    /**
     * How many more candidates hold a place than there are openings: only where that happened before the limit existed.
     */
    public function tooMany(): int
    {
        return max(0, $this->taken() - $this->openings);
    }

    public function isFilled(): bool
    {
        return $this->reached(OpeningStep::Joined)->taken() >= $this->openings;
    }

    /**
     * Only those who have come at least this far, without one application.
     */
    public function reached(OpeningStep $step, ?int $exceptApplicationId = null): self
    {
        return new self($this->openings, $this->holders->filter(
            fn (OpeningStep $reached, int $applicationId): bool => $reached->value >= $step->value && $applicationId !== $exceptApplicationId,
        ));
    }

    /**
     * "2 joined, 1 offer released, 1 selected", furthest first; empty when nobody holds a place.
     */
    public function text(): string
    {
        return collect(OpeningStep::cases())
            ->reverse()
            ->map(fn (OpeningStep $step): array => [$step, $this->holders->filter(fn (OpeningStep $reached): bool => $reached === $step)->count()])
            ->filter(fn (array $counted): bool => $counted[1] > 0)
            ->map(fn (array $counted): string => $counted[0]->counted($counted[1]))
            ->implode(', ');
    }
}
