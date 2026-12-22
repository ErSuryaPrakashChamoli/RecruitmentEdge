<?php

namespace App\Services;

use App\Enums\OfferLetterDesign;
use App\Models\Offer;
use App\Models\OfferLetterTemplate;
use App\Models\SigningAuthority;
use App\Services\Metrics\MetricPeriod;
use App\Services\Salary\SalaryAnnexure;
use App\Services\Salary\SalaryBreakup;
use App\Services\Salary\WordSalaryLetter;
use Barryvdh\DomPDF\Facade\Pdf;
use Dom\HTMLDocument;
use DomainException;
use Filament\Forms\Components\RichEditor\RichContentRenderer;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\TemplateProcessor;
use Throwable;

/**
 * Turns an offer into the PDF offer letter sent to the candidate. The letter comes from, in order:
 * the offer's own customised rich-text body, the template chosen for the offer (while active), the
 * one the administrator made for such a position (OfferLetterTemplate::for()), then the default
 * template — which falls back to the protected Word system template. A Word template's ${merge_tag}
 * placeholders are filled and the document converted to PDF (WordToPdfConverter); rich text is
 * rendered with its merge tags filled. Values are taken from the offer at render time, so later
 * salary or date changes still flow in. With no usable template, the built-in pdf.offer-letter view
 * is used.
 *
 * The salary breakup stands where the letter has the salary_breakup tag. A letter without the tag
 * gets it as an annexure on a page of its own, unless its template says not to (attach_breakup).
 * A full letter has the salary_annexure tag instead (Annexure A with every part of the salary and a
 * remark, SalaryAnnexure) and the signatures tag (who signs for the company, and the candidate);
 * what else it names, such as probation and notice, is OfferLetterDetails.
 *
 * A letter that says how many people sign it, but has no place for them, gets their signatures at its end. The picture of
 * a signature is put in only when the letter is issued ($signed): a draft shows who will sign, over an empty line.
 */
class OfferLetterRenderer
{
    /** The merge tag the table of the salary breakup stands for. */
    public const string SALARY_BREAKUP = 'salary_breakup';

    /** The merge tag that stands for the whole Annexure A, on a page of its own. */
    public const string ANNEXURE = 'salary_annexure';

    /** The merge tag that stands for the place where both sides sign. */
    public const string SIGNATURES = 'signatures';

    /** Tags that stand for a table, which goes in after the letter has been sanitized. */
    private const array TABLES = [self::SALARY_BREAKUP, self::ANNEXURE, self::SIGNATURES];

    /**
     * Merge tags available to templates, keyed by tag id — `${id}` in Word files.
     *
     * @var array<string, string>
     */
    public const MERGE_TAGS = [
        'candidate_name' => 'Candidate name',
        'candidate_email' => 'Candidate email',
        'candidate_mobile' => 'Candidate mobile',
        'designation' => 'Designation',
        'department' => 'Department',
        'location' => 'Location',
        'offer_code' => 'Offer code',
        'offer_date' => 'Offer date',
        'offer_valid_until' => 'Offer valid until',
        'expected_joining_date' => 'Expected joining date',
        'offered_ctc' => 'Offered CTC',
        'fixed_salary' => 'Fixed salary',
        'variable_salary' => 'Variable pay',
        'joining_bonus' => 'Joining bonus',
        'gross_per_month' => 'Gross pay per month',
        'take_home_per_month' => 'Take-home per month',
        self::SALARY_BREAKUP => 'Salary breakup (table)',
        self::ANNEXURE => 'Annexure A: salary structure (table)',
        'ctc_per_month' => 'CTC per month',
        'offered_ctc_in_words' => 'Offered CTC in words',
        'work_location' => 'Work location and city',
        'employment_type' => 'Employment type',
        'candidate_address' => 'Candidate address',
        'reporting_manager' => 'Reporting to',
        'work_arrangement' => 'Work arrangement',
        'working_days' => 'Working days',
        'working_hours' => 'Working hours',
        'probation_period' => 'Probation period',
        'probation_notice_period' => 'Notice during probation',
        'notice_period' => 'Notice after confirmation',
        'reporting_time' => 'Reporting time on the first day',
        'reporting_place' => 'Where to report',
        'signatory_name' => 'Signed by',
        'signatory_designation' => 'Designation of who signs',
        self::SIGNATURES => 'Signatures of both sides (table)',
        'recruiter_name' => 'Recruiter name',
        'company_name' => 'Company name',
        'today' => 'Today\'s date',
    ];

    public function __construct(
        private readonly WordToPdfConverter $wordToPdf,
        private readonly OfferLetterDetails $details,
    ) {}

    public function templateFor(Offer $offer): ?OfferLetterTemplate
    {
        return $offer->offerLetterTemplate?->is_active
            ? $offer->offerLetterTemplate
            : OfferLetterTemplate::for(OfferPosition::of($offer));
    }

    /**
     * The letter this offer goes out with, in words.
     */
    public function letterName(Offer $offer): string
    {
        return match ($this->sourceFor($offer)) {
            'custom' => 'Own wording, written for this offer',
            'built_in' => 'The built-in letter',
            default => (string) $this->templateFor($offer)?->name,
        };
    }

    /**
     * The breakup that goes with this offer's letter as an annexure, or null: the offer has none, or the letter's template
     * does not want it.
     */
    public function attachedBreakup(Offer $offer): ?SalaryBreakup
    {
        return ($this->templateFor($offer)->attach_breakup ?? true) ? $offer->breakup() : null;
    }

    /**
     * Where the letter comes from: 'custom' (the offer's own wording), 'word' or 'rich_text' (a
     * template), or 'built_in'.
     */
    public function sourceFor(Offer $offer): string
    {
        if (filled($offer->offer_letter_body)) {
            return 'custom';
        }

        $template = $this->templateFor($offer);

        if ($template?->isWord()) {
            return $template->hasFile() ? 'word' : 'built_in';
        }

        return filled($template?->body) ? 'rich_text' : 'built_in';
    }

    /**
     * The rich-text body of the letter, or null when the letter comes from a Word file or the
     * built-in view.
     */
    public function bodyFor(Offer $offer): ?string
    {
        return match ($this->sourceFor($offer)) {
            'custom' => $offer->offer_letter_body,
            'rich_text' => $this->templateFor($offer)?->body,
            default => null,
        };
    }

    /**
     * @return array<string, string>
     */
    public function mergeTagValues(Offer $offer): array
    {
        $offer->loadMissing([
            'candidateApplication.candidate',
            'candidateApplication.recruiter',
            'candidateApplication.requisition.department',
            'candidateApplication.requisition.designation',
            'candidateApplication.requisition.location',
            'designation',
            'location',
        ]);

        $application = $offer->candidateApplication;
        $requisition = $application?->requisition;
        $date = fn (mixed $value): string => $value?->format('d M Y') ?? '—';
        $money = fn (mixed $amount): string => $amount !== null ? ClientCurrency::format((float) $amount) : '—';
        $location = $offer->location ?? $requisition?->location;
        $signatory = array_first($this->signatoriesOf($offer));

        return [
            'candidate_name' => $application?->candidate?->full_name ?? '—',
            'candidate_email' => $application?->candidate?->email ?? '—',
            'candidate_mobile' => $application?->candidate?->mobile ?? '—',
            'designation' => ($offer->designation ?? $requisition?->designation)?->name ?? '—',
            'department' => $requisition?->department?->name ?? '—',
            'location' => $location?->name ?? '—',
            'offer_code' => $offer->offer_code ?? '—',
            'offer_date' => $date($offer->offer_date),
            'offer_valid_until' => $date($offer->offer_expiry),
            'expected_joining_date' => $date($offer->expected_joining_date),
            'offered_ctc' => $money($offer->offered_ctc),
            'fixed_salary' => $money($offer->fixed_salary),
            'variable_salary' => $money($offer->variable_salary),
            'joining_bonus' => $money($offer->joining_bonus),
            'gross_per_month' => $money($offer->breakup()?->gross()['monthly']),
            'take_home_per_month' => $money($offer->breakup()?->takeHome()['monthly']),
            'ctc_per_month' => $money($offer->offered_ctc !== null ? round((float) $offer->offered_ctc / 12, 2) : null),
            'offered_ctc_in_words' => $offer->offered_ctc !== null ? ClientCurrency::inWords((float) $offer->offered_ctc) : '—',
            'work_location' => implode(', ', array_unique(array_filter([$location?->name, $location?->city]))) ?: '—',
            'employment_type' => $requisition?->employment_type?->label() ?? '—',
            'signatory_name' => $signatory->name ?? OfferLetterDetails::BLANK,
            'signatory_designation' => $signatory->designation ?? OfferLetterDetails::BLANK,
            ...array_fill_keys(array_keys(OfferLetterDetails::FIELDS), OfferLetterDetails::BLANK),
            ...array_filter($this->details->of($offer, $this->templateFor($offer)), fn (?string $value): bool => $value !== null),
            ...array_fill_keys(self::TABLES, ''),
            'recruiter_name' => $application?->recruiter?->fullName() ?? '—',
            'company_name' => Branding::tenantLegalName(),
            'today' => MetricPeriod::now()->format('d M Y'),
        ];
    }

    /**
     * Who signs the offer's letter for the company.
     *
     * @return array<int, SigningAuthority|null> null for a place nobody can sign yet
     */
    public function signatoriesOf(Offer $offer): array
    {
        return $this->details->signatories($offer, $this->templateFor($offer));
    }

    /**
     * The sanitized rich-text letter with merge tags filled in, or null when the letter is not rich text.
     */
    public function renderBody(Offer $offer, bool $signed = false): ?string
    {
        $body = $this->bodyFor($offer);

        if (blank($body)) {
            return null;
        }

        $design = $this->designOf($offer);
        $html = RichContentRenderer::make($body)
            ->mergeTags([...$this->mergeTagValues($offer), ...array_combine(self::TABLES, array_map(self::markOf(...), self::TABLES))])
            ->toHtml();
        $html = $design === OfferLetterDesign::Letterhead ? self::dressTables($html) : $html;
        $hasSalaryTable = str_contains($html, self::markOf(self::SALARY_BREAKUP)) || str_contains($html, self::markOf(self::ANNEXURE));
        $hasPlaceToSign = str_contains($html, self::markOf(self::SIGNATURES));

        foreach (self::TABLES as $tag) {
            if (str_contains($html, self::markOf($tag))) {
                $html = self::putTable($html, self::markOf($tag), $this->tableFor($tag, $offer, $signed));
            }
        }

        if (! $hasPlaceToSign && ($rows = $this->signaturesAtEnd($offer, $signed)) !== []) {
            $html .= self::signaturesHtml($rows);
        }

        return $hasSalaryTable ? $html : $html.$this->annexure($this->attachedBreakup($offer));
    }

    /**
     * A letter before there is an offer: every value as its name in [brackets], and the tables as they will look.
     */
    public static function example(string $body): string
    {
        $named = array_map(fn (string $label): string => "[{$label}]", self::MERGE_TAGS);
        $tables = [self::ANNEXURE => self::annexureHtml(SalaryAnnexure::example()), self::SIGNATURES => self::signaturesHtml(self::signatureRows($named, [self::signatureOf($named, $named['signatory_name'], $named['signatory_designation'])]))];
        $html = RichContentRenderer::make($body)->mergeTags([...$named, ...array_combine(array_keys($tables), array_map(self::markOf(...), array_keys($tables)))])->toHtml();

        foreach ($tables as $tag => $table) {
            $html = self::putTable($html, self::markOf($tag), $table);
        }

        return $html;
    }

    /**
     * What stands in the letter for a table's tag until the letter has been sanitized. Nobody types it.
     */
    private static function markOf(string $tag): string
    {
        return "[[{$tag}]]";
    }

    private function tableFor(string $tag, Offer $offer, bool $signed): string
    {
        return match ($tag) {
            self::SALARY_BREAKUP => ($breakup = $offer->breakup()) !== null ? view('pdf.partials.salary-breakup', ['breakup' => $breakup])->render() : '',
            self::ANNEXURE => self::annexureHtml(SalaryAnnexure::of($offer)),
            self::SIGNATURES => self::signaturesHtml($this->signatures($offer, $signed)),
        };
    }

    private static function annexureHtml(SalaryAnnexure $annexure): string
    {
        return view('pdf.partials.letter-annexure', ['annexure' => $annexure])->render();
    }

    /**
     * @param  array<int, array<int, array{title: string, line: string, picture: string|null, fields: array<string, string>}>>  $rows
     */
    private static function signaturesHtml(array $rows): string
    {
        return view('pdf.partials.letter-signatures', ['rows' => $rows])->render();
    }

    /**
     * The table in place of the paragraph that holds its mark; other words of that paragraph stay above it.
     */
    private static function putTable(string $html, string $mark, string $table): string
    {
        $html = (string) preg_replace_callback(
            '#<(p|h[1-6])\b[^>]*>(?:(?!</\1>).)*'.preg_quote($mark, '#').'(?:(?!</\1>).)*</\1>#su',
            function (array $paragraph) use ($mark, $table): string {
                $words = str_replace($mark, '', $paragraph[0]);

                return (trim(strip_tags($words), " \n\r\t\u{A0}") !== '' ? $words : '').$table;
            },
            $html,
        );

        return str_replace($mark, $table, $html);
    }

    /**
     * Where both sides sign. What is written by hand is left as a line.
     *
     * @return array<int, array<int, array{title: string, line: string, picture: string|null, fields: array<string, string>}>> rows of people who sign
     */
    private function signatures(Offer $offer, bool $signed): array
    {
        return self::signatureRows($this->mergeTagValues($offer), $this->companySignatures($offer, $signed));
    }

    /**
     * For a letter without a place to sign: the company's side alone, because such a letter asks for the candidate's
     * signature in its own words.
     *
     * @return array<int, array<int, array{title: string, line: string, picture: string|null, fields: array<string, string>}>>
     */
    private function signaturesAtEnd(Offer $offer, bool $signed): array
    {
        $isAsked = (int) $this->templateFor($offer)?->company_signatures > 0;

        return $isAsked ? self::inRows($this->companySignatures($offer, $signed)) : [];
    }

    /**
     * @return array<int, array{title: string, line: string, picture: string|null, fields: array<string, string>}>
     */
    private function companySignatures(Offer $offer, bool $signed): array
    {
        $values = $this->mergeTagValues($offer);

        return array_map(fn (?SigningAuthority $person): array => self::signatureOf(
            $values,
            $person->name ?? OfferLetterDetails::BLANK,
            $person->designation ?? OfferLetterDetails::BLANK,
            $signed ? $person?->absoluteSignaturePath() : null,
        ), $this->signatoriesOf($offer));
    }

    /**
     * @param  array<string, string>  $values  merge tag => value
     * @return array{title: string, line: string, picture: string|null, fields: array<string, string>}
     */
    private static function signatureOf(array $values, string $name, string $designation, ?string $picture = null): array
    {
        return ['title' => "For {$values['company_name']}", 'line' => 'Authorised signatory', 'picture' => $picture, 'fields' => ['Name' => $name, 'Designation' => $designation, 'Date' => $values['offer_date']]];
    }

    /**
     * The candidate signs last, after everybody who signs for the company.
     *
     * @param  array<string, string>  $values  merge tag => value
     * @param  array<int, array{title: string, line: string, picture: string|null, fields: array<string, string>}>  $company
     * @return array<int, array<int, array{title: string, line: string, picture: string|null, fields: array<string, string>}>>
     */
    private static function signatureRows(array $values, array $company): array
    {
        $candidate = ['title' => 'Acceptance by the candidate', 'line' => 'Candidate signature', 'picture' => null, 'fields' => ['Name' => $values['candidate_name'], 'Date' => OfferLetterDetails::BLANK, 'Place' => OfferLetterDetails::BLANK]];

        return self::inRows([...$company, $candidate]);
    }

    /**
     * @template TSide of array
     *
     * @param  array<int, TSide>  $sides
     * @return array<int, array<int, TSide>> three beside each other at most, and four as two and two
     */
    private static function inRows(array $sides): array
    {
        return array_chunk($sides, count($sides) === 4 ? 2 : 3);
    }

    private function designOf(Offer $offer): OfferLetterDesign
    {
        return $this->templateFor($offer)->design ?? OfferLetterDesign::Plain;
    }

    /**
     * The editor keeps no styles on a table, so the letterhead design tells its tables apart by their cells: a row of
     * headings, headings on the left, or none at all, which is a box of short facts.
     */
    private static function dressTables(string $html): string
    {
        if (! str_contains($html, '<table')) {
            return $html;
        }

        $document = HTMLDocument::createFromString("<!DOCTYPE html><html><head><meta charset=\"utf-8\"></head><body>{$html}</body></html>", LIBXML_NOERROR);

        foreach ($document->querySelectorAll('table') as $table) {
            if ($table->querySelector('th') === null) {
                $table->setAttribute('class', 'facts');
            }
        }

        foreach ($document->querySelectorAll('tr') as $row) {
            if ($row->querySelector('th') !== null && $row->querySelector('td') === null) {
                $row->setAttribute('class', 'headings');
            }
        }

        return $document->body->innerHTML;
    }

    private function annexure(?SalaryBreakup $breakup): string
    {
        return $breakup !== null ? view('pdf.partials.salary-annexure', ['breakup' => $breakup])->render() : '';
    }

    /**
     * The candidate-facing offer letter as PDF binary.
     *
     * @param  bool  $signed  with the signatures of who signs for the company, for the letter that is issued
     */
    public function pdf(Offer $offer, bool $signed = false): string
    {
        return match ($this->sourceFor($offer)) {
            'word' => $this->wordPdf($this->templateFor($offer), $offer, $signed),
            'custom', 'rich_text' => Pdf::loadView('pdf.offer-letter-template', [
                'offer' => $offer,
                'bodyHtml' => $this->renderBody($offer, $signed),
                'letterhead' => $this->designOf($offer) === OfferLetterDesign::Letterhead,
                'footer' => $this->templateFor($offer)?->footer,
            ])->output(),
            default => Pdf::loadView('pdf.offer-letter', ['offer' => $offer, 'breakup' => $this->attachedBreakup($offer)])->output(),
        };
    }

    /**
     * Fills a Word template's ${placeholders} from the offer and returns the path of a temporary
     * .docx, which the caller must delete.
     */
    public function fillWordTemplate(OfferLetterTemplate $template, Offer $offer, bool $signed = false): string
    {
        Settings::setOutputEscapingEnabled(true);

        $processor = new WordSalaryLetter($template->absoluteFilePath());
        $breakup = $offer->breakup();
        $tags = $processor->getVariables();

        if (in_array(self::ANNEXURE, $tags, true)) {
            $processor->putAnnexure(self::ANNEXURE, SalaryAnnexure::of($offer));
        }

        if (in_array(self::SIGNATURES, $tags, true)) {
            $processor->putSignatures(self::SIGNATURES, $this->signatures($offer, $signed));
        } elseif (($rows = $this->signaturesAtEnd($offer, $signed)) !== []) {
            $processor->addSignatures($rows);
        }

        if ($breakup !== null && in_array(self::SALARY_BREAKUP, $tags, true)) {
            $processor->putBreakup(self::SALARY_BREAKUP, $breakup);
        } elseif ($breakup !== null && $template->attach_breakup && ! in_array(self::ANNEXURE, $tags, true)) {
            $processor->addBreakupPage($breakup);
        }

        foreach ($this->mergeTagValues($offer) as $tag => $value) {
            $processor->setValue($tag, $value);
        }

        $path = sys_get_temp_dir().'/offer-letter-'.Str::uuid().'.docx';
        $processor->saveAs($path);

        return $path;
    }

    /**
     * ${placeholders} in a Word file that are not known merge tags.
     *
     * @return array<int, string>
     *
     * @throws DomainException when the file is not a readable Word document
     */
    public function unknownPlaceholdersIn(string $absoluteDocxPath): array
    {
        try {
            $variables = (new TemplateProcessor($absoluteDocxPath))->getVariables();
        } catch (Throwable) {
            throw new DomainException('The uploaded file is not a readable Word (.docx) document.');
        }

        return array_values(array_diff(array_unique($variables), array_keys(self::MERGE_TAGS)));
    }

    private function wordPdf(OfferLetterTemplate $template, Offer $offer, bool $signed): string
    {
        $docxPath = $this->fillWordTemplate($template, $offer, $signed);

        try {
            return $this->wordToPdf->convert($docxPath);
        } finally {
            File::delete($docxPath);
        }
    }
}
