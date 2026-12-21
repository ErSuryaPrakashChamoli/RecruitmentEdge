<?php

namespace App\Services;

use App\Models\CandidateApplication;
use App\Models\Location;
use App\Models\Offer;
use App\Models\OfferLetterTemplate;
use App\Services\InformationSheets\InformationSheetFields;
use ZipArchive;

/**
 * What a full employment offer letter names beside the pay and the dates: probation, notice, working days, who signs, and
 * the like. Each one is a merge tag of the letter. The value is, in order: what was typed for this offer, the usual value
 * kept with the letter, and what RMS knows itself (the requisition's reporting manager and shift, the location, the
 * address on the candidate's information form).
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

    /**
     * Merge tag => its name, and the unit where it is a number.
     *
     * @var array<string, array{label: string, unit?: string, max?: int, example?: string}>
     */
    public const array FIELDS = [
        'candidate_address' => ['label' => 'Candidate address'],
        'reporting_manager' => ['label' => 'Reporting to', 'example' => 'e.g. Anita Rao, Sales Head'],
        'work_arrangement' => ['label' => 'Work arrangement'],
        'working_days' => ['label' => 'Working days', 'example' => 'e.g. Monday to Friday'],
        'working_hours' => ['label' => 'Working hours', 'example' => 'e.g. 9:30 AM to 6:30 PM'],
        'probation_period' => ['label' => 'Probation period', 'unit' => 'month', 'max' => 24],
        'probation_notice_period' => ['label' => 'Notice during probation', 'unit' => 'day', 'max' => 365],
        'notice_period' => ['label' => 'Notice after confirmation', 'unit' => 'day', 'max' => 365],
        'reporting_time' => ['label' => 'Reporting time on the first day', 'example' => 'e.g. 10:00 AM'],
        'reporting_place' => ['label' => 'Where to report, or whom to ask for'],
        'signatory_name' => ['label' => 'Signed by', 'example' => 'Name of who signs for the company'],
        'signatory_designation' => ['label' => 'Designation of who signs', 'example' => 'e.g. Head of HR'],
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

            if (! isset($field['unit'])) {
                $kept[$key] = mb_substr($value, 0, 255);
            } elseif (ctype_digit($value) && (int) $value > 0) {
                $kept[$key] = min((int) $value, $field['max']);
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
        $tags = match (true) {
            filled($ownWording) => self::tagsOf((string) $ownWording),
            $template?->isWord() => $template->hasFile() ? self::placeholdersOf($template->absoluteFilePath()) : [],
            default => self::tagsOf((string) $template?->body),
        };

        // The place to sign says who signs.
        $tags = in_array(OfferLetterRenderer::SIGNATURES, $tags, true) ? [...$tags, 'signatory_name', 'signatory_designation'] : $tags;

        return array_values(array_intersect(array_keys(self::FIELDS), $tags));
    }

    /**
     * What stands in the letter by itself when nothing is typed for the offer; null where somebody has to type it.
     *
     * @param  array<int, string>  $used  as usedBy() gives them
     * @return array<string, string|null> merge tag => value
     */
    public function automatic(array $used, ?OfferLetterTemplate $template, ?CandidateApplication $application, ?Location $location): array
    {
        $usual = array_diff_key(self::clean($template?->letter_details) ?? [], array_flip(self::PERSONAL));
        $values = [];

        foreach ($used as $key) {
            $values[$key] = isset($usual[$key]) ? self::inWords($key, $usual[$key]) : ($this->known($key, $application, $location) ?: null);
        }

        return $values;
    }

    /**
     * @param  array<int, string>  $used  as usedBy() gives them
     * @param  array<string, mixed>|null  $typed  for this offer
     * @return array<string, string|null> merge tag => value, null where the letter has a blank
     */
    public function values(array $used, ?OfferLetterTemplate $template, ?CandidateApplication $application, ?Location $location, ?array $typed): array
    {
        $values = $this->automatic($used, $template, $application, $location);

        foreach (array_intersect_key(self::clean($typed) ?? [], $values) as $key => $value) {
            $values[$key] = self::inWords($key, $value);
        }

        return $values;
    }

    /**
     * @return array<string, string|null> merge tag => value, null where the offer's letter has a blank
     */
    public function of(Offer $offer, ?OfferLetterTemplate $template): array
    {
        $application = $offer->candidateApplication;

        return $this->values($this->usedBy($template, $offer->offer_letter_body), $template, $application, $offer->location ?? $application?->requisition?->location, $offer->letter_details);
    }

    /**
     * Why the letter cannot go out yet, or null: it names something nobody has filled in.
     */
    public function blocker(Offer $offer): ?string
    {
        $missing = $this->missing($offer);

        return $missing !== [] ? 'The offer letter still has blanks: '.collect($missing)->join(', ', ' and ').'.' : null;
    }

    /**
     * @return array<int, string> the names of what the offer's letter needs and nobody has filled in
     */
    public function missing(Offer $offer): array
    {
        $blank = array_keys($this->of($offer, app(OfferLetterRenderer::class)->templateFor($offer)), null, true);

        return array_map(fn (string $key): string => self::FIELDS[$key]['label'], $blank);
    }

    /**
     * What RMS has on record. Looked up only for a letter that uses it: the address is on the candidate's own form.
     */
    private function known(string $key, ?CandidateApplication $application, ?Location $location): ?string
    {
        $requisition = $application?->requisition;

        return match ($key) {
            'candidate_address' => is_array($address = $application?->candidate?->informationSheets()->first()?->details()['address']['present'] ?? null) ? InformationSheetFields::addressLine($address) : null,
            'reporting_manager' => implode(', ', array_filter([$requisition?->reportingManager?->fullName(), $requisition?->reportingManager?->designation?->name])),
            'working_hours' => $requisition?->workShift?->timingLabel(),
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
