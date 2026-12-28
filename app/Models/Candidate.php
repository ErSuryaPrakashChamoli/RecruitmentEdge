<?php

namespace App\Models;

use App\Enums\SalaryBasis;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\ReferencesActiveMasterData;
use App\Observers\CandidateObserver;
use App\Services\CandidateIdentityNormalizer;
use App\Services\HierarchyService;
use App\Services\PhoneNumber;
use App\Services\Tenancy\TenantContext;
use Database\Factories\CandidateFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

#[Fillable([
    'candidate_code',
    'full_name',
    'mobile',
    'alternate_mobile',
    'email',
    'location',
    'current_city',
    'qualification',
    'total_experience',
    'relevant_experience',
    'current_company',
    'current_designation',
    'current_salary',
    'current_salary_basis',
    'expected_salary',
    'expected_salary_basis',
    'notice_period_days',
    'skills',
    'resume_path',
    'source_id',
    'source_details',
    'referral_employee_id',
    'remarks',
    'created_by',
])]
#[ObservedBy(CandidateObserver::class)]
class Candidate extends Model
{
    /** @use HasFactory<CandidateFactory> */
    use Auditable, BelongsToTenant, HasFactory, ReferencesActiveMasterData, SoftDeletes;

    /**
     * Derived duplicate-detection keys: kept out of serialisation and (via getHidden()) out of
     * audit diffs, since they only ever change alongside the real identifier.
     *
     * @var array<int, string>
     */
    protected $hidden = ['mobile_normalized', 'alternate_mobile_normalized', 'email_normalized', 'name_normalized'];

    /**
     * The duplicate-detection keys are recomputed from audited fields, so their changes are noise.
     *
     * @return array<int, string>
     */
    public function auditDerivedAttributes(): array
    {
        return $this->hidden;
    }

    protected static function booted(): void
    {
        static::saving(function (Candidate $candidate): void {
            $candidate->forceFill([
                'mobile_normalized' => CandidateIdentityNormalizer::mobile($candidate->mobile),
                'alternate_mobile_normalized' => CandidateIdentityNormalizer::mobile($candidate->alternate_mobile),
                'email_normalized' => CandidateIdentityNormalizer::email($candidate->email),
                'name_normalized' => CandidateIdentityNormalizer::name($candidate->full_name),
            ]);
        });
    }

    protected function casts(): array
    {
        return [
            'skills' => 'array',
            'total_experience' => 'decimal:2',
            'relevant_experience' => 'decimal:2',
            'current_salary' => 'decimal:2',
            'current_salary_basis' => SalaryBasis::class,
            'expected_salary' => 'decimal:2',
            'expected_salary_basis' => SalaryBasis::class,
        ];
    }

    /**
     * Candidates a user may see: all with hierarchy.view-all; otherwise those with an application
     * owned by someone in the user's hierarchy, or created by the user. The one definition of
     * candidate visibility — the Filament resource and EDGE Intelligence both use it.
     *
     * @param  Builder<Candidate>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        $visibleIds = app(HierarchyService::class)->visibleEmployeeIdsFor($user);

        if ($visibleIds === null) {
            return;
        }

        // Phase 8.9 (P89-PERF-002): one IN over a derived table holding the union of both rules —
        // MySQL materialises it once and semi-joins, where the previous OR + EXISTS scanned every
        // candidate with a dependent subquery per row (7 s for a 30-person team at 1M candidates).
        // Same candidates: an application (not deleted) the user reaches (CandidateApplication::visibleTo: owned in the
        // hierarchy, or on a requisition whose hiring manager is in it), or created by the user.
        $visible = CandidateApplication::query()
            ->visibleTo($user)
            ->select('candidate_id')
            ->toBase();

        if ($user->employee_id !== null) {
            $visible->union(DB::table('candidates')->where('tenant_id', TenantContext::current()->requireId())->where('created_by', $user->employee_id)->select('id'));
        }

        $query->whereIn($query->qualifyColumn('id'), fn ($ids) => $ids->select('visible_candidates.candidate_id')->fromSub($visible, 'visible_candidates'));
    }

    /**
     * What the candidate expects per year, to set against a requisition's budget, which is a yearly figure. With a
     * basis the figure is monthly; records from before the basis existed hold a yearly one. Net pay is below the CTC,
     * so for it "above budget" is certain and "within budget" is the best case.
     */
    public function expectedYearlySalary(): ?float
    {
        if ($this->expected_salary === null) {
            return null;
        }

        return (float) $this->expected_salary * ($this->expected_salary_basis === null ? 1 : 12);
    }

    /**
     * Opens a WhatsApp chat with the candidate; null without a complete mobile number. Always with the country code: WhatsApp
     * reads a bare 9710000123 as a number in the United Arab Emirates (+971). A message is written ready to send.
     */
    public function whatsAppUrl(?string $message = null): ?string
    {
        $number = PhoneNumber::international($this->mobile);

        return $number === null ? null : 'https://wa.me/'.ltrim($number, '+').($message !== null ? '?text='.rawurlencode($message) : '');
    }

    /**
     * @return BelongsTo<CandidateSource, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(CandidateSource::class, 'source_id')->withTrashed();
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function referralEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'referral_employee_id');
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'created_by');
    }

    /**
     * @return HasMany<CandidateApplication, $this>
     */
    public function applications(): HasMany
    {
        return $this->hasMany(CandidateApplication::class);
    }

    /**
     * Every document held for this candidate — attached before joining (e.g. a resume) or from
     * their joining record (CandidateDocument fills candidate_id from the joining on create).
     *
     * @return HasMany<CandidateDocument, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(CandidateDocument::class);
    }

    /**
     * @return HasMany<CandidateCommunication, $this>
     */
    public function communications(): HasMany
    {
        return $this->hasMany(CandidateCommunication::class)->latest();
    }

    /**
     * @return HasMany<CandidateCommunicationPreference, $this>
     */
    public function communicationPreferences(): HasMany
    {
        return $this->hasMany(CandidateCommunicationPreference::class);
    }

    /**
     * The information sheets they filled in, latest first.
     *
     * @return HasMany<CandidateInformationSheet, $this>
     */
    public function informationSheets(): HasMany
    {
        return $this->hasMany(CandidateInformationSheet::class)->whereNotNull('submitted_at')->latest('submitted_at')->latest('id');
    }

    /**
     * The information sheet they filled in last, whose photo shows them in lists.
     *
     * @return HasOne<CandidateInformationSheet, $this>
     */
    public function latestInformationSheet(): HasOne
    {
        return $this->hasOne(CandidateInformationSheet::class)->ofMany(['id' => 'max'], fn (Builder $query) => $query->whereNotNull('submitted_at'));
    }

    /**
     * What the HR system needs to onboard them (preboarding).
     *
     * @return HasOne<CandidateOnboardingDetail, $this>
     */
    public function onboardingDetail(): HasOne
    {
        return $this->hasOne(CandidateOnboardingDetail::class);
    }

    /**
     * The candidate's portal login, when invited (Phase 4).
     *
     * @return HasOne<CandidatePortalAccount, $this>
     */
    public function portalAccount(): HasOne
    {
        return $this->hasOne(CandidatePortalAccount::class);
    }

    /**
     * @return HasMany<TalentPoolMembership, $this>
     */
    public function talentPoolMemberships(): HasMany
    {
        return $this->hasMany(TalentPoolMembership::class);
    }

    /**
     * Talent pools the candidate currently belongs to.
     *
     * @return BelongsToMany<TalentPool, $this>
     */
    public function talentPools(): BelongsToMany
    {
        return $this->belongsToMany(TalentPool::class, 'talent_pool_memberships')->using(TenantPivot::class)->wherePivotNull('removed_at');
    }

    /**
     * @return HasMany<CandidateTimelineEvent, $this>
     */
    public function timelineEvents(): HasMany
    {
        return $this->hasMany(CandidateTimelineEvent::class)->latest('occurred_at');
    }

    /**
     * @return HasMany<CandidateDuplicateMatch, $this>
     */
    public function duplicateMatches(): HasMany
    {
        return $this->hasMany(CandidateDuplicateMatch::class, 'candidate_id');
    }

    /**
     * Set once this candidate has been converted to an employee (Section 44).
     *
     * @return HasOne<Employee, $this>
     */
    public function employee(): HasOne
    {
        return $this->hasOne(Employee::class);
    }

    /**
     * The HumIQ employee this candidate became (employee id and code as HumIQ issued them), once
     * HumIQ reported it; one per HumIQ connection, and a tenant has at most one.
     *
     * @return HasOne<HumiqEmployeeLink, $this>
     */
    public function humiqEmployeeLink(): HasOne
    {
        return $this->hasOne(HumiqEmployeeLink::class);
    }

    /**
     * The events recorded for HumIQ about this candidate's offers and details.
     *
     * @return HasMany<IntegrationOutboxEvent, $this>
     */
    public function humiqEvents(): HasMany
    {
        return $this->hasMany(IntegrationOutboxEvent::class);
    }

    /**
     * Phase 8.6 (D8.6-005): master data taken up by this record must be in service.
     *
     * @return array<string, class-string<Model>>
     */
    public function activeMasterDataReferences(): array
    {
        return [
            'source_id' => CandidateSource::class,
        ];
    }
}
