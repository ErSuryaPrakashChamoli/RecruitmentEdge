<?php

namespace App\Services;

use App\Enums\OfferLetterDesign;
use App\Enums\OfferLetterType;
use App\Models\ConsultantCategory;
use App\Models\Offer;
use App\Models\OfferLetterTemplate;
use App\Models\SalaryStructure;
use App\Models\SigningAuthority;
use App\Services\Integrations\Humiq\HumiqCatalogues;
use App\Services\Metrics\MetricPeriod;
use App\Services\Salary\SalaryAnnexure;
use App\Services\Salary\SalaryBreakup;
use App\Services\Salary\WordSalaryLetter;
use Barryvdh\DomPDF\Facade\Pdf;
use Closure;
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
 *
 * The company's logo (OfferLetterTemplate::logo_path) stands where the letter has the company_logo tag, else at the top
 * of its first page; the letterhead design has it in the header of every page. Unless its template says not to, every
 * letter has the watermark: the company's name and "CONFIDENTIAL" across every page (LetterWatermark).
 *
 * The candidate signs the letter they accept on the offer page (owner, 2026-12-23). Their place to sign is their side of
 * the signatures, or where the letter has the candidate_signature and acceptance_date tags, else a place of its own at the
 * end. A letter is issued with that place still open in a copy of it (issuable(), fillWordTemplate() forSigning), and the
 * copy with their signature in it is made from that copy (signedPdf(), signWordLetter()), so it differs from the letter they
 * read in nothing else. Everywhere else the place is blank.
 *
 * Every letter can name the category chosen on the offer, with its target, and list every active category at the
 * consultant_categories tag (owner, 2026-12-24: every offer has a category). The company is the one chosen on
 * the offer from HumIQ's list, by its legal name; without one, the organisation's own legal name.
 */
class OfferLetterRenderer
{
    /** The merge tag the table of the salary breakup stands for. */
    public const string SALARY_BREAKUP = 'salary_breakup';

    /** The merge tag that stands for the whole Annexure A, on a page of its own. */
    public const string ANNEXURE = 'salary_annexure';

    /** The merge tag that stands for the place where both sides sign. */
    public const string SIGNATURES = 'signatures';

    /** The merge tag that stands for the company's logo. */
    public const string LOGO = 'company_logo';

    /** The merge tag that stands for the picture of the candidate's signature, once they have signed. */
    public const string CANDIDATE_SIGNATURE = 'candidate_signature';

    /** The merge tag that stands for when the candidate signed. */
    public const string ACCEPTANCE_DATE = 'acceptance_date';

    /** Where the candidate signed, on their side of the signatures. Nobody types it in a letter. */
    private const string ACCEPTANCE_PLACE = 'acceptance_place';

    /** The candidate's place to sign at the end of a letter that has none. Nobody types it in a letter. */
    private const string CANDIDATE_ACCEPTANCE = 'candidate_acceptance';

    /** What stays open in a letter until the candidate signs it. */
    private const array CANDIDATE_PARTS = [self::CANDIDATE_SIGNATURE, self::ACCEPTANCE_DATE, self::ACCEPTANCE_PLACE, self::CANDIDATE_ACCEPTANCE];

    /** The merge tag that stands for the table of every category, with its target. */
    public const string CONSULTANT_CATEGORIES = 'consultant_categories';

    /** Tags that stand for a table, which goes in after the letter has been sanitized. */
    private const array TABLES = [self::SALARY_BREAKUP, self::ANNEXURE, self::SIGNATURES, self::CONSULTANT_CATEGORIES];

    /**
     * Merge tags filled from the category chosen on the offer, by the category's own attribute. Every offer has one since
     * 2026-12-24 (owner); the pay comes from the salary structure, so the category's referral fee is no tag any more.
     */
    public const array CATEGORY_TAGS = [
        'consultant_category' => 'name',
        'category_description' => 'description',
        'assigned_target' => 'target',
        'target_unit' => 'target_unit',
        'target_period' => 'target_period',
    ];

    /**
     * Tags no new letter may have, by the tag whose value they are filled with in a letter kept with them. A consultant's
     * referral fee was the category's until 2026-12-24 (owner): now it is the pay of the salary structure. A file with
     * them is refused (unknownPlaceholdersIn()), but one already kept never goes out with ${referral_fee} in it.
     *
     * @var array<string, string>
     */
    public const array RETIRED_TAGS = [
        'referral_fee' => 'gross_per_month',
        'referral_fee_basis' => 'pay_basis',
    ];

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
        'pay_basis' => 'Pay basis (fixed pay or commission basis)',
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
        self::CANDIDATE_SIGNATURE => 'Candidate\'s signature (picture, once they accept)',
        self::ACCEPTANCE_DATE => 'Date the candidate accepted',
        'consultant_category' => 'Category',
        'category_description' => 'Category: description',
        'assigned_target' => 'Category: target',
        'target_unit' => 'Category: target counted in',
        'target_period' => 'Category: target per',
        self::CONSULTANT_CATEGORIES => 'Every category (table)',
        'payment_timeline' => 'Fees paid within',
        'engagement_notice_period' => 'Notice to end the engagement',
        'recruiter_name' => 'Recruiter name',
        'company_name' => 'Company name',
        self::LOGO => 'Company logo (picture)',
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
            : OfferLetterTemplate::for(OfferPosition::of($offer), $offer->letter_type ?? OfferLetterType::Employment);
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
            'department',
            'location',
        ]);

        $application = $offer->candidateApplication;
        $requisition = $application?->requisition;
        $date = fn (mixed $value): string => $value?->format('d M Y') ?? '—';
        $money = fn (mixed $amount): string => $amount !== null ? ClientCurrency::format((float) $amount) : '—';
        $location = $offer->location ?? $requisition?->location;
        $signatory = array_first($this->signatoriesOf($offer));
        $category = $this->categoryOf($offer);

        $values = [
            'candidate_name' => $application?->candidate?->full_name ?? '—',
            'candidate_email' => $application?->candidate?->email ?? '—',
            'candidate_mobile' => $application?->candidate?->mobile ?? '—',
            'designation' => ($offer->designation ?? $requisition?->designation)?->name ?? '—',
            'department' => $offer->offeredDepartment()?->name ?? '—',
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
            'pay_basis' => $this->structureOf($offer)?->pay_basis?->label() ?? '—',
            'work_location' => implode(', ', array_unique(array_filter([$location?->name, $location?->city]))) ?: '—',
            'employment_type' => $offer->offeredEmploymentType()?->label() ?? '—',
            'signatory_name' => $signatory->name ?? OfferLetterDetails::BLANK,
            'signatory_designation' => $signatory->designation ?? OfferLetterDetails::BLANK,
            ...array_fill_keys(array_keys(OfferLetterDetails::FIELDS), OfferLetterDetails::BLANK),
            ...array_filter($this->details->of($offer, $this->templateFor($offer)), fn (?string $value): bool => $value !== null),
            ...array_map(fn (string $attribute): string => $category === null ? OfferLetterDetails::BLANK : (filled($category->getAttribute($attribute)) ? (string) $category->getAttribute($attribute) : '—'), self::CATEGORY_TAGS),
            ...array_fill_keys(self::TABLES, ''),
            'recruiter_name' => $application?->recruiter?->fullName() ?? '—',
            'company_name' => self::companyName($offer),
            self::LOGO => '',
            'today' => MetricPeriod::now()->format('d M Y'),
        ];

        return [...$values, ...array_map(fn (string $tag): string => $values[$tag], self::RETIRED_TAGS)];
    }

    /**
     * The company's logo for this offer's letter, as a file, or null when its letter has none.
     */
    public function logoOf(Offer $offer): ?string
    {
        return $this->templateFor($offer)?->logoFile();
    }

    /**
     * The words of the watermark on this offer's letter, or null when its template is set to have none: the name of the
     * company the letter is issued by.
     */
    public function watermarkOf(Offer $offer): ?string
    {
        return ($this->templateFor($offer)->watermark ?? true) ? LetterWatermark::text(self::companyName($offer)) : null;
    }

    /**
     * The company the letter is issued by: the one chosen on the offer from HumIQ's list, by its legal name, else the
     * organisation's own legal name.
     */
    public static function companyName(Offer $offer): string
    {
        $company = filled($offer->humiq_company_code) ? app(HumiqCatalogues::class)->lists()?->entry('company', $offer->humiq_company_code) : null;

        return $company !== null ? (string) ($company['legal_name'] ?? $company['name']) : Branding::tenantLegalName();
    }

    /**
     * The salary structure the offer's breakup was worked out with, else the one chosen on it.
     */
    private function structureOf(Offer $offer): ?SalaryStructure
    {
        $id = $offer->breakup()?->structureId ?? $offer->salary_structure_id;

        return $id === null ? null : SalaryStructure::query()->find($id);
    }

    /**
     * The category the letter names, read afresh: a revision's terms may name another one.
     */
    public function categoryOf(Offer $offer): ?ConsultantCategory
    {
        $id = $offer->consultant_category_id;

        return $id === null ? null : ($offer->relationLoaded('consultantCategory') && $offer->consultantCategory?->getKey() === (int) $id
            ? $offer->consultantCategory
            : ConsultantCategory::query()->find($id));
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
     * The sanitized rich-text letter with merge tags filled in, or null when the letter is not rich text. The candidate's
     * place to sign is blank.
     */
    public function renderBody(Offer $offer, bool $signed = false): ?string
    {
        $body = $this->bodyWithPlaceToSign($offer, $signed);

        return $body !== null ? self::withCandidate($body, null) : null;
    }

    /**
     * The rich-text letter with the candidate's place to sign still open.
     */
    private function bodyWithPlaceToSign(Offer $offer, bool $signed): ?string
    {
        $body = $this->bodyFor($offer);

        if (blank($body)) {
            return null;
        }

        $design = $this->designOf($offer);
        $marks = [...self::TABLES, self::LOGO, self::CANDIDATE_SIGNATURE, self::ACCEPTANCE_DATE];
        $html = RichContentRenderer::make($body)
            ->mergeTags([...$this->mergeTagValues($offer), ...array_combine($marks, array_map(self::markOf(...), $marks))])
            ->toHtml();
        $html = $this->withLogo($html, $offer, $design);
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
        $tables = [
            self::ANNEXURE => self::annexureHtml(SalaryAnnexure::example()),
            self::SIGNATURES => self::signaturesHtml(self::signatureRows($named, [self::signatureOf($named, $named['signatory_name'], $named['signatory_designation'])])),
            self::CONSULTANT_CATEGORIES => self::categoriesHtml(ConsultantCategory::letterRows()),
        ];
        $html = RichContentRenderer::make($body)->mergeTags([...$named, ...array_combine(array_keys($tables), array_map(self::markOf(...), array_keys($tables)))])->toHtml();

        foreach ($tables as $tag => $table) {
            $html = self::putTable($html, self::markOf($tag), $table);
        }

        return $html;
    }

    /**
     * The logo where the letter has its tag, else at the top of the letter, except in the letterhead design, which has it
     * in the header of every page.
     */
    private function withLogo(string $html, Offer $offer, OfferLetterDesign $design): string
    {
        $logo = $this->logoOf($offer);
        $picture = $logo !== null ? LetterLogo::html($logo) : '';

        if (str_contains($html, self::markOf(self::LOGO))) {
            return str_replace(self::markOf(self::LOGO), $picture, $html);
        }

        return $picture !== '' && $design !== OfferLetterDesign::Letterhead ? '<p style="margin: 0 0 14px;">'.$picture.'</p>'.$html : $html;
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
            self::SIGNATURES => self::signaturesHtml($this->signatures($offer, $signed, self::markOf(...))),
            self::CONSULTANT_CATEGORIES => self::categoriesHtml(ConsultantCategory::letterRows()),
        };
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $rows  as ConsultantCategory::letterRows() gives them
     */
    private static function categoriesHtml(array $rows): string
    {
        return view('pdf.partials.letter-consultant-categories', ['rows' => $rows])->render();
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
    private function signatures(Offer $offer, bool $signed, Closure $mark): array
    {
        return self::signatureRows($this->mergeTagValues($offer), $this->companySignatures($offer, $signed), $mark, $offer->isConsultant());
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
     * @param  Closure(string): string|null  $mark  how the letter marks what the candidate fills in when they sign; null for lines
     * @param  bool  $isConsultant  a consultant accepts an engagement, not an offer of employment
     * @return array<int, array<int, array{title: string, line: string, picture: string|null, mark?: string, fields: array<string, string>}>>
     */
    private static function signatureRows(array $values, array $company, ?Closure $mark = null, bool $isConsultant = false): array
    {
        return self::inRows([...$company, self::candidateSide($values['candidate_name'], $mark, isConsultant: $isConsultant)]);
    }

    /**
     * The candidate's side of the signatures: with marks for what they fill in by signing, with their signature, or with lines.
     *
     * @param  Closure(string): string|null  $mark
     * @return array{title: string, line: string, picture: string|null, mark?: string, fields: array<string, string>}
     */
    private static function candidateSide(string $name, ?Closure $mark = null, ?CandidateSignOff $signOff = null, bool $isConsultant = false): array
    {
        return [
            'title' => $isConsultant ? 'Accepted by the consultant' : 'Acceptance by the candidate',
            'line' => $isConsultant ? 'Consultant signature' : 'Candidate signature',
            'picture' => $signOff?->picture,
            ...$mark !== null ? ['mark' => $mark(self::CANDIDATE_SIGNATURE)] : [],
            'fields' => [
                'Name' => $name,
                'Date' => $signOff?->date() ?? ($mark !== null ? $mark(self::ACCEPTANCE_DATE) : OfferLetterDetails::BLANK),
                'Place' => $signOff !== null ? CandidateSignOff::PLACE : ($mark !== null ? $mark(self::ACCEPTANCE_PLACE) : OfferLetterDetails::BLANK),
            ],
        ];
    }

    /**
     * The candidate's places to sign filled in: with their signature, or blank while there is none.
     */
    public static function withCandidate(string $html, ?CandidateSignOff $signOff): string
    {
        return strtr($html, [
            self::markOf(self::CANDIDATE_SIGNATURE) => $signOff !== null ? self::signaturePicture($signOff) : '',
            self::markOf(self::ACCEPTANCE_DATE) => $signOff?->date() ?? OfferLetterDetails::BLANK,
            self::markOf(self::ACCEPTANCE_PLACE) => $signOff !== null ? CandidateSignOff::PLACE : OfferLetterDetails::BLANK,
            self::markOf(self::CANDIDATE_ACCEPTANCE) => $signOff !== null ? self::signaturesHtml([[self::candidateSide($signOff->name, signOff: $signOff)]]) : '',
        ]);
    }

    /**
     * The picture of the candidate's signature, standing on the line like the company's.
     */
    private static function signaturePicture(CandidateSignOff $signOff): string
    {
        [$width, $height] = SignaturePicture::sizeInLetter($signOff->picture);

        return '<img src="data:image/png;base64,'.base64_encode((string) file_get_contents($signOff->picture)).'" alt="Signature of '.e($signOff->name).'" style="width: '.$width.'px; height: '.$height.'px; margin-top: '.max(0, 48 - $height).'px;">';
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
        return $this->sourceFor($offer) === 'word'
            ? $this->wordPdf($this->templateFor($offer), $offer, $signed)
            : Pdf::loadHTML(self::withCandidate($this->documentWithPlaceToSign($offer, $signed), null))->output();
    }

    /**
     * The letter to issue, with the company's signatures, for a letter that is not a Word file: the PDF, and the same letter
     * with the candidate's place to sign still open, from which signedPdf() makes their signed copy.
     *
     * @return array{pdf: string, signable: string}
     */
    public function issuable(Offer $offer): array
    {
        $signable = $this->documentWithPlaceToSign($offer, signed: true);

        return ['pdf' => Pdf::loadHTML(self::withCandidate($signable, null))->output(), 'signable' => $signable];
    }

    /**
     * The candidate's signed copy of a letter that issuable() made.
     */
    public function signedPdf(string $signable, CandidateSignOff $signOff): string
    {
        return Pdf::loadHTML(self::withCandidate($signable, $signOff))->output();
    }

    /**
     * The whole letter as DomPDF draws it, with the candidate's place to sign still open: their side of the signatures, the
     * tags the letter has for it, or else a place at its end.
     */
    private function documentWithPlaceToSign(Offer $offer, bool $signed): string
    {
        $html = in_array($this->sourceFor($offer), ['custom', 'rich_text'], true)
            ? view('pdf.offer-letter-template', [
                'offer' => $offer,
                'bodyHtml' => $this->bodyWithPlaceToSign($offer, $signed),
                'letterhead' => $this->designOf($offer) === OfferLetterDesign::Letterhead,
                'footer' => $this->templateFor($offer)?->footer,
                'logo' => $this->logoOf($offer),
                'watermark' => $this->watermarkOf($offer),
            ])->render()
            : view('pdf.offer-letter', [
                'offer' => $offer,
                'breakup' => $this->attachedBreakup($offer),
                'logo' => $this->logoOf($offer),
                'watermark' => $this->watermarkOf($offer),
            ])->render();

        if (str_contains($html, self::markOf(self::CANDIDATE_SIGNATURE))) {
            return $html;
        }

        $end = strripos($html, '</body>');

        return $end !== false ? substr($html, 0, $end).self::markOf(self::CANDIDATE_ACCEPTANCE).substr($html, $end) : $html.self::markOf(self::CANDIDATE_ACCEPTANCE);
    }

    /**
     * Fills a Word template's ${placeholders} from the offer and returns the path of a temporary
     * .docx, which the caller must delete. $forSigning leaves the candidate's place to sign open, for signWordLetter().
     */
    public function fillWordTemplate(OfferLetterTemplate $template, Offer $offer, bool $signed = false, bool $forSigning = false): string
    {
        Settings::setOutputEscapingEnabled(true);

        $processor = new WordSalaryLetter($template->absoluteFilePath());
        $breakup = $offer->breakup();
        $tags = $processor->getVariables();

        if (in_array(self::ANNEXURE, $tags, true)) {
            $processor->putAnnexure(self::ANNEXURE, SalaryAnnexure::of($offer));
        }

        if (in_array(self::CONSULTANT_CATEGORIES, $tags, true)) {
            $processor->putCategories(self::CONSULTANT_CATEGORIES, ConsultantCategory::letterRows());
        }

        if (in_array(self::SIGNATURES, $tags, true)) {
            $processor->putSignatures(self::SIGNATURES, $this->signatures($offer, $signed, self::wordMark(...)));
        } elseif (($rows = $this->signaturesAtEnd($offer, $signed)) !== []) {
            $processor->addSignatures($rows);
        }

        if (! in_array(self::CANDIDATE_SIGNATURE, $processor->getVariables(), true)) {
            $processor->addPlaceholderAtEnd(self::CANDIDATE_ACCEPTANCE);
        }

        if ($breakup !== null && in_array(self::SALARY_BREAKUP, $tags, true)) {
            $processor->putBreakup(self::SALARY_BREAKUP, $breakup);
        } elseif ($breakup !== null && $template->attach_breakup && ! in_array(self::ANNEXURE, $tags, true)) {
            $processor->addBreakupPage($breakup);
        }

        $processor->putLogo(self::LOGO, $this->logoOf($offer));

        if (($watermark = $this->watermarkOf($offer)) !== null) {
            $processor->addWatermark($watermark);
        }

        foreach ($this->mergeTagValues($offer) as $tag => $value) {
            $processor->setValue($tag, $value);
        }

        if (! $forSigning) {
            self::blankCandidateParts($processor);
        }

        $path = sys_get_temp_dir().'/offer-letter-'.Str::uuid().'.docx';
        $processor->saveAs($path);

        return $path;
    }

    /**
     * A Word letter that fillWordTemplate() left open for signing, as it is issued: the candidate's place to sign blank.
     * Returns the path of a temporary .docx, which the caller must delete.
     */
    public function withBlankPlaceToSign(string $signableDocx): string
    {
        Settings::setOutputEscapingEnabled(true);

        $processor = new WordSalaryLetter($signableDocx);
        self::blankCandidateParts($processor);
        $path = sys_get_temp_dir().'/offer-letter-'.Str::uuid().'.docx';
        $processor->saveAs($path);

        return $path;
    }

    /**
     * The candidate's signed copy of a Word letter that fillWordTemplate() left open for signing. Returns the path of a
     * temporary .docx, which the caller must delete.
     */
    public function signWordLetter(string $signableDocx, CandidateSignOff $signOff): string
    {
        Settings::setOutputEscapingEnabled(true);

        $processor = new WordSalaryLetter($signableDocx);
        [$width, $height] = SignaturePicture::sizeInLetter($signOff->picture);
        $processor->putPicture(self::CANDIDATE_SIGNATURE, $signOff->picture, $width, $height);
        $processor->putSignatures(self::CANDIDATE_ACCEPTANCE, [[self::candidateSide($signOff->name, signOff: $signOff)]]);
        $processor->setValue(self::ACCEPTANCE_DATE, $signOff->date());
        $processor->setValue(self::ACCEPTANCE_PLACE, CandidateSignOff::PLACE);
        $path = sys_get_temp_dir().'/offer-letter-'.Str::uuid().'.docx';
        $processor->saveAs($path);

        return $path;
    }

    private static function blankCandidateParts(WordSalaryLetter $processor): void
    {
        foreach (self::CANDIDATE_PARTS as $tag) {
            $processor->setValue($tag, in_array($tag, [self::ACCEPTANCE_DATE, self::ACCEPTANCE_PLACE], true) ? OfferLetterDetails::BLANK : '');
        }
    }

    private static function wordMark(string $tag): string
    {
        return '${'.$tag.'}';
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
