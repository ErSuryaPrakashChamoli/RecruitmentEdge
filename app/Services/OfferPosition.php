<?php

namespace App\Services;

use App\Enums\EmploymentType;
use App\Models\CandidateApplication;
use App\Models\Offer;

/**
 * The position an offer is for, as far as it decides which offer letter and salary structure it gets
 * (App\Models\Concerns\ForPositions). Designation, department, location and employment type are the offer's own, else the
 * requisition's.
 */
final readonly class OfferPosition
{
    /**
     * The terms of an offer that make up its position.
     *
     * @var array<int, string>
     */
    public const array TERMS = ['designation_id', 'department_id', 'location_id', 'employment_type'];

    public function __construct(
        public ?string $employmentType = null,
        public ?int $departmentId = null,
        public ?int $designationId = null,
        public ?int $locationId = null,
    ) {}

    public static function of(Offer $offer): self
    {
        return self::forTerms($offer->candidateApplication, $offer->only(self::TERMS));
    }

    /**
     * @param  array<string, mixed>  $terms  the offer's designation_id, department_id, location_id and employment_type, as far as it has them
     */
    public static function forTerms(?CandidateApplication $application, array $terms): self
    {
        $requisition = $application?->requisition;
        $type = $terms['employment_type'] ?? null;

        return new self(
            employmentType: ($type instanceof EmploymentType ? $type->value : (filled($type) ? (string) $type : null)) ?? $requisition?->employment_type?->value,
            departmentId: (int) (($terms['department_id'] ?? null) ?: $requisition?->department_id) ?: null,
            designationId: (int) (($terms['designation_id'] ?? null) ?: $requisition?->designation_id) ?: null,
            locationId: (int) (($terms['location_id'] ?? null) ?: $requisition?->location_id) ?: null,
        );
    }
}
