<?php

use App\Enums\EmploymentType;
use App\Enums\OfferStatus;
use App\Filament\Resources\OfferLetterTemplates\Pages\CreateOfferLetterTemplate;
use App\Filament\Resources\OfferLetterTemplates\Pages\ListOfferLetterTemplates;
use App\Models\CandidateApplication;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Location;
use App\Models\Offer;
use App\Models\OfferLetterTemplate;
use App\Models\SalaryStructure;
use App\Models\User;
use App\Services\OfferLetterRenderer;
use App\Services\Salary\OfferSalary;
use App\Services\WordToPdfConverter;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;

beforeEach(function (): void {
    Storage::fake('local');
    $this->seed(RolePermissionSeeder::class);

    $this->sales = Department::factory()->create();
    $this->mumbai = Location::factory()->create(['state' => 'Maharashtra', 'country' => 'India']);
    $this->application = CandidateApplication::factory()->create();
    $this->application->requisition->forceFill(['department_id' => $this->sales->id, 'employment_type' => EmploymentType::Permanent])->saveQuietly();
    $this->default = OfferLetterTemplate::factory()->default()->create();
    $this->letters = app(OfferLetterRenderer::class);
});

/**
 * @param  array<string, mixed>  $with
 */
function offerForLetter(array $with = []): Offer
{
    $offer = Offer::factory()->create(['candidate_application_id' => test()->application->id, 'location_id' => test()->mumbai->id, 'status' => OfferStatus::Initiated, 'offered_ctc' => 600000, ...$with]);

    return $offer->load('candidateApplication.requisition');
}

function offerWithBreakup(array $with = []): Offer
{
    SalaryStructure::factory()->default()->create();
    $offer = offerForLetter($with);
    $offer->forceFill(['salary_breakup' => app(OfferSalary::class)->workOut($offer->only(OfferSalary::DEPENDS_ON), $offer->candidateApplication)->toArray()])->save();

    return $offer;
}

/**
 * A Word template on the local disk whose letter has these paragraphs.
 */
function wordTemplateOf(string ...$paragraphs): OfferLetterTemplate
{
    $word = new PhpWord;
    $section = $word->addSection();
    array_map(fn (string $text) => $section->addText($text), $paragraphs);
    $template = OfferLetterTemplate::factory()->word()->create();
    IOFactory::createWriter($word, 'Word2007')->save($template->absoluteFilePath());

    return $template;
}

function wordTextOf(string $path): string
{
    $zip = new ZipArchive;
    $zip->open($path);
    $xml = (string) $zip->getFromName('word/document.xml');
    $zip->close();
    unlink($path);

    expect(simplexml_load_string($xml))->not->toBeFalse();

    return html_entity_decode(strip_tags(str_replace('</w:p>', "\n", $xml)), ENT_QUOTES | ENT_XML1);
}

test('an offer gets the letter made for its position', function (): void {
    $forSales = OfferLetterTemplate::factory()->create(['applies_to' => ['department_ids' => [$this->sales->id]]]);
    OfferLetterTemplate::factory()->create(['applies_to' => ['employment_types' => ['internship']]]);

    expect($this->letters->templateFor(offerForLetter())->id)->toBe($forSales->id);
});

test('an offer whose position has no letter of its own gets the default one', function (): void {
    OfferLetterTemplate::factory()->create(['applies_to' => ['department_ids' => [Department::factory()->create()->id]]]);

    expect($this->letters->templateFor(offerForLetter())->id)->toBe($this->default->id);
});

test('of two letters that fit, the more exact one goes out', function (): void {
    OfferLetterTemplate::factory()->create(['applies_to' => ['department_ids' => [$this->sales->id]]]);
    $exact = OfferLetterTemplate::factory()->create(['applies_to' => ['department_ids' => [$this->sales->id], 'location_ids' => [$this->mumbai->id]]]);

    expect($this->letters->templateFor(offerForLetter())->id)->toBe($exact->id);
});

test('a letter fits only when everything chosen on it fits', function (): void {
    OfferLetterTemplate::factory()->create(['applies_to' => ['department_ids' => [$this->sales->id], 'employment_types' => ['internship']]]);

    expect($this->letters->templateFor(offerForLetter())->id)->toBe($this->default->id);
});

test('a letter that is switched off is never sent', function (): void {
    OfferLetterTemplate::factory()->create(['applies_to' => ['department_ids' => [$this->sales->id]], 'is_active' => false]);

    expect($this->letters->templateFor(offerForLetter())->id)->toBe($this->default->id);
});

test('the letter chosen for one person comes before the one for the position', function (): void {
    OfferLetterTemplate::factory()->create(['applies_to' => ['department_ids' => [$this->sales->id]]]);
    $chosen = OfferLetterTemplate::factory()->create();

    expect($this->letters->templateFor(offerForLetter(['offer_letter_template_id' => $chosen->id]))->id)->toBe($chosen->id);
});

test('an administrator says on the letter who gets it', function (): void {
    $this->actingAs(User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('chro'));

    Livewire::test(CreateOfferLetterTemplate::class)
        ->fillForm(['name' => 'Internship letter', 'format' => 'rich_text', 'body' => '<p>Welcome</p>', 'applies_to' => ['employment_types' => ['internship']], 'attach_breakup' => false])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(OfferLetterTemplate::query()->where('name', 'Internship letter')->sole())
        ->applies_to->toBe(['employment_types' => ['internship']])
        ->attach_breakup->toBeFalse();

    Livewire::test(ListOfferLetterTemplates::class)->assertSee(EmploymentType::from('internship')->label());
});

test('the breakup follows the letter as an annexure, unless its template says no', function (bool $attach): void {
    $this->default->update(['attach_breakup' => $attach]);
    $letter = strip_tags((string) $this->letters->renderBody(offerWithBreakup()));

    $attach
        ? expect($letter)->toContain('Salary breakup', 'House rent allowance', 'Take-home')
        : expect($letter)->not->toContain('House rent allowance');
})->with(['with it' => true, 'without it' => false]);

test('the letter shows the income tax only when the structure says so', function (bool $shown): void {
    $offer = offerWithBreakup(['offered_ctc' => 2400000]);
    $structure = SalaryStructure::query()->sole();
    $structure->update(['statutory' => [...$structure->statutory, 'income_tax' => ['in_letter' => $shown]]]);
    $offer->forceFill(['salary_breakup' => app(OfferSalary::class)->workOut($offer->only(OfferSalary::DEPENDS_ON), $offer->candidateApplication)->toArray()])->save();
    $letter = strip_tags((string) $this->letters->renderBody($offer));

    $shown
        ? expect($letter)->toContain('Income tax, estimate', 'Take-home after income tax, estimate', 'depends on the months worked and on what you declare')
        : expect($letter)->toContain('is not shown here')->not->toContain('Income tax, estimate');
})->with(['shown' => true, 'not shown' => false]);

test('the breakup stands where the letter has its tag, and only there', function (): void {
    $this->default->update(['body' => '<p>Your pay:</p><p><span data-type="mergeTag" data-id="salary_breakup"></span></p><p>Yours sincerely</p>']);
    $letter = strip_tags((string) $this->letters->renderBody(offerWithBreakup()));

    expect(substr_count($letter, 'House rent allowance'))->toBe(1)
        ->and(strpos($letter, 'House rent allowance'))->toBeLessThan(strpos($letter, 'Yours sincerely'));
});

test('an offer without a breakup leaves no trace of the tag', function (): void {
    $this->default->update(['body' => '<p>Your pay:</p><p><span data-type="mergeTag" data-id="salary_breakup"></span></p>']);

    expect(trim(strip_tags((string) $this->letters->renderBody(offerForLetter()))))->toBe('Your pay:');
});

test('a Word letter has the breakup where its placeholder stands', function (): void {
    $template = wordTemplateOf('Dear ${candidate_name}', '${salary_breakup}', 'Yours sincerely');
    $letter = wordTextOf($this->letters->fillWordTemplate($template, offerWithBreakup()));

    expect(substr_count($letter, 'House rent allowance'))->toBe(1)
        ->and(strpos($letter, 'House rent allowance'))->toBeLessThan(strpos($letter, 'Yours sincerely'))
        ->and($letter)->not->toContain('${');
});

test('a Word letter without the placeholder has the breakup on a page at the end', function (): void {
    $template = wordTemplateOf('Dear ${candidate_name}', 'Yours sincerely');
    $letter = wordTextOf($this->letters->fillWordTemplate($template, offerWithBreakup()));

    expect(strpos($letter, 'Annexure A: Salary breakup'))->toBeGreaterThan(strpos($letter, 'Yours sincerely'));
});

test('what is meant for the company stays out of the candidate\'s letter', function (): void {
    $offer = offerWithBreakup(['salary_options' => ['given' => ['pf' => false]]]);
    $letter = strip_tags((string) $this->letters->renderBody($offer));

    expect($offer->breakup()->warnings)->not->toBeEmpty()
        ->and($letter)->not->toContain('is left out');
});

test('the built-in letter carries the breakup too', function (): void {
    $this->default->update(['is_active' => false, 'is_default' => false]);
    $offer = offerWithBreakup();

    expect($this->letters->sourceFor($offer))->toBe('built_in')
        ->and($this->letters->attachedBreakup($offer))->not->toBeNull()
        ->and($this->letters->pdf($offer))->toStartWith('%PDF');
});

test('the rupee sign in a PDF letter is printed with a font that has it', function (string $letter): void {
    $pdf = match ($letter) {
        'written in the panel' => $this->letters->pdf(offerWithBreakup()),
        'built in' => $this->letters->pdf(tap(offerWithBreakup(), fn (): bool => $this->default->update(['is_active' => false, 'is_default' => false]))),
        'Word, without LibreOffice' => (function (): string {
            $path = $this->letters->fillWordTemplate(wordTemplateOf('Your CTC is ${offered_ctc}'), offerWithBreakup());

            return tap(app(WordToPdfConverter::class)->convertWithPhpWord($path), fn (): bool => unlink($path));
        })(),
    };

    expect($pdf)->toStartWith('%PDF')->toContain('DejaVuSans');
})->with(['written in the panel', 'built in', 'Word, without LibreOffice']);
