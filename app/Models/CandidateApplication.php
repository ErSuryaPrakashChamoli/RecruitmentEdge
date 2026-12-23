<?php

namespace App\Models;

use App\Enums\ApplicationStatus;
use App\Enums\CandidateStage;
use App\Enums\InterviewRoundNumber;
use App\Enums\Priority;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\GuardsLifecycleAttributes;
use App\Services\HierarchyService;
use App\Services\PipelineTemplateService;
use Database\Factories\CandidateApplicationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

#[Fillable([
    'application_code',
    'candidate_id',
    'requisition_id',
    'recruiter_id',
    'current_stage',
    'application_date',
    'priority',
    'origin_channel',
    'job_posting_id',
    'last_activity_at',
    'next_followup_at',
    'status',
    'rejection_reason_id',
    'dropout_reason_id',
    'remarks',
])]
class CandidateApplication extends Model
{
    /** @use HasFactory<CandidateApplicationFactory> */
    use BelongsToTenant, GuardsLifecycleAttributes, HasFactory, SoftDeletes;

    /**
     * Phase 8.3: stage and status change only through StageTransitionService; the requisition,
     * candidate and recruiter only through ApplicationAssignmentService.
     *
     * @return array<int, string>
     */
    public function lifecycleAttributes(): array
    {
        return ['current_stage', 'pipeline_stage_id', 'awaited_round', 'status', 'rejection_reason_id', 'dropout_reason_id', 'requisition_id', 'candidate_id', 'recruiter_id'];
    }

    public function lifecycleOwner(): string
    {
        return 'StageTransitionService / ApplicationAssignmentService';
    }

    /**
     * A new application on a requisition with a configured pipeline starts on the configured
     * stage matching its initial canonical stage — initial placement, not a transition, so no
     * history row (moves after creation go through StageTransitionService only).
     */
    protected static function booted(): void
    {
        static::creating(function (CandidateApplication $application): void {
            if ($application->pipeline_stage_id !== null || $application->requisition_id === null) {
                return;
            }

            $application->pipeline_stage_id = app(PipelineTemplateService::class)
                ->initialStageFor((int) $application->requisition_id, $application->current_stage ?? CandidateStage::Sourced)?->id;
        });
    }

    protected function casts(): array
    {
        return [
            'current_stage' => CandidateStage::class,
            'awaited_round' => InterviewRoundNumber::class,
            'priority' => Priority::class,
            'status' => ApplicationStatus::class,
            'application_date' => 'date',
            'last_activity_at' => 'datetime',
            'next_followup_at' => 'datetime',
        ];
    }

    /**
     * The applications a person reaches: those of the recruiters in their reporting line, and since 2026-12-22 (owner)
     * those on the requisitions whose hiring manager is in it, so that a hiring manager sees, moves and interviews the
     * candidates of their own requisitions whoever recruits them. The one definition behind the lists and the policies
     * (isVisibleTo() for one application). Editing and reassigning stay with the recruiter's line (CandidateApplicationPolicy).
     *
     * The requisitions are read first and named in the query, so that a person who is nobody's hiring manager gets
     * exactly the recruiter rule (and its index) as before.
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        $visibleIds = app(HierarchyService::class)->visibleEmployeeIdsFor($user);

        if ($visibleIds === null) {
            return;
        }

        $hiringRequisitionIds = self::requisitionIdsHiredFor($visibleIds);

        $query->where(fn (Builder $reach): Builder => $reach
            ->whereIn($reach->qualifyColumn('recruiter_id'), $visibleIds)
            ->when($hiringRequisitionIds->isNotEmpty(), fn (Builder $reach): Builder => $reach->orWhereIn($reach->qualifyColumn('requisition_id'), $hiringRequisitionIds)));
    }

    /**
     * The visibleTo() rule for this application.
     */
    public function isVisibleTo(User $user): bool
    {
        $hierarchy = app(HierarchyService::class);

        if ($hierarchy->canView($user, $this->recruiter)) {
            return true;
        }

        $visibleIds = $hierarchy->visibleEmployeeIdsFor($user);
        $hiringManagerId = $this->requisition?->hiring_manager_id;

        return $visibleIds !== null && $hiringManagerId !== null && $visibleIds->contains((int) $hiringManagerId);
    }

    /**
     * The requisitions whose hiring manager is one of these employees.
     *
     * @param  Collection<int, int>  $employeeIds
     * @return Collection<int, int>
     */
    private static function requisitionIdsHiredFor(Collection $employeeIds): Collection
    {
        return $employeeIds->isEmpty()
            ? collect()
            : RecruitmentRequisition::query()->whereIn('hiring_manager_id', $employeeIds)->pluck('id');
    }

    /**
     * @return BelongsTo<Candidate, $this>
     */
    public function candidate(): BelongsTo
    {
        return $this->belongsTo(Candidate::class);
    }

    /**
     * @return BelongsTo<RecruitmentRequisition, $this>
     */
    public function requisition(): BelongsTo
    {
        return $this->belongsTo(RecruitmentRequisition::class, 'requisition_id');
    }

    /**
     * The configured pipeline stage (from the requisition's snapshot) the application is at.
     * Null for legacy applications on requisitions without a pipeline; `current_stage` (the
     * canonical milestone) is always set and is what analytics read. Only StageTransitionService
     * writes it.
     *
     * @return BelongsTo<RequisitionPipelineStage, $this>
     */
    public function pipelineStage(): BelongsTo
    {
        return $this->belongsTo(RequisitionPipelineStage::class, 'pipeline_stage_id');
    }

    /**
     * The job posting an online application came through (Phase 5 distribution attribution).
     *
     * @return BelongsTo<JobPosting, $this>
     */
    public function jobPosting(): BelongsTo
    {
        return $this->belongsTo(JobPosting::class);
    }

    /**
     * @return BelongsTo<RecruitmentCampaign, $this>
     */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(RecruitmentCampaign::class, 'campaign_id');
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function recruiter(): BelongsTo
    {
        // Phase 8.4: a deleted employee's records keep their attribution (and stay visible to the
        // managers above them) — historical ownership is never silently dropped.
        return $this->belongsTo(Employee::class, 'recruiter_id')->withTrashed();
    }

    /**
     * @return BelongsTo<RecruitmentRejectionReason, $this>
     */
    public function rejectionReason(): BelongsTo
    {
        return $this->belongsTo(RecruitmentRejectionReason::class, 'rejection_reason_id')->withTrashed();
    }

    /**
     * @return BelongsTo<RecruitmentRejectionReason, $this>
     */
    public function dropoutReason(): BelongsTo
    {
        return $this->belongsTo(RecruitmentRejectionReason::class, 'dropout_reason_id')->withTrashed();
    }

    /**
     * @return HasMany<CandidateStageHistory, $this>
     */
    public function stageHistory(): HasMany
    {
        return $this->hasMany(CandidateStageHistory::class)->latest('created_at');
    }

    /**
     * @return HasMany<Interview, $this>
     */
    public function interviews(): HasMany
    {
        return $this->hasMany(Interview::class);
    }

    /**
     * @return HasMany<Offer, $this>
     */
    public function offers(): HasMany
    {
        return $this->hasMany(Offer::class);
    }

    /**
     * @return HasOne<CandidateJoining, $this>
     */
    public function joining(): HasOne
    {
        return $this->hasOne(CandidateJoining::class);
    }

    /**
     * @return HasMany<RecruitmentDailyActivity, $this>
     */
    public function activities(): HasMany
    {
        return $this->hasMany(RecruitmentDailyActivity::class)->latest('activity_datetime');
    }

    /**
     * @return HasMany<CandidateTimelineEvent, $this>
     */
    public function timelineEvents(): HasMany
    {
        return $this->hasMany(CandidateTimelineEvent::class)->latest('occurred_at');
    }

    /**
     * @return HasMany<RecruitmentFollowup, $this>
     */
    public function followups(): HasMany
    {
        return $this->hasMany(RecruitmentFollowup::class)->latest('followup_date');
    }
}
