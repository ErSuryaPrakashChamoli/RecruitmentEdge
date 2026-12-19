<?php

namespace App\Models;

use App\Enums\DocumentStatus;
use App\Enums\JoiningStatus;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\GuardsLifecycleAttributes;
use App\Services\Metrics\MetricPeriod;
use Carbon\CarbonImmutable;
use Database\Factories\CandidateJoiningFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'candidate_application_id',
    'offer_id',
    'expected_doj',
    'actual_doj',
    'status',
    'confirmed_at',
    'documents_status',
    'dropout_reason_id',
    'remarks',
    'shift_id',
    'reporting_manager_id',
    'humiq_position',
    'created_by',
])]
class CandidateJoining extends Model
{
    use Auditable, BelongsToTenant, GuardsLifecycleAttributes;

    /**
     * Phase 8.3: status, dates of record, offer and application change only through
     * CandidateJoiningService (the joining record is the completed-hire anchor).
     *
     * @return array<int, string>
     */
    public function lifecycleAttributes(): array
    {
        return ['status', 'actual_doj', 'confirmed_at', 'offer_id', 'candidate_application_id', 'dropout_reason_id'];
    }

    public function lifecycleOwner(): string
    {
        return 'CandidateJoiningService';
    }

    /** @use HasFactory<CandidateJoiningFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'status' => JoiningStatus::class,
            'documents_status' => DocumentStatus::class,
            'expected_doj' => 'date',
            'actual_doj' => 'date',
            'confirmed_at' => 'datetime',
            'humiq_position' => 'array',
        ];
    }

    /**
     * Section 17's traffic-light risk indicator, driven by the configurable
     * `joining_risk_followup_days` setting rather than a hard-coded threshold: green, yellow, red,
     * or closed (a cancelled joining).
     */
    public function riskLevel(): string
    {
        // Phase 8.5 (DF-8): a cancelled joining is closed — it no longer falls through to the date
        // rules and shows as an overdue (red) or approaching (yellow) joining.
        if ($this->status === JoiningStatus::Cancelled) {
            return 'closed';
        }

        if ($this->status === JoiningStatus::Joined) {
            return 'green';
        }

        if (in_array($this->status, [JoiningStatus::NoShow, JoiningStatus::Dropout], true)) {
            return 'red';
        }

        // Counted in the business calendar, as the Joining control centre counts it.
        $daysToJoin = (int) MetricPeriod::now()->startOfDay()->diffInDays(CarbonImmutable::parse($this->expected_doj->toDateString(), MetricPeriod::timezone()), false);

        if ($daysToJoin < 0) {
            return 'red';
        }

        if ($this->status === JoiningStatus::Confirmed) {
            return 'green';
        }

        $followUpWindow = (int) RecruitmentSetting::get('joining_risk_followup_days', 3);

        return $daysToJoin <= $followUpWindow ? 'yellow' : 'green';
    }

    /**
     * @return BelongsTo<CandidateApplication, $this>
     */
    public function candidateApplication(): BelongsTo
    {
        return $this->belongsTo(CandidateApplication::class);
    }

    /**
     * The shift chosen for this hire; null: the requisition's (workingShift()).
     *
     * @return BelongsTo<Shift, $this>
     */
    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class)->withTrashed();
    }

    /**
     * The manager chosen for this hire; null: the requisition's (managerOnJoining()).
     *
     * @return BelongsTo<Employee, $this>
     */
    public function reportingManager(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'reporting_manager_id');
    }

    public function workingShift(): ?Shift
    {
        return $this->shift ?? $this->candidateApplication?->requisition?->workShift;
    }

    public function managerOnJoining(): ?Employee
    {
        $requisition = $this->candidateApplication?->requisition;

        return $this->reportingManager ?? $requisition?->reportingManager ?? $requisition?->hiringManager;
    }

    /**
     * @return BelongsTo<Offer, $this>
     */
    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }

    /**
     * @return BelongsTo<RecruitmentRejectionReason, $this>
     */
    public function dropoutReason(): BelongsTo
    {
        return $this->belongsTo(RecruitmentRejectionReason::class, 'dropout_reason_id')->withTrashed();
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'created_by');
    }

    /**
     * The Outcome Loop snapshot frozen when this joining was marked Joined (Phase 8.2).
     *
     * @return HasOne<HiringOutcomeSnapshot, $this>
     */
    public function outcomeSnapshot(): HasOne
    {
        return $this->hasOne(HiringOutcomeSnapshot::class, 'candidate_joining_id');
    }

    /**
     * @return HasMany<CandidateDocument, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(CandidateDocument::class);
    }
}
