<?php

use App\Enums\EmploymentType;
use App\Enums\OfferLetterDesign;
use App\Enums\OfferLetterType;
use App\Enums\OfferStatus;
use App\Enums\TemplateLibraryCategory;
use App\Filament\Resources\OfferLetterTemplates\Pages\EditOfferLetterTemplate;
use App\Filament\Resources\Offers\Pages\CreateOffer;
use App\Filament\Resources\Offers\Pages\EditOffer;
use App\Filament\Resources\Offers\Pages\ListOffers;
use App\Models\AuditLog;
use App\Models\CandidateApplication;
use App\Models\CandidateInformationSheet;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\Location;
use App\Models\Offer;
use App\Models\OfferLetterTemplate;
use App\Models\SalaryStructure;
use App\Models\Shift;
use App\Models\SigningAuthority;
use App\Models\User;
use App\Services\ClientCurrency;
use App\Services\OfferLetterDetails;
use App\Services\OfferLetterRenderer;
use App\Services\OfferService;
use App\Services\Salary\OfferSalary;
use App\Services\Salary\SalaryAnnexure;
use App\Services\Salary\SalaryBreakup;
use App\Services\TemplateLibrary\TemplateLibraryService;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;

use function Pest\Laravel\actingAs;

/*
 * The full employment offer letter (owner, 2026-12-21): a ready-made letter that names everything, Annexure A with every
 * part of the CTC, and no letter that goes out while something it names is still blank.
 */

beforeEach(function (): void {
    Storage::fake('local');
    $this->seed(RolePermissionSeeder::class);

    $this->user = User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('chro');
    actingAs($this->user);

    $this->pune = Location::factory()->create(['name' => 'Baner Office', 'city' => 'Pune', 'state' => 'Maharashtra', 'country' => 'India']);
    $this->manager = Employee::factory()->create(['first_name' => 'Anita', 'last_name' => 'Rao', 'designation_id' => Designation::factory()->create(['name' => 'Sales Head'])->id]);
    $this->application = CandidateApplication::factory()->create();
    $this->application->requisition->forceFill([
        'department_id' => Department::factory()->create(['name' => 'Direct Sales'])->id,
        'location_id' => $this->pune->id,
        'employment_type' => EmploymentType::Permanent,
        'reporting_manager_id' => $this->manager->id,
        'shift_id' => Shift::factory()->create(['start_time' => '09:30', 'end_time' => '18:30'])->id,
    ])->saveQuietly();

    $this->meera = SigningAuthority::factory()->signed()->create(['name' => 'Meera Joshi', 'designation' => 'Head of HR']);

    $this->offers = app(OfferService::class);
    $this->letters = app(OfferLetterRenderer::class);
    $this->details = app(OfferLetterDetails::class);
});

/** What the administrator fills in once, on the letter. */
const USUAL_LETTER_DETAILS = [
    'work_arrangement' => 'Office-based',
    'working_days' => 'Monday to Saturday',
    'probation_period' => 6,
    'probation_notice_period' => 15,
    'notice_period' => 30,
    'reporting_time' => '10:00 AM',
];

/**
 * @param  array<string, int|string|null>  $with
 * @return array<string, int|string|null> the usual details, signed by Meera
 */
function usualDetails(array $with = []): array
{
    return [...USUAL_LETTER_DETAILS, 'signatory_1' => test()->meera->id, ...$with];
}

/**
 * The ready-made letter as the Template Library adds it, with the usual details unless others are given.
 *
 * @param  array<string, int|string|null>|null  $usual
 */
function fullLetter(?array $usual = []): OfferLetterTemplate
{
    app(TemplateLibraryService::class)->add(test()->user, TemplateLibraryCategory::OfferLetters, 'full_employment');

    return tap(OfferLetterTemplate::query()->where('name', 'Full Employment Offer Letter')->sole(), fn (OfferLetterTemplate $letter) => $letter->update(['letter_details' => $usual === null ? null : usualDetails($usual)]));
}

/**
 * @param  array<string, mixed>  $with
 */
function offerWithFullLetter(array $with = []): Offer
{
    SalaryStructure::query()->where('is_default', true)->exists() || SalaryStructure::factory()->default()->create();
    $offer = Offer::factory()->create([
        'candidate_application_id' => test()->application->id,
        'location_id' => test()->pune->id,
        'status' => OfferStatus::Initiated,
        'offered_ctc' => 600000,
        'letter_details' => ['candidate_address' => '12 Park Road, Kothrud, Pune 411038'],
        ...$with,
    ]);
    $offer->forceFill(['salary_breakup' => app(OfferSalary::class)->workOut($offer->only(OfferSalary::DEPENDS_ON), $offer->candidateApplication)->toArray()])->save();

    return $offer->fresh();
}

function letterWords(string $html): string
{
    return html_entity_decode((string) preg_replace('/\s+/u', ' ', strip_tags(str_replace('<', ' <', $html))), ENT_QUOTES);
}

/**
 * @return array{monthly: string, yearly: string, remark: string}|null
 */
function annexureRow(Offer $offer, string $label): ?array
{
    return array_find(SalaryAnnexure::of($offer)->rows, fn (array $row): bool => str_starts_with($row['label'], $label));
}

/**
 * A Word letter on the local disk with these paragraphs.
 */
function wordLetterOf(string ...$paragraphs): OfferLetterTemplate
{
    $word = new PhpWord;
    $section = $word->addSection();
    array_map(fn (string $text) => $section->addText($text), $paragraphs);
    $template = OfferLetterTemplate::factory()->word()->create();
    IOFactory::createWriter($word, 'Word2007')->save($template->absoluteFilePath());

    return $template;
}

describe('the ready-made letter', function (): void {
    test('says everything, filled in from the offer, with nothing left blank', function (): void {
        $offer = offerWithFullLetter(['offer_letter_template_id' => fullLetter()->id, 'joining_bonus' => 25000]);
        $letter = letterWords((string) $this->letters->renderBody($offer));

        expect($this->details->missing($offer))->toBe([])
            ->and($letter)->toContain('1. Position and Employment Details', '12. Offer Validity and Acceptance')
            ->toContain('Candidate address: 12 Park Road, Kothrud, Pune 411038')
            ->toContain('Work location Baner Office, Pune', 'Employment type Permanent', 'Reporting to Anita Rao, Sales Head', 'Work arrangement Office-based')
            ->toContain('Rupees Six Lakh Only')
            ->toContain('probation period will be 6 months from', 'by giving 30 days of written notice', 'the notice period will be 15 days')
            ->toContain('Monday to Saturday', '09:30 AM – 06:30 PM', '10:00 AM')
            ->toContain('Name: Meera Joshi', 'Designation: Head of HR', 'Acceptance by the candidate')
            ->toContain('Annexure A: Salary Structure', 'Basic')
            // Only the lines the candidate fills in by hand.
            ->and(substr_count($letter, OfferLetterDetails::BLANK))->toBe(2)
            ->and($this->letters->pdf($offer))->toStartWith('%PDF');
    });

    test('has the company\'s name on top and the footer below, a plain letter has neither', function (): void {
        $page = fn (OfferLetterDesign $design): string => view('pdf.offer-letter-template', ['offer' => new Offer, 'bodyHtml' => '<p>Welcome</p>', 'letterhead' => $design === OfferLetterDesign::Letterhead, 'footer' => 'Clear and fair | Confidential'])->render();
        $this->tenant->update(['legal_name' => 'Acme Hiring Pvt. Ltd.']);

        expect(fullLetter())->design->toBe(OfferLetterDesign::Letterhead)->footer->toBe('Confidential')
            ->and($page(OfferLetterDesign::Letterhead))->toContain('Acme Hiring Pvt. Ltd.', 'Clear and fair | Confidential')
            ->and($page(OfferLetterDesign::Plain))->not->toContain('Acme Hiring Pvt. Ltd.')->not->toContain('Clear and fair');
    });

    test('promises no probation or notice the company has not decided', function (): void {
        expect(fullLetter(null)->letter_details)->toBeNull();
    });

    test('can be looked at in the library, with the whole salary table', function (): void {
        $preview = letterWords(app(TemplateLibraryService::class)->preview(TemplateLibraryCategory::OfferLetters, 'full_employment')['html']);

        expect($preview)->toContain('Dear [Candidate name]', '[Probation period]', 'Employer provident fund', 'Gratuity provision', 'Total CTC', 'Estimated net take-home', 'Name: [Signed by]')
            ->not->toContain('[[');
    });
});

describe('Annexure A', function (): void {
    test('has every part of the CTC, and its sums are those of the breakup', function (): void {
        $offer = offerWithFullLetter(['variable_salary' => 60000, 'joining_bonus' => 25000]);
        $breakup = $offer->breakup();
        $labels = array_column(SalaryAnnexure::of($offer)->rows, 'label');
        $typed = fn (float $amount): string => ClientCurrency::typed($amount);

        expect($labels)->toContain('Basic', 'Employer provident fund', 'Gratuity provision', 'Variable pay', 'Joining bonus', 'Employee provident fund', 'Professional tax', 'TDS / income tax')
            ->and(annexureRow($offer, 'Gross earnings (A)'))->monthly->toBe($typed($breakup->gross()['monthly']))->yearly->toBe($typed($breakup->gross()['yearly']))
            ->and(annexureRow($offer, 'Total CTC'))->monthly->toBe('50,000')->yearly->toBe('6,00,000')
            ->and(annexureRow($offer, 'Total employee deductions (B)'))->monthly->toBe($typed($breakup->deductions()['monthly']))
            ->and(annexureRow($offer, 'Estimated net take-home'))->monthly->toBe($typed($breakup->takeHome()['monthly']))->yearly->toBe($typed($breakup->takeHome()['yearly']))
            ->and(annexureRow($offer, 'Variable pay'))->monthly->toBe('5,000')->yearly->toBe('60,000')
            ->and(annexureRow($offer, 'Joining bonus'))->monthly->toBe('—')->yearly->toBe('25,000');
    });

    test('says "Nil" for what does not apply to the person', function (): void {
        $offer = offerWithFullLetter(['salary_options' => ['given' => ['pf' => false, 'gratuity' => false]]]);

        foreach (['Employer provident fund', 'Gratuity provision', 'Variable pay', 'Joining bonus', 'Employee provident fund'] as $label) {
            expect(annexureRow($offer, $label))->monthly->toBe('Nil')->yearly->toBe('Nil');
        }

        expect(letterWords(view('pdf.partials.letter-annexure', ['annexure' => SalaryAnnexure::of($offer)])->render()))->not->toContain('is left out');
    });

    test('does not call a professional tax nil that could not be worked out', function (?string $state, array $warnings, string $says): void {
        $offer = offerWithFullLetter();
        $kept = $offer->breakup()->toArray();
        $offer->forceFill(['salary_breakup' => [...$kept, 'state' => $state, 'warnings' => $warnings, 'rows' => array_values(array_filter($kept['rows'], fn (array $row): bool => $row['key'] !== 'pt'))]])->save();

        expect(annexureRow($offer, 'Professional tax'))->monthly->toBe($says);
    })->with([
        'the state is not known' => [null, [], '—'],
        'the state\'s rates are not on record' => ['MH', ['Maharashtra levies professional tax, but its rates are not on record. An administrator can add them under Statutory Rules.'], '—'],
        'the state has none' => ['HR', [], 'Nil'],
    ]);

    test('counts the income tax only when the structure shows it to the candidate', function (bool $shown): void {
        $offer = offerWithFullLetter(['offered_ctc' => 2400000]);
        $structure = SalaryStructure::query()->where('is_default', true)->sole();
        $structure->update(['statutory' => [...$structure->statutory, 'income_tax' => ['in_letter' => $shown]]]);
        $offer->forceFill(['salary_breakup' => app(OfferSalary::class)->workOut($offer->only(OfferSalary::DEPENDS_ON), $offer->candidateApplication)->toArray()])->save();
        $breakup = $offer->breakup();
        $tax = $shown ? $breakup->incomeTax()['yearly'] : 0;

        expect(annexureRow($offer, 'TDS / income tax')['yearly'])->toBe($shown ? ClientCurrency::typed($tax) : '—')
            ->and(annexureRow($offer, 'Total employee deductions (B)')['yearly'])->toBe(ClientCurrency::typed($breakup->deductions()['yearly'] + $tax))
            ->and(annexureRow($offer, 'Estimated net take-home')['yearly'])->toBe(ClientCurrency::typed($breakup->takeHome()['yearly'] - $tax));
    })->with(['shown' => true, 'not shown' => false]);

    test('names a share paid over the CTC once, below the CTC', function (): void {
        $offer = offerWithFullLetter();
        $kept = $offer->breakup()->toArray();
        $rows = array_values(array_filter($kept['rows'], fn (array $row): bool => $row['key'] !== 'gratuity'));
        $offer->forceFill(['salary_breakup' => [...$kept, 'rows' => [...$rows, ['group' => SalaryBreakup::OVER_CTC, 'key' => 'gratuity', 'label' => 'Gratuity', 'monthly' => 1000.0, 'yearly' => 12000.0, 'note' => null]]]])->save();
        $labels = array_column(SalaryAnnexure::of($offer)->rows, 'label');

        expect(array_keys($labels, 'Gratuity provision', true))->toHaveCount(1)
            ->and(array_search('Gratuity provision', $labels, true))->toBeGreaterThan(array_search('Over and above the CTC', $labels, true));
    });

    test('counts what is paid on top of the CTC in the pay, and says that the CTC is less by it', function (): void {
        $offer = offerWithFullLetter();
        $kept = $offer->breakup()->toArray();
        $offer->forceFill(['salary_breakup' => [...$kept, 'rows' => [...$kept['rows'], ['group' => SalaryBreakup::EARNING, 'key' => 'shift', 'label' => 'Shift allowance', 'monthly' => 2500.0, 'yearly' => 30000.0, 'note' => 'Paid on top of the CTC', 'over_ctc' => true]]]])->save();

        expect(annexureRow($offer, 'Shift allowance'))->monthly->toBe('2,500')->remark->toBe('Paid on top of the CTC')
            ->and(annexureRow($offer, 'Gross earnings (A)')['monthly'])->toBe(ClientCurrency::typed($offer->breakup()->gross()['monthly']))
            ->and(annexureRow($offer, 'Total CTC (A + employer contributions, less what is paid on top of the CTC)'))->monthly->toBe('50,000')->yearly->toBe('6,00,000')
            ->and(annexureRow(offerWithFullLetter(['candidate_application_id' => CandidateApplication::factory()->create()->id]), 'Total CTC')['label'])->toBe('Total CTC (A + employer contributions)');
    });

    test('takes the place of the short salary table', function (): void {
        $letter = letterWords((string) $this->letters->renderBody(offerWithFullLetter(['offer_letter_template_id' => fullLetter()->id])));

        expect(substr_count($letter, 'Annexure A: Salary Structure '))->toBeGreaterThan(0)
            ->and($letter)->not->toContain('Annexure A: Salary breakup');
    });

    test('shows the pay of an offer without a breakup', function (): void {
        $offer = Offer::factory()->create(['offered_ctc' => 600000, 'variable_salary' => 120000, 'joining_bonus' => null]);

        expect(annexureRow($offer, 'Fixed pay'))->monthly->toBe('40,000')->yearly->toBe('4,80,000')
            ->and(annexureRow($offer, 'Variable pay'))->yearly->toBe('1,20,000')
            ->and(annexureRow($offer, 'Total CTC'))->monthly->toBe('50,000')
            ->and(annexureRow($offer, 'Joining bonus'))->yearly->toBe('Nil');
    });
});

describe('what the letter names', function (): void {
    test('an offer is not released while its letter has blanks', function (): void {
        $letter = fullLetter(['notice_period' => '', 'signatory_1' => '']);
        $offer = offerWithFullLetter(['offer_letter_template_id' => $letter->id, 'letter_details' => null]);
        $release = fn (): Offer => $this->offers->moveTo($offer->fresh(), OfferStatus::Released, $this->user->employee);

        expect($release)->toThrow(DomainException::class, 'still has blanks: Candidate address, Notice after confirmation and Signed by.')
            ->and($offer->fresh()->status)->toBe(OfferStatus::Initiated);

        $letter->update(['letter_details' => usualDetails()]);
        $this->offers->updateTerms($offer->fresh(), ['letter_details' => ['candidate_address' => '12 Park Road, Pune']], $this->user);

        expect($release()->status)->toBe(OfferStatus::Released);
    });

    test('a letter that names none of it is released as before', function (): void {
        $offer = offerWithFullLetter(['offer_letter_template_id' => OfferLetterTemplate::factory()->create()->id, 'letter_details' => null]);

        expect($this->offers->moveTo($offer, OfferStatus::Released, $this->user->employee)->status)->toBe(OfferStatus::Released);
    });

    test('what is typed for the person comes before the usual value', function (): void {
        $offer = offerWithFullLetter(['offer_letter_template_id' => fullLetter()->id]);
        $this->offers->updateTerms($offer, ['letter_details' => ['candidate_address' => '4 Lake View', 'notice_period' => '60', 'probation_period' => '1', 'reporting_manager' => 'Vikram Shah', 'unknown' => 'x', 'working_days' => '  ']], $this->user);

        expect($offer->fresh()->letter_details)->toEqual(['candidate_address' => '4 Lake View', 'reporting_manager' => 'Vikram Shah', 'probation_period' => 1, 'notice_period' => 60])
            ->and(letterWords((string) $this->letters->renderBody($offer->fresh())))
            ->toContain('by giving 60 days of', 'will be 1 month from', 'Reporting to Vikram Shah', 'Monday to Saturday')
            ->and($this->letters->mergeTagValues($offer->fresh())['work_arrangement'])->toBe('Office-based');
    });

    test('the address comes from the candidate\'s own form, which the offer form shows to be checked', function (): void {
        $sheet = CandidateInformationSheet::factory()->received()->create(['candidate_id' => $this->application->candidate_id]);
        $line = $sheet->details()['address']['present']['line'];
        $offer = offerWithFullLetter(['offer_letter_template_id' => fullLetter()->id, 'letter_details' => null]);

        expect($this->details->missing($offer))->toBe([])
            ->and($this->letters->mergeTagValues($offer)['candidate_address'])->toContain($line);

        Livewire::test(EditOffer::class, ['record' => $offer->id])
            ->assertFormFieldVisible('letter_details.candidate_address')
            ->assertSee('From the information form: ')
            ->assertSee($line);
    });

    test('own wording for one offer is checked too', function (): void {
        $offer = offerWithFullLetter(['letter_details' => null, 'offer_letter_body' => '<p>Your notice is <span data-type="mergeTag" data-id="notice_period"></span>.</p>']);

        expect($this->details->missing($offer))->toBe(['Notice after confirmation']);
    });

    test('a Word letter is filled and checked the same way', function (): void {
        $letter = wordLetterOf('Probation: ${probation_period}', '${signatures}', '${salary_annexure}', 'Yours sincerely');
        $offer = offerWithFullLetter(['offer_letter_template_id' => $letter->id]);

        expect($this->letters->unknownPlaceholdersIn($letter->absoluteFilePath()))->toBe([])
            ->and($this->details->missing($offer))->toBe(['Probation period', 'Signed by']);

        $letter->update(['letter_details' => usualDetails()]);
        $path = $this->letters->fillWordTemplate($letter->fresh(), $offer->fresh());
        $file = new ZipArchive;
        $file->open($path);
        $xml = (string) $file->getFromName('word/document.xml');
        $file->close();
        unlink($path);

        expect(simplexml_load_string($xml))->not->toBeFalse()
            ->and(letterWords($xml))->toContain('Probation: 6 months', 'Name: Meera Joshi', 'Annexure A: Salary Structure', 'Employer provident fund', 'Yours sincerely')
            ->not->toContain('${')->not->toContain('Annexure A: Salary breakup');
    });

    test('a placeholder that Word cut into pieces still counts', function (): void {
        $letter = wordLetterOf('Notice: NOTICE');
        $file = new ZipArchive;
        $file->open($letter->absoluteFilePath());
        $file->addFromString('word/document.xml', str_replace('NOTICE', '${notice</w:t></w:r><w:r><w:t>_period}', (string) $file->getFromName('word/document.xml')));
        $file->close();

        expect($this->details->usedBy($letter))->toBe(['notice_period']);
    });

    test('a revision changes them, and has no blanks either', function (): void {
        $letter = fullLetter();
        $offer = $this->offers->moveTo(offerWithFullLetter(['offer_letter_template_id' => $letter->id]), OfferStatus::Released, $this->user->employee);

        expect(fn () => $this->offers->requestRevision($offer, ['letter_details' => null], 'Shorter notice', $this->user))
            ->toThrow(DomainException::class, 'still has blanks: Candidate address.');

        $revision = $this->offers->requestRevision($offer, ['letter_details' => [...$offer->letter_details, 'notice_period' => 45]], 'Longer notice', $this->user);
        expect($offer->fresh()->letter_details)->not->toHaveKey('notice_period');

        // The letter's usual values can change while the revision waits.
        $letter->update(['letter_details' => usualDetails(['working_days' => null])]);
        expect(fn () => $this->offers->releaseRevision($revision, $this->user))->toThrow(DomainException::class, 'still has blanks: Working days.');

        $letter->update(['letter_details' => usualDetails()]);
        $this->offers->releaseRevision($revision, $this->user);

        expect($offer->fresh()->letter_details)->toMatchArray(['notice_period' => 45])
            ->and($offer->revisions()->where('revision', 1)->sole()->letter_details)->not->toHaveKey('notice_period');
    });

    test('the audit log says they changed, never what they are', function (): void {
        $offer = offerWithFullLetter();
        $this->offers->updateTerms($offer, ['letter_details' => ['candidate_address' => '99 Secret Street']], $this->user);

        expect(AuditLog::query()->where('auditable_type', $offer->getMorphClass())->where('auditable_id', $offer->id)->get()->toJson())
            ->toContain('letter_details')
            ->not->toContain('Secret Street')
            ->not->toContain('12 Park Road');
    });
});

describe('the forms', function (): void {
    test('an offer asks only for what its letter names, and insists on what nobody has filled in', function (): void {
        SalaryStructure::factory()->default()->create();
        $application = CandidateApplication::factory()->create(['current_stage' => 'selected']);
        $letter = fullLetter(['signatory_1' => null]);
        $plain = OfferLetterTemplate::factory()->create();

        $form = Livewire::test(CreateOffer::class)
            ->fillForm([
                'candidate_application_id' => $application->id,
                'designation_id' => $application->requisition->designation_id,
                'location_id' => $this->pune->id,
                'offered_ctc' => 600000,
                'offer_date' => now()->toDateString(),
                'offer_expiry' => now()->addDays(7)->toDateString(),
                'expected_joining_date' => now()->addDays(20)->toDateString(),
                'offer_letter_template_id' => $plain->id,
                'reporting_manager_id' => $this->manager->id,
                'details_checked' => true,
            ])
            ->assertFormFieldHidden('letter_details.signatory_1')
            ->set('data.offer_letter_template_id', $letter->id)
            ->assertFormFieldVisible('letter_details.signatory_1')
            ->assertFormFieldVisible('letter_details.notice_period')
            ->call('create')
            ->assertHasFormErrors(['letter_details.candidate_address' => 'required', 'letter_details.signatory_1' => 'required'])
            ->assertHasNoFormErrors(['letter_details.reporting_manager', 'letter_details.notice_period', 'letter_details.working_days', 'letter_details.reporting_place']);

        $form->fillForm(['letter_details' => ['candidate_address' => '4 Lake View, Pune', 'reporting_manager' => 'Vikram Shah', 'signatory_1' => $this->meera->id, 'notice_period' => 90]])
            ->call('create')
            ->assertHasNoFormErrors();

        expect($application->offers()->sole()->letter_details)->toEqual(['candidate_address' => '4 Lake View, Pune', 'reporting_manager' => 'Vikram Shah', 'notice_period' => 90, 'signatory_1' => $this->meera->id]);
    });

    test('a released offer still saves its remarks when its letter names more by now', function (): void {
        $offer = offerWithFullLetter(['offer_letter_template_id' => fullLetter(null)->id, 'letter_details' => null, 'designation_id' => $this->application->requisition->designation_id]);
        Offer::query()->whereKey($offer->id)->update(['status' => OfferStatus::Released]);

        Livewire::test(EditOffer::class, ['record' => $offer->id])
            ->fillForm(['remarks' => 'Called on Monday'])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($offer->fresh())->remarks->toBe('Called on Monday')->letter_details->toBeNull();
    });

    test('the release dialog says what is still blank', function (): void {
        $offer = offerWithFullLetter(['offer_letter_template_id' => fullLetter()->id, 'letter_details' => null]);

        Livewire::test(ListOffers::class)
            ->mountAction(TestAction::make('releaseOffer')->table($offer))
            ->assertMountedActionModalSee('Still blank in the letter')
            ->assertMountedActionModalSee('Candidate address');
    });

    test('the revision dialog asks for them again, with what was typed before', function (): void {
        $offer = $this->offers->moveTo(offerWithFullLetter(['offer_letter_template_id' => fullLetter()->id, 'designation_id' => $this->application->requisition->designation_id]), OfferStatus::Released, $this->user->employee);

        Livewire::test(EditOffer::class, ['record' => $offer->id])
            ->mountAction('requestRevision')
            ->assertMountedActionModalSee('Notice after confirmation')
            ->fillForm(['letter_details' => ['notice_period' => 45], 'reason' => 'Longer notice'])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        expect($offer->revisions()->where('revision', 2)->sole()->letter_details)->toEqual(['candidate_address' => '12 Park Road, Kothrud, Pune 411038', 'notice_period' => 45]);
    });

    test('the administrator fills in the usual details once, on the letter', function (): void {
        $letter = fullLetter(null);

        Livewire::test(EditOfferLetterTemplate::class, ['record' => $letter->id])
            ->assertFormFieldDoesNotExist('letter_details.candidate_address')
            ->fillForm(['footer' => 'Clear and fair | Confidential', 'letter_details' => usualDetails(['probation_period' => 0])])
            ->call('save')
            ->assertHasFormErrors(['letter_details.probation_period'])
            ->fillForm(['letter_details' => ['probation_period' => 3]])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($letter->fresh())->footer->toBe('Clear and fair | Confidential')
            ->design->toBe(OfferLetterDesign::Letterhead)
            ->letter_details->toMatchArray(['probation_period' => 3, 'notice_period' => 30, 'signatory_1' => $this->meera->id])
            // The words are the library's still, after a visit to the editor.
            ->and($this->details->usedBy($letter->fresh()))->toBe(array_values(array_diff(array_keys(OfferLetterDetails::FIELDS), array_slice(OfferLetterDetails::signatures(), 1), array_keys(array_filter(OfferLetterDetails::FIELDS, fn (array $field): bool => ($field['type'] ?? null) === OfferLetterType::Consultant)))))
            ->and(array_diff_key(OfferLetterDetails::FIELDS, OfferLetterRenderer::MERGE_TAGS, array_flip(OfferLetterDetails::signatures())))->toBe([]);
    });
});

test('an amount is written in words in the client\'s own currency', function (array $client, float $amount, string $words): void {
    $this->tenant->update($client);

    expect(ClientCurrency::inWords($amount))->toBe($words);
})->with([
    'rupees' => [[], 421905, 'Rupees Four Lakh Twenty One Thousand Nine Hundred Five Only'],
    'crores' => [[], 12500000, 'Rupees One Crore Twenty Five Lakh Only'],
    'paise' => [[], 600000.5, 'Rupees Six Lakh and Fifty Paise Only'],
    'dollars' => [['country' => 'US', 'currency' => 'USD'], 1200000.25, 'USD One Million Two Hundred Thousand and 25/100 Only'],
]);
