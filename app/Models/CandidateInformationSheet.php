<?php

namespace App\Models;

use App\Enums\InformationSheetStatus;
use App\Models\Concerns\BelongsToTenant;
use App\Services\HierarchyService;
use Database\Factories\CandidateInformationSheetFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The information sheet a candidate fills in through a recruiter's link, with their photo and signature. Written only by
 * InformationSheetService, which audits what happened to it, never what it says — hence no Auditable trait. What the
 * candidate wrote (InformationSheetFields) is encrypted and hidden.
 */
#[Fillable(['recruiter_id', 'requisition_id', 'source_id', 'candidate_id', 'candidate_application_id', 'matched_candidate_id', 'full_name', 'mobile', 'email', 'details_encrypted', 'photo_path', 'signature_path', 'resume_path', 'submission_key', 'sent_at', 'expires_at', 'submitted_at'])]
#[Hidden(['details_encrypted'])]
class CandidateInformationSheet extends Model
{
    /** @use HasFactory<CandidateInformationSheetFactory> */
    use BelongsToTenant, HasFactory, HasUlids;

    /**
     * @return array<int, string>
     */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    protected function casts(): array
    {
        return [
            'details_encrypted' => 'encrypted:array',
            'sent_at' => 'datetime',
            'expires_at' => 'datetime',
            'submitted_at' => 'datetime',
        ];
    }

    /**
     * Sheets of the recruiters in the user's hierarchy: their own, and their team's.
     *
     * @param  Builder<CandidateInformationSheet>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        $visibleIds = app(HierarchyService::class)->visibleEmployeeIdsFor($user);

        if ($visibleIds !== null) {
            $query->whereIn($query->qualifyColumn('recruiter_id'), $visibleIds);
        }
    }

    /**
     * The same reading of the record as status(), for lists.
     *
     * @param  Builder<CandidateInformationSheet>  $query
     */
    #[Scope]
    protected function withStatus(Builder $query, InformationSheetStatus $status): void
    {
        match ($status) {
            InformationSheetStatus::Waiting => $query->whereNull('submitted_at')->where('expires_at', '>', now()),
            InformationSheetStatus::Expired => $query->whereNull('submitted_at')->where('expires_at', '<=', now()),
            InformationSheetStatus::NeedsCheck => $query->whereNotNull('submitted_at')->whereNull('candidate_id'),
            InformationSheetStatus::Received => $query->whereNotNull('submitted_at')->whereNotNull('candidate_id'),
        };
    }

    public function status(): InformationSheetStatus
    {
        return match (true) {
            $this->submitted_at !== null => $this->candidate_id === null ? InformationSheetStatus::NeedsCheck : InformationSheetStatus::Received,
            $this->expires_at?->isPast() ?? false => InformationSheetStatus::Expired,
            default => InformationSheetStatus::Waiting,
        };
    }

    /**
     * @return array<string, mixed> as InformationSheetFields::tidy() keeps it
     */
    public function details(): array
    {
        return (array) $this->details_encrypted;
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function recruiter(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'recruiter_id')->withTrashed();
    }

    /**
     * @return BelongsTo<RecruitmentRequisition, $this>
     */
    public function requisition(): BelongsTo
    {
        return $this->belongsTo(RecruitmentRequisition::class, 'requisition_id')->withTrashed();
    }

    /**
     * @return BelongsTo<CandidateSource, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(CandidateSource::class, 'source_id')->withTrashed();
    }

    /**
     * @return BelongsTo<Candidate, $this>
     */
    public function candidate(): BelongsTo
    {
        return $this->belongsTo(Candidate::class);
    }

    /**
     * The existing candidate whose contact details this sheet carries, until somebody decides whose it is.
     *
     * @return BelongsTo<Candidate, $this>
     */
    public function matchedCandidate(): BelongsTo
    {
        return $this->belongsTo(Candidate::class, 'matched_candidate_id');
    }

    /**
     * @return BelongsTo<CandidateApplication, $this>
     */
    public function candidateApplication(): BelongsTo
    {
        return $this->belongsTo(CandidateApplication::class);
    }
}
