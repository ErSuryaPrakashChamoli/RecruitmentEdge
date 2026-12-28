<?php

namespace App\Models;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Models\Concerns\BelongsToTenant;
use App\Services\JoiningVerificationService;
use Database\Factories\CandidateDocumentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A document belongs to a candidate and, once they reach joining, optionally to that joining
 * record too. Documents added from a joining get candidate_id filled from joining → application →
 * candidate so the candidate's document list is always complete. `remarks` are for staff, `rejection_reason` is
 * read by the candidate; JoiningVerificationService verifies and refuses. A file that held several documents is sorted into
 * them (DocumentSorting) and stays as the original, with `sorted_at`.
 */
#[Fillable(['candidate_id', 'candidate_joining_id', 'document_type', 'file_path', 'original_name', 'status', 'verified_by', 'verified_at', 'remarks', 'rejection_reason', 'sorted_at'])]
class CandidateDocument extends Model
{
    /** @use HasFactory<CandidateDocumentFactory> */
    use BelongsToTenant, HasFactory;

    /**
     * Phase 8.8 (SEC-88-06): what staff may upload as a candidate or joining document — PDF, Word
     * and JPEG/PNG images, up to 10 MB.
     *
     * @var list<string>
     */
    public const array STAFF_UPLOAD_MIME_TYPES = [
        'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'image/jpeg',
        'image/png',
    ];

    public const int STAFF_UPLOAD_MAX_KB = 10240;

    protected static function booted(): void
    {
        static::creating(function (CandidateDocument $document): void {
            if ($document->candidate_id === null && $document->candidate_joining_id !== null) {
                $document->candidate_id = $document->candidateJoining?->candidateApplication?->candidate_id;
            }
        });

        static::saving(function (CandidateDocument $document): void {
            // The candidate reads the reason only for as long as the document is refused.
            if ($document->status !== DocumentStatus::Rejected) {
                $document->rejection_reason = null;
            }
        });

        static::saved(fn (CandidateDocument $document) => app(JoiningVerificationService::class)->documentChanged($document));
        static::deleted(fn (CandidateDocument $document) => app(JoiningVerificationService::class)->documentChanged($document));
    }

    protected function casts(): array
    {
        return [
            'document_type' => DocumentType::class,
            'status' => DocumentStatus::class,
            'verified_at' => 'datetime',
            'sorted_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Candidate, $this>
     */
    public function candidate(): BelongsTo
    {
        return $this->belongsTo(Candidate::class);
    }

    /**
     * @return BelongsTo<CandidateJoining, $this>
     */
    public function candidateJoining(): BelongsTo
    {
        return $this->belongsTo(CandidateJoining::class);
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'verified_by');
    }
}
