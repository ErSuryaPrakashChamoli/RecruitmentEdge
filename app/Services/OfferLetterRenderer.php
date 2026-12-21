<?php

namespace App\Services;

use App\Models\Offer;
use App\Models\OfferLetterTemplate;
use App\Services\Metrics\MetricPeriod;
use App\Services\Salary\SalaryBreakup;
use App\Services\Salary\WordSalaryLetter;
use Barryvdh\DomPDF\Facade\Pdf;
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
 */
class OfferLetterRenderer
{
    /** The merge tag the table of the salary breakup stands for. */
    public const string SALARY_BREAKUP = 'salary_breakup';

    private const string BREAKUP_MARK = '[[salary-breakup]]';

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
        'recruiter_name' => 'Recruiter name',
        'company_name' => 'Company name',
        'today' => 'Today\'s date',
    ];

    public function __construct(private readonly WordToPdfConverter $wordToPdf) {}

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

        return [
            'candidate_name' => $application?->candidate?->full_name ?? '—',
            'candidate_email' => $application?->candidate?->email ?? '—',
            'candidate_mobile' => $application?->candidate?->mobile ?? '—',
            'designation' => ($offer->designation ?? $requisition?->designation)?->name ?? '—',
            'department' => $requisition?->department?->name ?? '—',
            'location' => ($offer->location ?? $requisition?->location)?->name ?? '—',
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
            self::SALARY_BREAKUP => '',
            'recruiter_name' => $application?->recruiter?->fullName() ?? '—',
            'company_name' => Branding::tenantLegalName(),
            'today' => MetricPeriod::now()->format('d M Y'),
        ];
    }

    /**
     * The sanitized rich-text letter with merge tags filled in, or null when the letter is not rich text.
     */
    public function renderBody(Offer $offer): ?string
    {
        $body = $this->bodyFor($offer);

        if (blank($body)) {
            return null;
        }

        // The table goes in after the letter has been sanitized, in place of a mark nobody types.
        $html = RichContentRenderer::make($body)
            ->mergeTags([...$this->mergeTagValues($offer), self::SALARY_BREAKUP => self::BREAKUP_MARK])
            ->toHtml();

        return str_contains($html, self::BREAKUP_MARK)
            ? $this->putBreakup($html, $offer->breakup())
            : $html.$this->annexure($this->attachedBreakup($offer));
    }

    /**
     * The table in place of the paragraph that holds its mark; other words of that paragraph stay above it.
     */
    private function putBreakup(string $html, ?SalaryBreakup $breakup): string
    {
        $table = $breakup !== null ? view('pdf.partials.salary-breakup', ['breakup' => $breakup])->render() : '';

        $html = (string) preg_replace_callback(
            '#<(p|h[1-6])\b[^>]*>(?:(?!</\1>).)*'.preg_quote(self::BREAKUP_MARK, '#').'(?:(?!</\1>).)*</\1>#su',
            function (array $paragraph) use ($table): string {
                $words = str_replace(self::BREAKUP_MARK, '', $paragraph[0]);

                return (trim(strip_tags($words), " \n\r\t\u{A0}") !== '' ? $words : '').$table;
            },
            $html,
        );

        return str_replace(self::BREAKUP_MARK, $table, $html);
    }

    private function annexure(?SalaryBreakup $breakup): string
    {
        return $breakup !== null ? view('pdf.partials.salary-annexure', ['breakup' => $breakup])->render() : '';
    }

    /**
     * The candidate-facing offer letter as PDF binary.
     */
    public function pdf(Offer $offer): string
    {
        return match ($this->sourceFor($offer)) {
            'word' => $this->wordPdf($this->templateFor($offer), $offer),
            'custom', 'rich_text' => Pdf::loadView('pdf.offer-letter-template', [
                'offer' => $offer,
                'bodyHtml' => $this->renderBody($offer),
            ])->output(),
            default => Pdf::loadView('pdf.offer-letter', ['offer' => $offer, 'breakup' => $this->attachedBreakup($offer)])->output(),
        };
    }

    /**
     * Fills a Word template's ${placeholders} from the offer and returns the path of a temporary
     * .docx, which the caller must delete.
     */
    public function fillWordTemplate(OfferLetterTemplate $template, Offer $offer): string
    {
        Settings::setOutputEscapingEnabled(true);

        $processor = new WordSalaryLetter($template->absoluteFilePath());
        $breakup = $offer->breakup();

        if ($breakup !== null && in_array(self::SALARY_BREAKUP, $processor->getVariables(), true)) {
            $processor->putBreakup(self::SALARY_BREAKUP, $breakup);
        } elseif ($breakup !== null && $template->attach_breakup) {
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

    private function wordPdf(OfferLetterTemplate $template, Offer $offer): string
    {
        $docxPath = $this->fillWordTemplate($template, $offer);

        try {
            return $this->wordToPdf->convert($docxPath);
        } finally {
            File::delete($docxPath);
        }
    }
}
