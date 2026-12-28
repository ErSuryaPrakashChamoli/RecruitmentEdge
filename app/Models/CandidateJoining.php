<?php

namespace App\Models;

use App\Enums\DocumentationStatus;
use App\Enums\DocumentStatus;
use App\Enums\HumiqHandoverStatus;
use App\Enums\HumiqJoiningStatus;
use App\Enums\JoiningStatus;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\GuardsLifecycleAttributes;
use App\Services\Integrations\Humiq\HumiqCatalogues;
use App\Services\Integrations\Humiq\HumiqConnectionService;
use App\Services\Integrations\Humiq\HumiqHandovers;
use App\Services\JoiningAssetService;
use App\Services\Metrics\MetricPeriod;
use Carbon\CarbonImmutable;
use Database\Factories\CandidateJoiningFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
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

    protected static function booted(): void
    {
        // Whoever moves the joining date (the joining form, HumIQ, a newly accepted offer), the asset team hears of it.
        static::updated(function (self $joining): void {
            if ($joining->wasChanged('expected_doj')) {
                app(JoiningAssetService::class)->joiningDateMoved($joining);
            }
        });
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
     * Whether the person is still expected to join.
     */
    public function isToCome(): bool
    {
        return in_array($this->status, [JoiningStatus::Expected, JoiningStatus::Confirmed], true);
    }

    /**
     * The person has joined and HumIQ still takes what RMS sends about them: they were not handed over yet, or the
     * hand-over is open there. So their details can still be corrected and verified.
     */
    public function awaitsHumiq(): bool
    {
        $connection = HumiqConnectionService::current();

        if ($connection === null || $this->status !== JoiningStatus::Joined) {
            return false;
        }

        $handover = HumiqHandovers::forJoining($this);
        $settled = HumiqEmployeeLink::query()->where('integration_connection_id', $connection->id)
            ->where('candidate_application_id', $this->candidate_application_id)->first()?->joining_status;

        return ($handover === null || $handover->status->isOpen()) && ! in_array($settled, [HumiqJoiningStatus::Joined, HumiqJoiningStatus::NotJoined], true);
    }

    /**
     * The person has joined and HumIQ has them: handed over, or HumIQ itself reports that they joined. What comes after the
     * joining (documents, onboarding, the employee record) is HumIQ's from then on.
     */
    public function isWithHumiq(): bool
    {
        $connection = HumiqConnectionService::current();

        return $connection !== null && $this->status === JoiningStatus::Joined
            && (HumiqHandovers::forJoining($this) !== null || HumiqEmployeeLink::query()->where('integration_connection_id', $connection->id)
                ->where('candidate_application_id', $this->candidate_application_id)->where('joining_status', HumiqJoiningStatus::Joined)->exists());
    }

    /**
     * Whether the candidate can still be asked for their details or a new copy of a document: until they join, and after
     * that while HumIQ has their hand-over open and may send something back.
     */
    public function mayAskCandidate(): bool
    {
        return $this->isToCome() || ($this->awaitsHumiq() && HumiqHandovers::forJoining($this) !== null);
    }

    /**
     * The day HumIQ is told: when the person joined, or is expected to.
     */
    public function dateForHumiq(): ?string
    {
        return ($this->actual_doj ?? $this->expected_doj)?->toDateString();
    }

    /**
     * How far the candidate's details and documents have come, or null once there is nothing left to collect. Once nothing
     * is missing it is the recruiter's turn, whether or not the candidate pressed Submit (all_in_at). The same
     * rules as whereDocumentation(), which finds them in the database.
     */
    public function documentationStatus(): ?DocumentationStatus
    {
        $handover = $this->humiqHandover;
        $isHandedOver = $handover !== null && $handover->status !== HumiqHandoverStatus::Rejected && $handover->action_by !== 'sender';

        if ($isHandedOver && ($this->isToCome() || $this->status === JoiningStatus::Joined)) {
            return DocumentationStatus::HandedOver;
        }

        if (! $this->isToCome()) {
            return null;
        }

        $detail = $this->candidateApplication?->candidate?->onboardingDetail;

        return match (true) {
            $detail?->details_verified_at !== null && $this->documents_status === DocumentStatus::Verified => DocumentationStatus::Verified,
            $detail?->submitted_at !== null, $detail?->all_in_at !== null => DocumentationStatus::ToVerify,
            $detail?->requested_at !== null => DocumentationStatus::Waiting,
            default => DocumentationStatus::NotAsked,
        };
    }

    /**
     * @param  Builder<CandidateJoining>  $query
     */
    #[Scope]
    protected function whereDocumentation(Builder $query, DocumentationStatus $status): void
    {
        $handedOver = fn (Builder $handover): Builder => $handover->where('status', '!=', HumiqHandoverStatus::Rejected)
            ->where(fn (Builder $either) => $either->whereNull('action_by')->orWhere('action_by', '!=', 'sender'));

        if ($status === DocumentationStatus::HandedOver) {
            $query->whereIn('status', [JoiningStatus::Expected, JoiningStatus::Confirmed, JoiningStatus::Joined])->whereHas('humiqHandover', $handedOver);

            return;
        }

        $detail = 'candidateApplication.candidate.onboardingDetail';
        $isIn = fn (Builder $details): Builder => $details->where(fn (Builder $either) => $either->whereNotNull('submitted_at')->orWhereNotNull('all_in_at'));
        $verified = fn (Builder $joining): Builder => $joining->where('documents_status', DocumentStatus::Verified)
            ->whereHas($detail, fn (Builder $details) => $details->whereNotNull('details_verified_at'));

        $query->whereIn('status', [JoiningStatus::Expected, JoiningStatus::Confirmed])->whereDoesntHave('humiqHandover', $handedOver);

        match ($status) {
            DocumentationStatus::Verified => $query->where($verified),
            DocumentationStatus::ToVerify => $query->whereNot($verified)->whereHas($detail, $isIn),
            DocumentationStatus::Waiting => $query->whereNot($verified)->whereHas($detail, fn (Builder $details) => $details->whereNull('submitted_at')->whereNull('all_in_at')->whereNotNull('requested_at')),
            DocumentationStatus::NotAsked => $query->whereNot($verified)->whereDoesntHave($detail, fn (Builder $details) => $details->where(fn (Builder $any) => $any->whereNotNull('submitted_at')->orWhereNotNull('all_in_at')->orWhereNotNull('requested_at'))),
        };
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
     * The hand-over of this application to HumIQ; the last one, had the connection been replaced.
     *
     * @return HasOne<HumiqHandover, $this>
     */
    public function humiqHandover(): HasOne
    {
        return $this->hasOne(HumiqHandover::class, 'candidate_application_id', 'candidate_application_id')->latestOfMany();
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
     * The manager chosen for this hire; null: the offer's, else the requisition's (managerOnJoining()).
     *
     * @return BelongsTo<Employee, $this>
     */
    public function reportingManager(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'reporting_manager_id');
    }

    public function workingShift(): ?Shift
    {
        return $this->shift ?? $this->offer?->shift ?? $this->candidateApplication?->requisition?->workShift;
    }

    public function managerOnJoining(): ?Employee
    {
        $requisition = $this->candidateApplication?->requisition;

        return $this->reportingManager ?? $this->offer?->reportingManager ?? $requisition?->reportingManager ?? $requisition?->hiringManager;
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

    /**
     * The assets the asset team is asked to have ready for this person, if anyone asked (JoiningAssetService).
     *
     * @return HasOne<JoiningAssetRequest, $this>
     */
    public function assetRequest(): HasOne
    {
        return $this->hasOne(JoiningAssetRequest::class, 'candidate_joining_id');
    }

    /**
     * The person's separation that still stands, if they are leaving or have left (HireSeparationService).
     *
     * @return HasOne<HireSeparation, $this>
     */
    public function separation(): HasOne
    {
        return $this->hasOne(HireSeparation::class, 'candidate_joining_id')->live()->latest('id');
    }

    /**
     * The code HumIQ gave the employee when its HR marked them as joined, or RMS's own employee code where there is no HumIQ.
     */
    public function employeeCode(): ?string
    {
        $candidate = $this->candidateApplication?->candidate;

        return $candidate?->humiqEmployeeLink !== null ? $candidate->humiqEmployeeLink->givenCode() : $candidate?->employee?->employee_code;
    }

    /**
     * The name of what was chosen for the person from one of HumIQ's lists on the joining (team, business unit, …), or its
     * code while RMS has not read HumIQ's lists.
     */
    public function humiqChoiceName(string $list): ?string
    {
        $code = ((array) $this->humiq_position)[$list] ?? null;

        if (blank($code)) {
            return null;
        }

        return app(HumiqCatalogues::class)->lists()?->name($list, (string) $code) ?? (string) $code;
    }
}
