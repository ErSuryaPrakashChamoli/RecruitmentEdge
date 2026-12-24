<?php

namespace App\Services;

use App\Services\Metrics\MetricPeriod;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;

/**
 * Every placeholder a Word offer letter can use, sorted by what it becomes in the letter (words, a table or a picture),
 * each kind with its own rules of where it may stand, and the words sorted again by what they are about (owner,
 * 2026-12-23). One source for the guide page and its PDF and Word downloads. Every tag of OfferLetterRenderer::MERGE_TAGS
 * is in it: a tag no group names stands under "Other", which a test keeps empty.
 *
 * @phpstan-type Placeholder array{tag: string, syntax: string, label: string, example: string, note: string|null}
 * @phpstan-type Group array{title: string, note: string|null, placeholders: list<Placeholder>}
 * @phpstan-type Kind array{key: string, title: string, summary: string, rules: list<string>, groups: list<Group>}
 */
final class OfferLetterPlaceholderGuide
{
    public const string WORDS = 'words';

    public const string TABLES = 'tables';

    public const string PICTURES = 'pictures';

    /** The title of the group for a tag no other group names. */
    public const string OTHER = 'Other';

    /** Tags that become a table; the whole line they stand on is replaced (WordSalaryLetter::putXml()). */
    private const array TABLE_TAGS = [OfferLetterRenderer::SALARY_BREAKUP, OfferLetterRenderer::ANNEXURE, OfferLetterRenderer::SIGNATURES, OfferLetterRenderer::CONSULTANT_CATEGORIES];

    /** Tags that become a picture. */
    private const array PICTURE_TAGS = [OfferLetterRenderer::LOGO, OfferLetterRenderer::CANDIDATE_SIGNATURE];

    /** The tags that become words, by what they are about. */
    private const array WORD_GROUPS = [
        'Candidate' => ['candidate_name', 'candidate_email', 'candidate_mobile', 'candidate_address'],
        'Position' => ['designation', 'department', 'employment_type', 'location', 'work_location', 'reporting_manager', 'recruiter_name'],
        'Offer and dates' => ['offer_code', 'offer_date', 'offer_valid_until', 'expected_joining_date', 'today'],
        'Pay' => ['offered_ctc', 'offered_ctc_in_words', 'ctc_per_month', 'fixed_salary', 'variable_salary', 'joining_bonus', 'gross_per_month', 'take_home_per_month', 'pay_basis'],
        'Terms of joining' => ['work_arrangement', 'working_days', 'working_hours', 'probation_period', 'probation_notice_period', 'notice_period', 'reporting_time', 'reporting_place'],
        'Category and target' => ['consultant_category', 'category_description', 'assigned_target', 'target_unit', 'target_period'],
        'Consultant engagement' => ['payment_timeline', 'engagement_notice_period'],
        'Signing' => ['signatory_name', 'signatory_designation', OfferLetterRenderer::ACCEPTANCE_DATE],
        'Company' => ['company_name'],
    ];

    /** How the placeholders of a group are filled, said once for all of them. */
    private const array GROUP_NOTES = [
        'Pay' => 'From the salary structure chosen on the offer, for an employee and a consultant alike (a consultant\'s: referral fees less TDS).',
        'Terms of joining' => 'Each one is typed on the offer, else the usual value kept on the template is used.',
        'Category and target' => 'From the category chosen on the offer. Every offer has one, employee or consultant.',
        'Consultant engagement' => 'For a consultant engagement letter.',
    ];

    /** How a placeholder is filled, where its name does not say it all. */
    private const array NOTES = [
        'candidate_address' => 'From the candidate\'s information form.',
        'location' => 'The name of the location only.',
        'work_location' => 'The location with its city.',
        'reporting_manager' => 'Typed on the offer, else the requisition\'s reporting manager.',
        'today' => 'The day the letter is made.',
        'offered_ctc_in_words' => 'As a cheque gives it.',
        'gross_per_month' => 'From the salary breakup.',
        'take_home_per_month' => 'From the salary breakup.',
        'pay_basis' => 'What the administrator marked on the salary structure: Fixed pay or Commission basis.',
        'signatory_name' => 'The first person who signs. Say how many sign, and who, on the template.',
        'signatory_designation' => 'Of the first person who signs.',
        OfferLetterRenderer::ACCEPTANCE_DATE => 'Only in the copy the candidate signs online; a blank line before that.',
        'company_name' => 'The legal name of the company chosen on the offer from HumIQ\'s list, else your organisation\'s legal name.',
        'payment_timeline' => 'Typed on the offer, else the usual value kept on the template.',
        'engagement_notice_period' => 'Typed on the offer, else the usual value kept on the template.',
        OfferLetterRenderer::SALARY_BREAKUP => 'Each part of the pay, per month and per year. A letter with neither this nor ${salary_annexure} gets the breakup on a page of its own at the end, unless its template says not to.',
        OfferLetterRenderer::ANNEXURE => 'Annexure A: every part of the salary with remarks, on a new page. Use this or ${salary_breakup}, not both.',
        OfferLetterRenderer::CONSULTANT_CATEGORIES => 'Every active category with its target and qualifying basis.',
        OfferLetterRenderer::SIGNATURES => 'Who signs for the company, with their signatures once the letter is issued, and the candidate\'s side. A letter without it gets the company\'s signatures at its end.',
        OfferLetterRenderer::LOGO => 'The logo uploaded on the template. A letter without the placeholder has the logo at the top of its first page; with no logo uploaded it stays empty.',
        OfferLetterRenderer::CANDIDATE_SIGNATURE => 'The signature the candidate draws when they accept online, only in their signed copy. A letter with neither this nor ${signatures} gets a place to sign at its end.',
    ];

    /**
     * The three kinds of placeholder, each with its rules and its placeholders.
     *
     * @return list<Kind>
     */
    public function kinds(): array
    {
        $examples = $this->examples();
        $row = fn (string $tag): array => [
            'tag' => $tag,
            'syntax' => self::syntax($tag),
            'label' => OfferLetterRenderer::MERGE_TAGS[$tag],
            'example' => $examples[$tag] ?? '',
            'note' => self::NOTES[$tag] ?? null,
        ];

        $wordTags = array_values(array_diff(array_keys(OfferLetterRenderer::MERGE_TAGS), self::TABLE_TAGS, self::PICTURE_TAGS));
        $groups = [];

        foreach ([...self::WORD_GROUPS, self::OTHER => array_values(array_diff($wordTags, array_merge(...array_values(self::WORD_GROUPS))))] as $title => $tags) {
            $tags = array_values(array_intersect($tags, $wordTags));

            if ($tags !== []) {
                $groups[] = ['title' => $title, 'note' => self::GROUP_NOTES[$title] ?? null, 'placeholders' => array_map($row, $tags)];
            }
        }

        return [
            [
                'key' => self::WORDS,
                'title' => 'Words',
                'summary' => 'Become a name, a date, an amount or a few words.',
                'rules' => [
                    'Put it anywhere: inside a sentence, in a table cell, in the header or the footer.',
                    'The value keeps the placeholder\'s font, size and colour, so format the placeholder the way the value should look.',
                    'A value the offer does not have yet shows as —. A term of joining or of the engagement still empty shows as a line (__________), and the offer cannot be released until it is filled in.',
                ],
                'groups' => $groups,
            ],
            [
                'key' => self::TABLES,
                'title' => 'Tables',
                'summary' => 'Become a whole table.',
                'rules' => [
                    'Put it alone on a line of its own: the whole line becomes the table, so anything else typed on that line is lost.',
                    'Not in the header or the footer: there it is left empty.',
                ],
                'groups' => [['title' => 'Tables', 'note' => null, 'placeholders' => array_map($row, self::TABLE_TAGS)]],
            ],
            [
                'key' => self::PICTURES,
                'title' => 'Pictures',
                'summary' => 'Become a picture, sized by itself.',
                'rules' => [
                    'Put it where the picture should stand, best on a line of its own.',
                ],
                'groups' => [['title' => 'Pictures', 'note' => null, 'placeholders' => array_map($row, self::PICTURE_TAGS)]],
            ],
        ];
    }

    /**
     * What holds for every placeholder.
     *
     * @return list<string>
     */
    public function rules(): array
    {
        return [
            'Write it exactly as shown: a dollar sign, curly brackets and the name in small letters, with no spaces, such as ${candidate_name}. Copying it from this guide is safest.',
            'A placeholder may stand in the letter as often as you like.',
            'A misspelt placeholder, or one not in this guide, is refused when you upload the Word file, and its name is shown.',
            'Writing the letter on this site instead of in Word? In the letter editor type {{ and pick the field from the list. The fields are the same.',
        ];
    }

    /**
     * The guide as a PDF, for reading or printing.
     */
    public function pdf(): string
    {
        return Pdf::loadView('pdf.offer-letter-placeholders', ['kinds' => $this->kinds(), 'rules' => $this->rules(), 'company' => Branding::tenantName()])
            ->setPaper('a4')
            // Only the letters used, so the file is small.
            ->setOption('isFontSubsettingEnabled', true)
            ->output();
    }

    /**
     * The guide as a Word file, so a placeholder can be copied from it straight into a letter.
     */
    public function docx(): string
    {
        // Else a name such as "Rao & Sons" would break the file.
        Settings::setOutputEscapingEnabled(true);
        $path = sys_get_temp_dir().'/offer-letter-placeholders-'.Str::uuid().'.docx';

        try {
            IOFactory::createWriter($this->wordDocument(), 'Word2007')->save($path);

            return (string) file_get_contents($path);
        } finally {
            File::delete($path);
        }
    }

    public static function syntax(string $tag): string
    {
        return '${'.$tag.'}';
    }

    private function wordDocument(): PhpWord
    {
        $phpWord = new PhpWord;
        $phpWord->setDefaultFontName('Arial');
        $phpWord->setDefaultFontSize(10);

        $section = $phpWord->addSection();
        $section->addText('Offer letter placeholders', ['bold' => true, 'size' => 18]);
        $section->addText(Branding::tenantName().' · '.MetricPeriod::now()->format('d M Y'), ['color' => '6B7280']);

        foreach ($this->rules() as $rule) {
            $section->addListItem($rule);
        }

        foreach ($this->kinds() as $kind) {
            $section->addTextBreak();
            $section->addText($kind['title'].': '.Str::lcfirst($kind['summary']), ['bold' => true, 'size' => 14]);

            foreach ($kind['rules'] as $rule) {
                $section->addListItem($rule);
            }

            foreach ($kind['groups'] as $group) {
                if ($kind['key'] === self::WORDS) {
                    $section->addText($group['title'], ['bold' => true, 'size' => 11], ['spaceBefore' => 160, 'keepNext' => true]);
                }

                if ($group['note'] !== null) {
                    $section->addText($group['note'], ['size' => 9, 'color' => '6B7280'], ['keepNext' => true]);
                }

                $table = $section->addTable(['borderSize' => 6, 'borderColor' => 'D1D5DB', 'cellMargin' => 70]);
                $table->addRow(null, ['tblHeader' => true]);

                foreach (['Placeholder' => 3000, 'Fills in' => 3000, 'Example' => 3000] as $title => $width) {
                    $table->addCell($width, ['bgColor' => 'F3F4F6'])->addText($title, ['bold' => true]);
                }

                foreach ($group['placeholders'] as $placeholder) {
                    $table->addRow(null, ['cantSplit' => true]);
                    $table->addCell(3000)->addText($placeholder['syntax'], ['name' => 'Courier New']);
                    $cell = $table->addCell(3000);
                    $cell->addText($placeholder['label']);

                    if ($placeholder['note'] !== null) {
                        $cell->addText($placeholder['note'], ['size' => 9, 'color' => '6B7280']);
                    }

                    $table->addCell(3000)->addText($placeholder['example']);
                }
            }
        }

        return $phpWord;
    }

    /**
     * What each placeholder could look like, in the client's own currency and date format.
     *
     * @return array<string, string>
     */
    private function examples(): array
    {
        $today = MetricPeriod::now();
        $money = fn (float $amount): string => ClientCurrency::format($amount);

        return [
            'candidate_name' => 'Asha Verma',
            'candidate_email' => 'asha.verma@example.com',
            'candidate_mobile' => '9876543210',
            'candidate_address' => '12 MG Road, Pune 411001',
            'designation' => 'Sales Executive',
            'department' => 'Sales',
            'employment_type' => 'Permanent',
            'location' => 'Head Office',
            'work_location' => 'Head Office, Pune',
            'reporting_manager' => 'Anita Rao, Sales Head',
            'recruiter_name' => 'Rahul Mehta',
            'offer_code' => 'OFF-2026-0042',
            'offer_date' => $today->format('d M Y'),
            'offer_valid_until' => $today->addDays(7)->format('d M Y'),
            'expected_joining_date' => $today->addDays(30)->format('d M Y'),
            'today' => $today->format('d M Y'),
            'offered_ctc' => $money(1200000),
            'offered_ctc_in_words' => ClientCurrency::inWords(1200000),
            'ctc_per_month' => $money(100000),
            'fixed_salary' => $money(1080000),
            'variable_salary' => $money(120000),
            'joining_bonus' => $money(50000),
            'gross_per_month' => $money(85000),
            'take_home_per_month' => $money(76200),
            'pay_basis' => 'Fixed pay',
            'work_arrangement' => 'Office-based',
            'working_days' => 'Monday to Friday',
            'working_hours' => '9:30 AM to 6:30 PM',
            'probation_period' => '6 months',
            'probation_notice_period' => '15 days',
            'notice_period' => '60 days',
            'reporting_time' => '10:00 AM',
            'reporting_place' => 'Reception, 3rd floor',
            'signatory_name' => 'Meera Iyer',
            'signatory_designation' => 'Head of HR',
            OfferLetterRenderer::ACCEPTANCE_DATE => $today->addDays(2)->format('d M Y'),
            'consultant_category' => 'Lead Partner',
            'category_description' => 'Individual lead partner',
            'assigned_target' => '25',
            'target_unit' => 'qualified leads',
            'target_period' => 'month',
            'payment_timeline' => '30 days',
            'engagement_notice_period' => '15 days',
            'company_name' => Branding::tenantLegalName(),
            OfferLetterRenderer::SALARY_BREAKUP => 'A table: component, per month, per year',
            OfferLetterRenderer::ANNEXURE => 'Annexure A on a page of its own',
            OfferLetterRenderer::CONSULTANT_CATEGORIES => 'A table: category, target, qualifying basis',
            OfferLetterRenderer::SIGNATURES => 'Both sides\' places to sign',
            OfferLetterRenderer::LOGO => 'Your logo',
            OfferLetterRenderer::CANDIDATE_SIGNATURE => 'The candidate\'s drawn signature',
        ];
    }
}
