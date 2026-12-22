<?php

namespace App\Models;

use App\Enums\HireSeparationAlert;
use App\Enums\HireSeparationSource;
use App\Enums\HireSeparationStatus;
use App\Enums\SeparationReason;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use Database\Factories\HireSeparationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person who joined through RMS has left (owner, 2026-12-22). Raised in RMS by whoever may (separations.raise, for a
 * hire they can see) and sent to HumIQ's HR for approval, who then closes the employment and settles the full and final;
 * or raised in HumIQ and told to RMS. Its reference (SEP-…) is what HumIQ keeps. How early the person left (alert) is
 * worked out once, from the joining day and the last working day. Written only by HireSeparationService.
 */
#[Fillable([
    'reference', 'candidate_joining_id', 'candidate_application_id', 'candidate_id', 'source', 'status', 'reason', 'humiq_type', 'remarks',
    'joined_on', 'last_working_day', 'days_served', 'alert', 'raised_by', 'raised_by_name', 'raised_at',
    'humiq_exit_number', 'humiq_note', 'humiq_updated_at', 'decided_at', 'completed_at', 'withdrawn_by', 'withdrawn_at', 'withdrawal_reason',
])]
class HireSeparation extends Model
{
    /** @use HasFactory<HireSeparationFactory> */
    use Auditable, BelongsToTenant, HasFactory;

    /**
     * The remarks can hold personal detail: they stay out of serialization and so out of the audit log and any AI payload.
     * They are shown on the separation and go to HumIQ's HR, who approves it.
     *
     * @var list<string>
     */
    protected $hidden = ['remarks'];

    protected function casts(): array
    {
        return [
            'source' => HireSeparationSource::class,
            'status' => HireSeparationStatus::class,
            'reason' => SeparationReason::class,
            'alert' => HireSeparationAlert::class,
            'joined_on' => 'date',
            'last_working_day' => 'date',
            'days_served' => 'integer',
            'raised_at' => 'datetime',
            'humiq_updated_at' => 'datetime',
            'decided_at' => 'datetime',
            'completed_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    /**
     * The separations that still stand: neither withdrawn nor turned down by HumIQ.
     *
     * @param  Builder<self>  $query
     */
    public function scopeLive(Builder $query): void
    {
        $query->whereIn($query->qualifyColumn('status'), HireSeparationStatus::liveValues());
    }

    /**
     * What HumIQ calls the kind of exit, or RMS's own reason when HumIQ named none.
     */
    public function kindLabel(): string
    {
        return $this->humiq_type !== null ? str($this->humiq_type)->replace('_', ' ')->ucfirst()->toString() : $this->reason->label();
    }

    /**
     * @return BelongsTo<CandidateJoining, $this>
     */
    public function joining(): BelongsTo
    {
        return $this->belongsTo(CandidateJoining::class, 'candidate_joining_id');
    }

    /**
     * @return BelongsTo<CandidateApplication, $this>
     */
    public function candidateApplication(): BelongsTo
    {
        return $this->belongsTo(CandidateApplication::class);
    }

    /**
     * @return BelongsTo<Candidate, $this>
     */
    public function candidate(): BelongsTo
    {
        return $this->belongsTo(Candidate::class)->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function raisedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'raised_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function withdrawnBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'withdrawn_by');
    }
}
