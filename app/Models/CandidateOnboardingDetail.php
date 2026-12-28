<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Database\Factories\CandidateOnboardingDetailFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A selected candidate's details for the HR system (OnboardingSections): filled by the candidate through the preboarding
 * link or by the recruiter, handed over to HumIQ. Encrypted and hidden. Written only by CandidateOnboardingService, which
 * audits which sections changed, never the values — hence no Auditable trait.
 */
#[Fillable(['candidate_id', 'details_encrypted', 'requested_at', 'requested_by', 'reminded_at', 'submitted_at', 'all_in_at', 'correction_note', 'details_verified_at', 'details_verified_by'])]
#[Hidden(['details_encrypted'])]
class CandidateOnboardingDetail extends Model
{
    /** @use HasFactory<CandidateOnboardingDetailFactory> */
    use BelongsToTenant, HasFactory;

    protected function casts(): array
    {
        return [
            'details_encrypted' => 'encrypted:array',
            'requested_at' => 'datetime',
            'reminded_at' => 'datetime',
            'submitted_at' => 'datetime',
            'all_in_at' => 'datetime',
            'details_verified_at' => 'datetime',
        ];
    }

    /**
     * @return array<string, mixed> section => its fields or rows
     */
    public function details(): array
    {
        return (array) $this->details_encrypted;
    }

    /**
     * @return BelongsTo<Candidate, $this>
     */
    public function candidate(): BelongsTo
    {
        return $this->belongsTo(Candidate::class);
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'requested_by');
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function detailsVerifiedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'details_verified_by');
    }
}
