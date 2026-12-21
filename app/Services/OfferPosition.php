<?php

namespace App\Services;

use App\Models\CandidateApplication;
use App\Models\Offer;

/**
 * The position an offer is for, as far as it decides which offer letter and salary structure it gets
 * (App\Models\Concerns\ForPositions). Designation and location are the offer's own, else the requisition's.
 */
final readonly class OfferPosition
{
    public function __construct(
        public ?string $employmentType = null,
        public ?int $departmentId = null,
        public ?int $designationId = null,
        public ?int $locationId = null,
    ) {}

    public static function of(Offer $offer): self
    {
        return self::forTerms($offer->candidateApplication, $offer->designation_id, $offer->location_id);
    }

    public static function forTerms(?CandidateApplication $application, mixed $designationId, mixed $locationId): self
    {
        $requisition = $application?->requisition;

        return new self(
            employmentType: $requisition?->employment_type?->value,
            departmentId: $requisition?->department_id,
            designationId: (int) ($designationId ?: $requisition?->designation_id) ?: null,
            locationId: (int) ($locationId ?: $requisition?->location_id) ?: null,
        );
    }
}
