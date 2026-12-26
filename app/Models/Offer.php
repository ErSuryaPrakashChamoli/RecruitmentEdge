<?php

namespace App\Models;

use App\Enums\EmploymentType;
use App\Enums\OfferLetterType;
use App\Enums\OfferRevisionStatus;
use App\Enums\OfferStatus;
use App\Enums\SalaryApprovalStatus;
use App\Models\Casts\StoredJson;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\GuardsLifecycleAttributes;
use App\Models\Concerns\ReferencesActiveMasterData;
use App\Services\Salary\SalaryBreakup;
use Database\Factories\OfferFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'offer_code',
    'candidate_application_id',
    'designation_id',
    'department_id',
    'employment_type',
    'location_id',
    'offered_ctc',
    'fixed_salary',
    'variable_salary',
    'joining_bonus',
    'salary_structure_id',
    'salary_options',
    'salary_breakup',
    'offer_date',
    'offer_expiry',
    'status',
    'accepted_at',
    'expected_joining_date',
    'humiq_company_code',
    'humiq_grade_code',
    'humiq_level_code',
    'humiq_structure_code',
    'remarks',
    'offer_letter_template_id',
    'offer_letter_body',
    'letter_details',
    'letter_type',
    'consultant_category_id',
    'reporting_manager_id',
    'shift_id',
    'humiq_position',
    'created_by',
])]
class Offer extends Model
{
    use Auditable, BelongsToTenant, GuardsLifecycleAttributes, ReferencesActiveMasterData;

    /** @use HasFactory<OfferFactory> */
    use HasFactory;

    /**
     * The commercial terms of an offer. Editable while the offer is a Draft or Initiated; from
     * release onward they change only through an offer revision (Phase 8.3).
     *
     * @var array<int, string>
     */
    public const array TERMS = ['designation_id', 'department_id', 'employment_type', 'location_id', 'offered_ctc', 'fixed_salary', 'variable_salary', 'joining_bonus', 'salary_structure_id', 'salary_options', 'salary_breakup', 'offer_date', 'offer_expiry', 'expected_joining_date', 'offer_letter_template_id', 'offer_letter_body', 'letter_details', 'letter_type', 'consultant_category_id'];

    /**
     * What HumIQ is told about the hire at the hand-over and the letter does not say (owner, 2026-12-23): chosen before
     * the offer is made, carried to the joining when it is accepted, and changed there after that. Not terms of the offer.
     *
     * @var array<int, string>
     */
    public const array HAND_OVER = ['reporting_manager_id', 'shift_id', 'humiq_position'];

    /**
     * Compensation figures — recorded as changed in the audit log, never copied into it.
     *
     * @var array<int, string>
     */
    public const array COMPENSATION = ['offered_ctc', 'fixed_salary', 'variable_salary', 'joining_bonus', 'salary_options', 'salary_breakup'];

    /**
     * What HumIQ needs to work out this person's salary and RMS has no field for: HumIQ's own codes, chosen from its
     * lists (column => list, HumiqLists). Not terms of the offer, so they stay editable after release.
     *
     * @var array<string, string>
     */
    public const array HUMIQ = ['humiq_company_code' => 'company', 'humiq_grade_code' => 'grade', 'humiq_level_code' => 'level', 'humiq_structure_code' => 'salary_structure'];

    /**
     * @return array<int, string>
     */
    public function lifecycleAttributes(): array
    {
        $base = ['status', 'accepted_at', 'candidate_application_id', 'offer_code'];

        return $this->termsAreEditable() ? $base : [...$base, ...self::TERMS];
    }

    public function lifecycleOwner(): string
    {
        return 'OfferService';
    }

    /**
     * Whether the offer's terms may still be edited directly (before release).
     */
    public function termsAreEditable(): bool
    {
        $status = $this->getOriginal('status') ?? $this->status;

        return in_array($status instanceof OfferStatus ? $status : OfferStatus::tryFrom((string) $status), [OfferStatus::Draft, OfferStatus::Initiated, null], true);
    }

    /**
     * Whether the offer waits to go out exactly as the approvers agreed to it: until then nothing on it changes (owner,
     * 2026-12-25). Taking the approved salary back opens it again.
     */
    public function isLockedByApproval(): bool
    {
        return $this->termsAreEditable() && $this->latestSalaryApproval()?->status === SalaryApprovalStatus::Approved;
    }

    /**
     * @return array<int, string>
     */
    public function auditRedactedAttributes(): array
    {
        return [...self::COMPENSATION, 'offer_letter_body', 'letter_details'];
    }

    protected function casts(): array
    {
        return [
            'status' => OfferStatus::class,
            'employment_type' => EmploymentType::class,
            'offered_ctc' => 'decimal:2',
            'fixed_salary' => 'decimal:2',
            'variable_salary' => 'decimal:2',
            'joining_bonus' => 'decimal:2',
            'salary_options' => StoredJson::class,
            'salary_breakup' => StoredJson::class,
            'letter_details' => StoredJson::class,
            'letter_type' => OfferLetterType::class,
            'humiq_position' => 'array',
            'offer_date' => 'date',
            'offer_expiry' => 'date',
            'accepted_at' => 'datetime',
            'expected_joining_date' => 'date',
        ];
    }

    /**
     * Whether this is the engagement of an independent consultant: no salary, CTC or salary approval.
     */
    public function isConsultant(): bool
    {
        return $this->letter_type === OfferLetterType::Consultant;
    }

    /**
     * Every set of terms released or proposed for this offer (Phase 8.3).
     *
     * @return HasMany<OfferRevision, $this>
     */
    public function revisions(): HasMany
    {
        return $this->hasMany(OfferRevision::class)->orderBy('revision');
    }

    /**
     * The new terms waiting to be released; there is never more than one (OfferService::requestRevision()).
     *
     * @return HasOne<OfferRevision, $this>
     */
    public function pendingRevision(): HasOne
    {
        return $this->hasOne(OfferRevision::class)->where('status', OfferRevisionStatus::Pending);
    }

    /**
     * Every time its salary was sent for approval, the first one first.
     *
     * @return HasMany<SalaryApproval, $this>
     */
    public function salaryApprovals(): HasMany
    {
        return $this->hasMany(SalaryApproval::class)->orderBy('id');
    }

    /**
     * The latest request about the salary the offer first goes out with; a revision has a request of its own.
     */
    public function latestSalaryApproval(): ?SalaryApproval
    {
        return $this->salaryApprovals->whereNull('offer_revision_id')->last();
    }

    /**
     * Whether the approvers agreed to a salary for this offer, so that who manages it may send it out.
     */
    public function hasApprovedSalary(): bool
    {
        return $this->salaryApprovals->contains('status', SalaryApprovalStatus::Approved);
    }

    /**
     * @return BelongsTo<CandidateApplication, $this>
     */
    public function candidateApplication(): BelongsTo
    {
        return $this->belongsTo(CandidateApplication::class);
    }

    /**
     * @return BelongsTo<Designation, $this>
     */
    public function designation(): BelongsTo
    {
        return $this->belongsTo(Designation::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class)->withTrashed();
    }

    /**
     * The department chosen for this offer; none means the requisition's (offeredDepartment()).
     *
     * @return BelongsTo<Department, $this>
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class)->withTrashed();
    }

    /**
     * The department the candidate joins: the offer's own, else the requisition's (owner, 2026-12-23).
     */
    public function offeredDepartment(): ?Department
    {
        return $this->department ?? $this->candidateApplication?->requisition?->department;
    }

    /**
     * The employment type the candidate is offered: a consultant's always, else the offer's own, else the requisition's.
     */
    public function offeredEmploymentType(): ?EmploymentType
    {
        return $this->letter_type?->employmentType() ?? $this->employment_type ?? $this->candidateApplication?->requisition?->employment_type;
    }

    /**
     * The salary structure chosen for this offer; none means the one for its position (Salary\OfferSalary).
     *
     * @return BelongsTo<SalaryStructure, $this>
     */
    public function salaryStructure(): BelongsTo
    {
        return $this->belongsTo(SalaryStructure::class);
    }

    /**
     * The salary as it was worked out from the CTC, or null for an offer without one.
     */
    public function breakup(): ?SalaryBreakup
    {
        return $this->shownBreakup(SalaryBreakup::fromArray($this->salary_breakup));
    }

    /**
     * A breakup of this offer as its staff read it: a consultant's without the warnings that something statutory is left
     * out, also where it was kept before they stopped being made (owner, 2026-12-25).
     */
    public function shownBreakup(?SalaryBreakup $breakup): ?SalaryBreakup
    {
        return $this->isConsultant() ? $breakup?->forConsultant() : $breakup;
    }

    /**
     * The template this offer's letter was started from; see OfferLetterRenderer for how the letter
     * body is resolved.
     *
     * @return BelongsTo<OfferLetterTemplate, $this>
     */
    public function offerLetterTemplate(): BelongsTo
    {
        return $this->belongsTo(OfferLetterTemplate::class);
    }

    /**
     * The category the person is hired in, with its target.
     *
     * @return BelongsTo<ConsultantCategory, $this>
     */
    public function consultantCategory(): BelongsTo
    {
        return $this->belongsTo(ConsultantCategory::class);
    }

    /**
     * Whom the person reports to, as chosen on the offer; the joining's own choice comes first once there is one.
     *
     * @return BelongsTo<Employee, $this>
     */
    public function reportingManager(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'reporting_manager_id');
    }

    /**
     * @return BelongsTo<Shift, $this>
     */
    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'created_by');
    }

    /**
     * @return HasMany<OfferStatusHistory, $this>
     */
    public function statusHistory(): HasMany
    {
        return $this->hasMany(OfferStatusHistory::class)->latest('created_at');
    }

    /**
     * @return HasOne<CandidateJoining, $this>
     */
    public function joining(): HasOne
    {
        return $this->hasOne(CandidateJoining::class);
    }

    /**
     * Phase 8.6 (D8.6-005): master data taken up by this record must be in service.
     *
     * @return array<string, class-string<Model>>
     */
    public function activeMasterDataReferences(): array
    {
        return [
            'designation_id' => Designation::class,
            'department_id' => Department::class,
            'location_id' => Location::class,
        ];
    }
}
