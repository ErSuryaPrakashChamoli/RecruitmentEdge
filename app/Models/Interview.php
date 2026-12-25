<?php

namespace App\Models;

use App\Enums\InterviewMode;
use App\Enums\InterviewResult;
use App\Enums\InterviewStatus;
use App\Enums\MeetingProvider;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\GuardsLifecycleAttributes;
use App\Models\Concerns\ReferencesActiveMasterData;
use App\Services\Metrics\MetricPeriod;
use Database\Factories\InterviewFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'candidate_application_id',
    'round_number',
    'round_name',
    'scorecard_id',
    'interviewer_id',
    'scheduled_at',
    'mode',
    'location',
    'meeting_link',
    'meeting_provider',
    'external_meeting_id',
    'status',
    'result',
    'rejection_reason_id',
    'remarks',
    'created_by',
])]
class Interview extends Model
{
    use Auditable, BelongsToTenant, GuardsLifecycleAttributes, ReferencesActiveMasterData;

    /** @use HasFactory<InterviewFactory> */
    use HasFactory;

    /**
     * Phase 8.3: status, outcome, time, interviewer and application change only through
     * InterviewService (schedule / reschedule / confirm / hold / cancel / no-show / complete).
     *
     * @return array<int, string>
     */
    public function lifecycleAttributes(): array
    {
        return ['status', 'result', 'rejection_reason_id', 'scheduled_at', 'interviewer_id', 'candidate_application_id', 'round_number'];
    }

    public function lifecycleOwner(): string
    {
        return 'InterviewService';
    }

    /**
     * @return array<string, class-string<Model>>
     */
    public function activeMasterDataReferences(): array
    {
        return ['scorecard_id' => InterviewScorecard::class];
    }

    protected static function booted(): void
    {
        // The name follows the chosen round type, so everything that shows round_name reads the same.
        static::saving(function (self $interview): void {
            if ($interview->isDirty('scorecard_id')) {
                $interview->round_name = $interview->scorecard_id !== null ? $interview->scorecard()->first()?->name : ($interview->exists ? null : $interview->round_name);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'mode' => InterviewMode::class,
            'status' => InterviewStatus::class,
            'result' => InterviewResult::class,
            'scheduled_at' => 'datetime',
            'meeting_provider' => MeetingProvider::class,
        ];
    }

    /**
     * Interviews whose application and candidate still exist. Both are soft-deleted, so an interview
     * can outlive them; the interview pages read through both and would fail on the missing one.
     *
     * @param  Builder<Interview>  $query
     */
    #[Scope]
    protected function withExistingCandidate(Builder $query): void
    {
        $query->whereHas('candidateApplication.candidate');
    }

    /**
     * Interviews whose time has passed and whose feedback nobody recorded. One that was cancelled, missed, put on hold or
     * completed waits for nothing: completing an interview needs its feedback first.
     *
     * @param  Builder<Interview>  $query
     */
    #[Scope]
    protected function awaitingFeedback(Builder $query): void
    {
        $query->whereNotIn('status', [...InterviewStatus::terminal(), InterviewStatus::Hold])
            ->where('scheduled_at', '<', now())
            ->whereDoesntHave('feedback');
    }

    /**
     * The same for one interview, on what is already loaded.
     */
    public function isAwaitingFeedback(): bool
    {
        return ! $this->status->isTerminal()
            && $this->status !== InterviewStatus::Hold
            && $this->scheduled_at->isPast()
            && $this->feedback->isEmpty();
    }

    /**
     * Held, and the candidate has since been selected: it has its feedback, and only nobody pressed "Complete". There is
     * nothing left to confirm, move, cancel or decide. One without feedback stays open, so it can still be called off.
     */
    public function isSettled(): bool
    {
        return ! $this->status->isTerminal()
            && (bool) $this->candidateApplication?->current_stage->isAfterInterviews()
            && $this->feedback->isNotEmpty();
    }

    /**
     * The status as people read it: a settled interview is not "Scheduled" any more.
     */
    public function statusLabel(): string
    {
        return $this->isSettled() ? 'Held' : $this->status->label();
    }

    public function statusColor(): string
    {
        return $this->isSettled() ? InterviewStatus::Completed->color() : $this->status->color();
    }

    /**
     * Whether this person is the one the interview is assigned to: the only one who gives its feedback.
     */
    public function isInterviewer(User $user): bool
    {
        return $user->employee_id !== null && (int) $user->employee_id === (int) $this->interviewer_id;
    }

    /**
     * Still to come, today or tomorrow: a change to it has to reach people at once.
     */
    public function isSoon(): bool
    {
        return $this->scheduled_at->isFuture() && $this->scheduled_at->lessThanOrEqualTo(MetricPeriod::now()->addDay()->endOfDay());
    }

    /**
     * @return BelongsTo<CandidateApplication, $this>
     */
    public function candidateApplication(): BelongsTo
    {
        return $this->belongsTo(CandidateApplication::class);
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function interviewer(): BelongsTo
    {
        // Phase 8.4: a deleted employee's records keep their attribution (and stay visible to the
        // managers above them) — historical ownership is never silently dropped.
        return $this->belongsTo(Employee::class, 'interviewer_id')->withTrashed();
    }

    /**
     * @return BelongsTo<InterviewScorecard, $this>
     */
    public function scorecard(): BelongsTo
    {
        return $this->belongsTo(InterviewScorecard::class, 'scorecard_id')->withTrashed();
    }

    /**
     * What this round is rated on: its round type, or the organisation's default one.
     */
    public function ratingScorecard(): InterviewScorecard
    {
        return $this->scorecard ?? InterviewScorecard::fallback();
    }

    /**
     * The round's rating as a percentage, or null while it has none. More than one current entry (older data) counts
     * as their average.
     */
    public function ratingPercent(): ?float
    {
        $average = $this->feedback->whereNotNull('score_percent')->avg(fn (InterviewFeedback $feedback): float => (float) $feedback->score_percent);

        return $average === null ? null : (float) $average;
    }

    /**
     * @return BelongsTo<RecruitmentRejectionReason, $this>
     */
    public function rejectionReason(): BelongsTo
    {
        return $this->belongsTo(RecruitmentRejectionReason::class, 'rejection_reason_id')->withTrashed();
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'created_by');
    }

    /**
     * @return HasMany<InterviewCalendarEvent, $this>
     */
    public function calendarEvents(): HasMany
    {
        return $this->hasMany(InterviewCalendarEvent::class);
    }

    /**
     * @return HasMany<InterviewFeedback, $this>
     */
    /**
     * The current feedback — corrected entries replace their original here, while the originals
     * stay in allFeedback() (Phase 8.3).
     *
     * @return HasMany<InterviewFeedback, $this>
     */
    public function feedback(): HasMany
    {
        return $this->hasMany(InterviewFeedback::class)->where('is_current', true);
    }

    /**
     * Every feedback version, including superseded originals.
     *
     * @return HasMany<InterviewFeedback, $this>
     */
    public function allFeedback(): HasMany
    {
        return $this->hasMany(InterviewFeedback::class);
    }
}
