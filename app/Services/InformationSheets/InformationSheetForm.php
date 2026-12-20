<?php

namespace App\Services\InformationSheets;

use App\Enums\RequisitionStatus;
use App\Models\CandidateInformationSheet;
use App\Models\CandidateSource;
use App\Models\Employee;
use App\Models\RecruitmentRequisition;
use App\Services\PhoneNumber;
use Illuminate\Support\Arr;

/**
 * The information sheet as one link opens it: whose it is and what is already known, so it is not asked again. The page
 * and its validation both work from this object.
 *
 * A form sent back for changes asks only for the parts the recruiter chose, starting from what the candidate sent before;
 * the rest is neither shown nor changed.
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
     * The candidate filled it in before, and was asked to change something.
     */
    public function isCorrection(): bool
    {
        return $this->sheet?->submitted_at !== null;
    }

    /**
     * Whether any of these parts (InformationSheetFields::parts()) is asked. Null, what every form asks, always is.
     */
    public function asks(?string ...$parts): bool
    {
        return ! $this->isCorrection() || in_array(null, $parts, true) || array_intersect($parts, $this->sheet->changes_requested ?? []) !== [];
    }

    /**
     * When the candidate verified this number on the form they sent before; null when they did not, or it is another one.
     */
    public function mobileVerifiedAt(string $mobile): ?string
    {
        $before = $this->isCorrection() ? $this->sheet->details()['personal'] : [];

        return filled($before['mobile_verified_at'] ?? null) && PhoneNumber::key($before['mobile']) === PhoneNumber::key($mobile) ? $before['mobile_verified_at'] : null;
    }

    /**
     * The recruiter names the position when sending the form; otherwise the candidate does.
     */
    public function asksPosition(): bool
    {
        return $this->asks('job') && $this->sheet?->requisition === null;
    }

    public function asksSource(): bool
    {
        return $this->asks('job') && $this->sheet?->source_id === null && $this->sheet?->candidate_id === null && $this->sources() !== [];
    }

    /**
     * What the candidate sent before, for the fields of the parts they are asked to change: [field name, value] each. The
     * Aadhaar number is left out: it is written again, not shown to whoever opens the link.
     *
     * @return list<array{string, string}>
     */
    public function earlierAnswers(): array
    {
        if (! $this->isCorrection()) {
            return [];
        }

        $answers = InformationSheetFields::answers($this->sheet->details());
        $answers = [...$answers, 'position' => InformationSheetFields::OTHER_POSITION, 'position_other' => $answers['position_title']];
        $asked = array_filter(Arr::except($answers, ['aadhaar', 'position_title', 'mobile_verified_at']), fn (string $question): bool => $this->asks(InformationSheetFields::partOf($question)), ARRAY_FILTER_USE_KEY);

        return array_merge(...array_map(self::fields(...), array_keys($asked), array_values($asked)));
    }

    /**
     * An answer as the fields that hold it on the form: a date in its dropdowns, a list in its rows.
     *
     * @return list<array{string, string}>
     */
    private static function fields(string $name, mixed $value): array
    {
        return match (true) {
            $value === null, $value === false, $value === [] => [],
            is_array($value) => array_merge(...array_map(fn (string|int $key): array => self::fields("{$name}[{$key}]", $value[$key]), array_keys($value))),
            $name === 'date_of_birth' => array_map(fn (string $part, string $number): array => ["dob[{$part}]", (string) (int) $number], ['y', 'm', 'd'], explode('-', $value)),
            preg_match('/\[(from|to)\]$/', $name) === 1 => array_map(fn (string $part, string $number): array => ["{$name}[{$part}]", (string) (int) $number], ['y', 'm'], explode('-', $value)),
            default => [[$name, $value === true ? '1' : (string) $value]],
        };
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
