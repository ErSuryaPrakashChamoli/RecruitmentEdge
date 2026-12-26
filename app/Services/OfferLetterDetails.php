<?php

namespace App\Services;

use App\Enums\OfferLetterType;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\Location;
use App\Models\Offer;
use App\Models\OfferLetterTemplate;
use App\Models\Shift;
use App\Models\SigningAuthority;
use App\Services\InformationSheets\InformationSheetFields;
use ZipArchive;

/**
 * What a full employment offer letter names beside the pay and the dates: probation, notice, working days, who signs, and
 * the like. Each one is a merge tag of the letter. The value is, in order: what was typed for this offer, the usual value
 * kept with the letter, and what RMS knows itself (the reporting manager and shift chosen on the offer, else the
 * requisition's, the location, the address on the candidate's information form).
 *
 * Who signs for the company is one of them: people from the list of signing authorities, as many as the letter says
 * (OfferLetterTemplate::company_signatures).
 *
 * Only what a letter really uses is asked for, and an offer is not released while its letter still has a blank.
 */
final class OfferLetterDetails
{
    /** How a blank looks in a letter that is only being looked at. */
    public const string BLANK = '__________';

    /** Different for every person, so a letter keeps no usual value for them. */
    public const array PERSONAL = ['candidate_address', 'reporting_manager'];

    public const array WORK_ARRANGEMENTS = ['Office-based', 'Hybrid', 'Remote'];

    /** Merge tags that say who signs. */
    private const array SIGNATURE_TAGS = [OfferLetterRenderer::SIGNATURES, 'signatory_name', 'signatory_designation'];

    /**
     * Merge tag => its name, and the unit where it is a number. Those with "signs" are no tags but the people who sign, in
     * their order: what is kept for them is the id of a SigningAuthority. Those with "type" belong to letters of that type
     * only, so the other letters do not ask for a usual value.
     *
     * @var array<string, array{label: string, unit?: string, max?: int, example?: string, signs?: true, type?: OfferLetterType}>
     */
    public const array FIELDS = [
        'candidate_address' => ['label' => 'Candidate address'],
        'reporting_manager' => ['label' => 'Reporting to', 'example' => 'e.g. Anita Rao, Sales Head'],
        'work_arrangement' => ['label' => 'Work arrangement'],
        'working_days' => ['label' => 'Working days', 'example' => 'e.g. Monday to Friday'],
        'working_hours' => ['label' => 'Working hours', 'example' => 'e.g. 9:30 AM to 6:30 PM'],
        'probation_period' => ['label' => 'Probation period', 'unit' => 'month', 'max' => 24, 'type' => OfferLetterType::Employment],
        'probation_notice_period' => ['label' => 'Notice during probation', 'unit' => 'day', 'max' => 365, 'type' => OfferLetterType::Employment],
        'notice_period' => ['label' => 'Notice after confirmation', 'unit' => 'day', 'max' => 365, 'type' => OfferLetterType::Employment],
        'payment_timeline' => ['label' => 'Fees paid within', 'unit' => 'day', 'max' => 365, 'type' => OfferLetterType::Consultant],
        'engagement_notice_period' => ['label' => 'Notice to end the engagement', 'unit' => 'day', 'max' => 365, 'type' => OfferLetterType::Consultant],
        'reporting_time' => ['label' => 'Reporting time on the first day', 'example' => 'e.g. 10:00 AM'],
        'reporting_place' => ['label' => 'Where to report, or whom to ask for'],
        'signatory_1' => ['label' => 'Signed by', 'signs' => true],
        'signatory_2' => ['label' => 'Signed by (2nd)', 'signs' => true],
        'signatory_3' => ['label' => 'Signed by (3rd)', 'signs' => true],
        'signatory_4' => ['label' => 'Signed by (4th)', 'signs' => true],
        'signatory_5' => ['label' => 'Signed by (5th)', 'signs' => true],
        'signatory_6' => ['label' => 'Signed by (6th)', 'signs' => true],
    ];

    /**
     * What is worth keeping of what was typed: known details with a value, numbers as numbers.
     *
     * @param  array<string, mixed>|null  $typed
     * @return array<string, int|string>|null null when nothing is left
     */
    public static function clean(?array $typed): ?array
    {
        $kept = [];

        foreach (self::FIELDS as $key => $field) {
            $value = $typed[$key] ?? null;
            $value = is_scalar($value) ? trim((string) $value) : '';

            if ($value === '') {
                continue;
            }

            if (! isset($field['unit']) && ! isset($field['signs'])) {
                $kept[$key] = mb_substr($value, 0, 255);
            } elseif (ctype_digit($value) && (int) $value > 0) {
                $kept[$key] = min((int) $value, $field['max'] ?? PHP_INT_MAX);
            }
        }

        return $kept !== [] ? $kept : null;
    }

    /**
     * The details a letter uses, in the order they are asked for.
     *
     * @return array<int, string>
     */
    public function usedBy(?OfferLetterTemplate $template, ?string $ownWording = null): array
    {
        $tags = self::tagsIn($template, $ownWording);

        // A letter with a place to sign is signed by somebody; without one, only when it says how many people sign.
        $signatures = max((int) $template?->company_signatures, array_intersect(self::SIGNATURE_TAGS, $tags) !== [] ? 1 : 0);

        return array_values(array_intersect(array_keys(self::FIELDS), [...$tags, ...self::signatures($signatures)]));
    }

    /**
     * Whether the letter says itself where both sides sign. Without that the signatures stand at its end.
     */
    public function hasPlaceToSign(?OfferLetterTemplate $template): bool
    {
        return in_array(OfferLetterRenderer::SIGNATURES, self::tagsIn($template), true);
    }

    /**
     * The names under which the people who sign are kept: all of them, or the first so many.
     *
     * @return array<int, string>
     */
    public static function signatures(?int $count = null): array
    {
        return array_slice(array_keys(array_filter(self::FIELDS, fn (array $field): bool => isset($field['signs']))), 0, $count);
    }

    /**
     * What stands in the letter by itself when nothing is typed for the offer; null where somebody has to type it.
     *
     * @param  array<int, string>  $used  as usedBy() gives them
     * @return array<string, string|null> merge tag => value
     */
    public function automatic(array $used, ?OfferLetterTemplate $template, ?CandidateApplication $application, ?Location $location, ?Employee $manager = null, ?Shift $shift = null): array
    {
        return $this->values($used, $template, $application, $location, null, $manager, $shift);
    }

    /**
     * @param  array<int, string>  $used  as usedBy() gives them
     * @param  array<string, mixed>|null  $typed  for this offer
     * @param  Employee|null  $manager  chosen on the offer; else the requisition's
     * @param  Shift|null  $shift  chosen on the offer; else the requisition's
     * @return array<string, string|null> merge tag => value, null where the letter has a blank
     */
    public function values(array $used, ?OfferLetterTemplate $template, ?CandidateApplication $application, ?Location $location, ?array $typed, ?Employee $manager = null, ?Shift $shift = null): array
    {
        $chosen = self::chosen($used, $template, $typed);
        $people = $this->people($chosen);
        $values = [];

        foreach ($used as $key) {
            $values[$key] = match (true) {
                isset(self::FIELDS[$key]['signs']) => ($people[$key] ?? null)?->label(),
                isset($chosen[$key]) => self::inWords($key, $chosen[$key]),
                default => $this->known($key, $application, $location, $manager, $shift) ?: null,
            };
        }

        return $values;
    }

    /**
     * Who signs the offer's letter for the company, in their order.
     *
     * @return array<int, SigningAuthority|null> null for a place nobody can sign yet
     */
    public function signatories(Offer $offer, ?OfferLetterTemplate $template): array
    {
        $places = array_values(array_intersect($this->usedBy($template, $offer->offer_letter_body), self::signatures()));
        $people = $this->people(self::chosen($places, $template, $offer->letter_details));

        return array_map(fn (string $place): ?SigningAuthority => $people[$place] ?? null, $places);
    }

    /**
     * @return array<string, string|null> merge tag => value, null where the offer's letter has a blank
     */
    public function of(Offer $offer, ?OfferLetterTemplate $template): array
    {
        $application = $offer->candidateApplication;

        return $this->values($this->usedBy($template, $offer->offer_letter_body), $template, $application, $offer->location ?? $application?->requisition?->location, $offer->letter_details, $offer->reportingManager, $offer->shift);
    }

    /**
     * Why the letter cannot go out yet, or null: it names something nobody has filled in, or its Word file has a
     * placeholder RMS does not fill (owner, 2026-12-26: a kept letter went out with ${referral_fee} in it).
     */
    public function blocker(Offer $offer): ?string
    {
        $template = app(OfferLetterRenderer::class)->templateFor($offer);

        if ($offer->isConsultant() && blank($offer->offer_letter_body) && $template?->letter_type !== OfferLetterType::Consultant) {
            return 'A consultant is engaged with a consultant engagement letter: choose one, or add one under Offer Letter Templates first.';
        }

        $unfilled = blank($offer->offer_letter_body) && $template?->isWord()
            ? array_values(array_unique(array_diff(self::tagsIn($template), array_keys([...OfferLetterRenderer::MERGE_TAGS, ...OfferLetterRenderer::RETIRED_TAGS]))))
            : [];

        if ($unfilled !== []) {
            return "The letter \"{$template->name}\" has placeholders RMS does not fill: ".collect($unfilled)->map(fn (string $tag): string => '${'.$tag.'}')->join(', ', ' and ')
                .'. Upload a new version of it under Offer Letter Templates; its Placeholder guide lists every one RMS fills.';
        }

        $missing = $this->missing($offer);

        return $missing !== [] ? 'The offer letter still has blanks: '.collect($missing)->join(', ', ' and ').'.' : null;
    }

    /**
     * @return array<int, string> the names of what the offer's letter needs and nobody has filled in
     */
    public function missing(Offer $offer): array
    {
        $renderer = app(OfferLetterRenderer::class);
        $template = $renderer->templateFor($offer);
        $blank = array_map(fn (string $key): string => self::FIELDS[$key]['label'], array_keys($this->of($offer, $template), null, true));
        $namesCategory = array_intersect(array_keys(OfferLetterRenderer::CATEGORY_TAGS), self::tagsIn($template, $offer->offer_letter_body)) !== [];

        return $namesCategory && $renderer->categoryOf($offer) === null ? ['Category', ...$blank] : $blank;
    }

    /**
     * Whether the details are those a letter of this type asks for.
     */
    public static function isFor(string $key, OfferLetterType $type): bool
    {
        return (self::FIELDS[$key]['type'] ?? $type) === $type;
    }

    /**
     * What was typed for the offer, else the usual value of its letter.
     *
     * @param  array<int, string>  $used
     * @param  array<string, mixed>|null  $typed
     * @return array<string, int|string>
     */
    private static function chosen(array $used, ?OfferLetterTemplate $template, ?array $typed): array
    {
        $usual = array_diff_key(self::clean($template?->letter_details) ?? [], array_flip(self::PERSONAL));

        return array_intersect_key([...$usual, ...(self::clean($typed) ?? [])], array_flip($used));
    }

    /**
     * Those who can really sign: still active, with a signature, and nobody in two places of one letter.
     *
     * @param  array<string, int|string>  $chosen  as chosen() gives them
     * @return array<string, SigningAuthority>
     */
    private function people(array $chosen): array
    {
        $ids = [];

        // In the order they sign, so that of two places with the same person the later one is the blank.
        foreach (self::signatures() as $place) {
            if (isset($chosen[$place]) && ! in_array($chosen[$place], $ids, true)) {
                $ids[$place] = $chosen[$place];
            }
        }

        if ($ids === []) {
            return [];
        }

        $people = SigningAuthority::query()->whereKey($ids)->get()->filter(fn (SigningAuthority $authority): bool => $authority->canSign())->keyBy('id');

        return array_filter(array_map(fn (int|string $id): ?SigningAuthority => $people->get($id), $ids));
    }

    /**
     * What RMS has on record. Looked up only for a letter that uses it: the address is on the candidate's own form.
     */
    private function known(string $key, ?CandidateApplication $application, ?Location $location, ?Employee $manager, ?Shift $shift): ?string
    {
        $requisition = $application?->requisition;
        $manager ??= $requisition?->reportingManager;

        return match ($key) {
            'candidate_address' => is_array($address = $application?->candidate?->informationSheets()->first()?->details()['address']['present'] ?? null) ? InformationSheetFields::addressLine($address) : null,
            'reporting_manager' => implode(', ', array_filter([$manager?->fullName(), $manager?->designation?->name])),
            'working_hours' => ($shift ?? $requisition?->workShift)?->timingLabel(),
            'reporting_place' => $location?->name,
            default => null,
        };
    }

    /**
     * "6 months", "30 days", or the words as they were typed.
     */
    private static function inWords(string $key, int|string $value): string
    {
        $unit = self::FIELDS[$key]['unit'] ?? null;

        return $unit !== null ? "{$value} {$unit}".((int) $value === 1 ? '' : 's') : (string) $value;
    }

    /**
     * @return array<int, string> the merge tags of the letter
     */
    private static function tagsIn(?OfferLetterTemplate $template, ?string $ownWording = null): array
    {
        return match (true) {
            filled($ownWording) => self::tagsOf((string) $ownWording),
            $template?->isWord() => $template->hasFile() ? self::placeholdersOf($template->absoluteFilePath()) : [],
            default => self::tagsOf((string) $template?->body),
        };
    }

    /**
     * @return array<int, string>
     */
    private static function tagsOf(string $html): array
    {
        preg_match_all('/data-id="([a-z_]+)"/', $html, $found);

        return $found[1];
    }

    /**
     * The ${placeholders} of a Word file. Word may cut one into pieces, so they are read from the words alone.
     *
     * @return array<int, string>
     */
    private static function placeholdersOf(string $path): array
    {
        $file = new ZipArchive;

        if ($file->open($path, ZipArchive::RDONLY) !== true) {
            return [];
        }

        $words = '';

        for ($index = 0; $index < $file->numFiles; $index++) {
            if (preg_match('#^word/(document|header\d*|footer\d*)\.xml$#', (string) $file->getNameIndex($index)) === 1) {
                $words .= strip_tags((string) $file->getFromIndex($index)).' ';
            }
        }

        $file->close();
        preg_match_all('/\$\{([a-z_]+)\}/', $words, $found);

        return $found[1];
    }
}
