<?php

namespace App\Services\InformationSheets;

use App\Enums\RequisitionStatus;
use App\Models\CandidateInformationSheet;
use App\Models\CandidateSource;
use App\Models\Employee;
use App\Models\RecruitmentRequisition;

/**
 * The information sheet as one link opens it: whose it is and what is already known, so it is not asked again. The page
 * and its validation both work from this object.
 */
final class InformationSheetForm
{
    /** @var array<string, string>|null */
    private ?array $positions = null;

    /** @var array<string, string>|null */
    private ?array $sources = null;

    public function __construct(
        public readonly Employee $recruiter,
        public readonly ?CandidateInformationSheet $sheet = null,
    ) {}

    /**
     * The recruiter names the position when sending the form; otherwise the candidate does.
     */
    public function asksPosition(): bool
    {
        return $this->sheet?->requisition === null;
    }

    public function asksSource(): bool
    {
        return $this->sheet?->source_id === null && $this->sheet?->candidate_id === null && $this->sources() !== [];
    }

    /**
     * The open positions this recruiter works on: requisition code => what a candidate calls it.
     *
     * @return array<string, string>
     */
    public function positions(): array
    {
        return $this->positions ??= RecruitmentRequisition::query()
            ->where('status', RequisitionStatus::Open)
            ->whereHas('recruiters', fn ($query) => $query->whereKey($this->recruiter->id))
            ->with(['designation', 'location'])
            ->latest('id')
            ->get()
            ->mapWithKeys(fn (RecruitmentRequisition $requisition): array => [$requisition->code => self::positionLabel($requisition)])
            ->unique()
            ->sort()
            ->all();
    }

    /**
     * @return array<string, string> source code => name
     */
    public function sources(): array
    {
        return $this->sources ??= CandidateSource::query()->where('is_active', true)->orderBy('name')->pluck('name', 'code')->all();
    }

    public static function positionLabel(RecruitmentRequisition $requisition): string
    {
        return collect([$requisition->designation?->name, $requisition->location?->name])->filter()->implode(', ') ?: $requisition->code;
    }
}
