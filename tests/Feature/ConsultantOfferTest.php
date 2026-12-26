<?php

use App\Enums\CandidateStage;
use App\Enums\EmploymentType;
use App\Enums\OfferLetterTemplateFormat;
use App\Enums\OfferLetterType;
use App\Enums\OfferRevisionStatus;
use App\Enums\OfferStatus;
use App\Enums\PayBasis;
use App\Enums\SalaryApprovalStatus;
use App\Filament\Resources\OfferLetterTemplates\Pages\CreateOfferLetterTemplate;
use App\Filament\Resources\Offers\Pages\CreateOffer;
use App\Filament\Resources\SalaryApprovals\Pages\ViewSalaryApproval;
use App\Models\CandidateApplication;
use App\Models\CandidateDocument;
use App\Models\ConsultantCategory;
use App\Models\Employee;
use App\Models\HumiqCatalogue;
use App\Models\Location;
use App\Models\Offer;
use App\Models\OfferLetterTemplate;
use App\Models\SalaryApproval;
use App\Models\SalaryApprovalLevel;
use App\Models\SalaryStructure;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ClientCurrency;
use App\Services\Integrations\Humiq\HumiqCatalogues;
use App\Services\Integrations\Humiq\HumiqConnectionService;
use App\Services\Integrations\Humiq\HumiqHandovers;
use App\Services\Integrations\Humiq\HumiqPayload;
use App\Services\OfferLetterRenderer;
use App\Services\OfferPosition;
use App\Services\OfferService;
use App\Services\Salary\OfferSalary;
use App\Services\Salary\WordSalaryLetter;
use App\Services\SalaryApprovals\SalaryApprovalService;
use App\Services\WordToPdfConverter;
use Database\Factories\HumiqCatalogueFactory;
use Database\Seeders\RolePermissionSeeder;
use Filament\Forms\Components\Select;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use Tests\Feature\Api\HumiqWorld;

use function Pest\Laravel\actingAs;

/*
 * Two kinds of letter (owner, 2026-12-23): an offer of employment, or the engagement of an independent consultant. The
 * recruiter chooses the kind, the letter, the company and the category, and before the offer is made whom the person
 * reports to and what else HumIQ keeps of them. Since 2026-12-24 (owner) a consultant is offered a salary structure as an
 * employee is, with its breakup and the salary approval: theirs pays referral fees less TDS, a fixed pay or a commission.
 */

beforeEach(function (): void {
    salaryDocumentsOnFile();
    Storage::fake('local');
    $this->seed(RolePermissionSeeder::class);

    $this->user = User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('chro');
    actingAs($this->user);

    $this->manager = Employee::factory()->create(['first_name' => 'Anita', 'last_name' => 'Rao', 'employee_code' => 'EMP00077']);
    $this->application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::Selected]);
    // Somebody who has worked before: their salary goes for approval with proof of what they earn now.
    CandidateDocument::factory()->payProof($this->application->candidate)->create();
    $this->application->requisition->forceFill(['reporting_manager_id' => $this->manager->id, 'employment_type' => EmploymentType::Permanent])->saveQuietly();

    $this->category = ConsultantCategory::factory()->create([
        'name' => 'Lead Partner', 'target' => '25', 'target_unit' => 'qualified leads', 'target_period' => 'month',
        'qualifying_basis' => 'Leads passing the first check', 'sort_order' => 1,
    ]);
    $this->letter = OfferLetterTemplate::factory()->consultant()->create(['name' => 'Consultant Engagement Letter']);
    $this->structure = SalaryStructure::factory()->consultant()->create(['name' => 'Consultant fixed pay']);
    $this->approver = User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('chro');
    $this->offers = app(OfferService::class);
});

/**
 * @param  array<string, mixed>  $with
 */
function consultantOffer(array $with = []): Offer
{
    return test()->offers->raise([
        'offer_code' => 'OFR-CONSULT-'.fake()->unique()->numerify('####'),
        'candidate_application_id' => test()->application->id,
        'letter_type' => OfferLetterType::Consultant->value,
        'consultant_category_id' => test()->category->id,
        'offer_letter_template_id' => test()->letter->id,
        'reporting_manager_id' => test()->manager->id,
        'offered_ctc' => 600000,
        'offer_date' => now()->toDateString(),
        'offer_expiry' => now()->addWeek()->toDateString(),
        'expected_joining_date' => now()->addMonth()->toDateString(),
        ...$with,
    ], test()->user->employee);
}

/**
 * The consultant offer the form makes in these tests.
 *
 * @return array<string, mixed>
 */
function consultantOnTheForm(): array
{
    return [
        'candidate_application_id' => test()->application->id,
        'letter_type' => OfferLetterType::Consultant->value,
        'consultant_category_id' => test()->category->id,
        'offered_ctc' => 192000,
        'offer_date' => now()->toDateString(),
        'offer_expiry' => now()->addWeek()->toDateString(),
        'expected_joining_date' => now()->addMonth()->toDateString(),
        'details_checked' => true,
    ];
}

function consultantLetterWords(string $html): string
{
    return (string) preg_replace('/\s+([.,:])/u', '$1', html_entity_decode((string) preg_replace('/\s+/u', ' ', strip_tags(str_replace('<', ' <', $html))), ENT_QUOTES));
}

/**
 * A converter that keeps the words of the Word letter it is given, instead of making a PDF of it.
 */
function wordLetterSeen(): WordToPdfConverter
{
    $converter = new class extends WordToPdfConverter
    {
        public string $documentXml = '';

        public function convert(string $docxPath): string
        {
            $zip = new ZipArchive;
            $zip->open($docxPath);
            $this->documentXml = (string) $zip->getFromName('word/document.xml');
            $zip->close();

            return '%PDF-converted';
        }
    };
    app()->instance(WordToPdfConverter::class, $converter);

    return $converter;
}

/**
 * A consultant's Word letter with these lines, kept as RMS keeps one.
 *
 * @param  array<int, string>  $lines
 * @param  array<string, mixed>  $with
 */
function consultantWordLetter(array $lines, array $with = []): OfferLetterTemplate
{
    $word = new PhpWord;
    $section = $word->addSection();
    foreach ($lines as $line) {
        $section->addText($line);
    }
    $template = OfferLetterTemplate::factory()->word()->create(['letter_type' => OfferLetterType::Consultant, ...$with]);
    IOFactory::createWriter($word, 'Word2007')->save($template->absoluteFilePath());

    return $template;
}

/**
 * HumIQ's lists with two companies, one of them with its own legal name.
 */
function humiqWithTwoCompanies(Tenant $tenant): void
{
    HumiqWorld::build($tenant);
    HumiqWorld::fakeHumiq(HumiqWorld::accepted());
    HumiqCatalogue::factory()->create([
        'integration_connection_id' => HumiqConnectionService::current()->id,
        'lists' => [...HumiqCatalogueFactory::lists(), 'company' => [
            ['code' => 'ACMEH', 'name' => 'Acme Hiring', 'legal_name' => null, 'aliases' => []],
            ['code' => 'FEA', 'name' => 'FynnEdge Advisory', 'legal_name' => 'FynnEdge Advisory Private Limited', 'aliases' => []],
        ]],
    ]);
    app(HumiqCatalogues::class)->forget();
}

describe('the offer form', function (): void {
    test('makes a consultant offer as an employee\'s: a consultant letter, a category, the consultant\'s structure and the salary approval', function (): void {
        SalaryApprovalLevel::factory()->people($this->approver)->create(['name' => 'Finance']);

        Livewire::test(CreateOffer::class)
            ->fillForm([
                'candidate_application_id' => $this->application->id,
                'letter_type' => OfferLetterType::Consultant->value,
                'consultant_category_id' => $this->category->id,
                'offered_ctc' => 600000,
                'offer_date' => now()->toDateString(),
                'offer_expiry' => now()->addWeek()->toDateString(),
                'expected_joining_date' => now()->addMonth()->toDateString(),
                'details_checked' => true,
            ])
            ->assertFormFieldVisible('offered_ctc')
            ->assertFormFieldHidden('employment_type')
            ->assertFormFieldExists('offer_letter_template_id', fn (Select $letter): bool => $letter->getOptions() === [$this->letter->id => 'Consultant Engagement Letter'])
            ->call('create')
            ->assertHasNoFormErrors();

        $offer = Offer::query()->sole();

        // Referral fees of 50,000 a month, less TDS of 10%.
        expect($offer)
            ->letter_type->toBe(OfferLetterType::Consultant)
            ->employment_type->toBe(EmploymentType::Consultant)
            ->consultant_category_id->toBe($this->category->id)
            ->offered_ctc->toEqual(600000)
            ->status->toBe(OfferStatus::Draft)
            ->and($offer->breakup())->structure->toBe('Consultant fixed pay')
            ->and($offer->breakup()->gross()['monthly'])->toEqual(50000)
            ->and($offer->breakup()->takeHome()['monthly'])->toEqual(45000)
            ->and(SalaryApproval::query()->sole()->status)->toBe(SalaryApprovalStatus::Pending);
    });

    test('asks every offer for its category, and for the reporting manager', function (OfferLetterType $type): void {
        $this->application->requisition->forceFill(['reporting_manager_id' => null, 'hiring_manager_id' => null])->saveQuietly();

        Livewire::test(CreateOffer::class)
            ->fillForm([
                'candidate_application_id' => $this->application->id,
                'letter_type' => $type->value,
                'offer_date' => now()->toDateString(),
                'offer_expiry' => now()->addWeek()->toDateString(),
                'expected_joining_date' => now()->addMonth()->toDateString(),
            ])
            ->call('create')
            ->assertHasFormErrors(['consultant_category_id' => 'required', 'reporting_manager_id' => 'required']);

        expect(Offer::query()->count())->toBe(0);
    })->with([OfferLetterType::Employment, OfferLetterType::Consultant]);

    test('lists only employment letters for an employment offer, and drops a consultant letter chosen before', function (): void {
        $sales = OfferLetterTemplate::factory()->create(['name' => 'Sales Offer Letter']);

        Livewire::test(CreateOffer::class)
            ->fillForm(['candidate_application_id' => $this->application->id, 'letter_type' => OfferLetterType::Consultant->value, 'offer_letter_template_id' => $this->letter->id])
            ->fillForm(['letter_type' => OfferLetterType::Employment->value])
            ->assertSet('data.offer_letter_template_id', null)
            ->assertFormFieldVisible('offered_ctc')
            ->assertFormFieldVisible('consultant_category_id')
            ->assertFormFieldExists('offer_letter_template_id', fn (Select $letter): bool => array_key_exists($sales->id, $letter->getOptions()) && ! array_key_exists($this->letter->id, $letter->getOptions()));
    });

    test('lets the recruiter choose the company from HumIQ\'s list, starting from the letter\'s usual one', function (): void {
        humiqWithTwoCompanies($this->tenant);
        $this->letter->update(['humiq_company_code' => 'FEA']);

        Livewire::test(CreateOffer::class)
            ->fillForm(['candidate_application_id' => $this->application->id, 'letter_type' => OfferLetterType::Consultant->value])
            ->assertSet('data.humiq_company_code', 'FEA')
            ->assertFormFieldExists('humiq_company_code', fn (Select $company): bool => array_keys($company->getOptions()) === ['ACMEH', 'FEA']);
    });

    test('starts a consultant engagement letter for a requisition of a consultant', function (): void {
        $this->application->requisition->forceFill(['employment_type' => EmploymentType::Consultant])->saveQuietly();

        Livewire::withQueryParams(['application' => $this->application->id])->test(CreateOffer::class)
            ->assertSet('data.letter_type', OfferLetterType::Consultant->value)
            ->assertFormFieldVisible('offered_ctc')
            ->assertFormFieldVisible('consultant_category_id');
    });

    test('asks before the offer is made for what HumIQ needs at the hand-over, such as the employee category', function (): void {
        humiqWithTwoCompanies($this->tenant);

        Livewire::test(CreateOffer::class)
            ->fillForm(['candidate_application_id' => $this->application->id, 'letter_type' => OfferLetterType::Consultant->value, 'humiq_company_code' => 'ACMEH'])
            ->call('create')
            ->assertHasFormErrors(['humiq_position.employee_category' => 'required']);
    });
});

describe('the service', function (): void {
    test('refuses a letter of the other type', function (): void {
        OfferLetterTemplate::factory()->create(['name' => 'Sales Offer Letter']);

        expect(fn () => consultantOffer(['offer_letter_template_id' => OfferLetterTemplate::query()->where('name', 'Sales Offer Letter')->value('id')]))
            ->toThrow(DomainException::class, '"Sales Offer Letter" is an employment offer letter. Choose a consultant engagement letter for this offer.');
    });

    test('keeps the salary of a consultant offer, and the category of an employment offer', function (): void {
        $consultant = consultantOffer(['offered_ctc' => 600000]);
        $employee = $this->offers->create([
            'offer_code' => 'OFR-EMPLOY-1',
            'candidate_application_id' => CandidateApplication::factory()->create(['current_stage' => CandidateStage::Selected])->id,
            'letter_type' => OfferLetterType::Employment->value,
            'consultant_category_id' => $this->category->id,
            'offered_ctc' => 600000,
            'offer_date' => now()->toDateString(),
        ], $this->user->employee);

        expect($consultant)->offered_ctc->toEqual(600000)
            ->and($consultant->breakup()->takeHome()['monthly'])->toEqual(45000)
            ->and($employee)->consultant_category_id->toBe($this->category->id)->offered_ctc->toEqual(600000);
    });

    test('sends a consultant\'s pay to the approvers, and holds the offer until it is approved', function (): void {
        $offer = consultantOffer();
        SalaryApprovalLevel::factory()->people($this->approver)->create(['name' => 'Finance']);

        expect($this->offers->sendForApproval($offer, $this->user)->status)->toBe(SalaryApprovalStatus::Pending)
            ->and(fn () => $this->offers->moveTo($offer->fresh(), OfferStatus::Released, $this->user->employee))->toThrow(DomainException::class, 'The offer can go to the candidate once it is approved.');
    });

    test('pays a consultant on commission: the business times the commission percent, less TDS', function (): void {
        $commission = SalaryStructure::factory()->consultant(PayBasis::Commission)->create(['name' => 'Consultant on commission']);

        $offer = consultantOffer(['salary_structure_id' => $commission->id, 'salary_options' => ['amounts' => ['business_per_month' => 200000, 'commission_percent' => 5]]]);

        // 5% of 2,00,000 is 10,000 a month; TDS takes 1,000 of it. The CTC is what is paid in a year.
        expect($offer->offered_ctc)->toEqual(120000)
            ->and($offer->breakup()->gross()['monthly'])->toEqual(10000)
            ->and($offer->breakup()->takeHome()['monthly'])->toEqual(9000)
            ->and(consultantLetterWords((string) app(OfferLetterRenderer::class)->renderBody($offer)))->toContain('Your pay: Commission basis,');
    });

    test('releases a consultant offer with its category, and holds one without a consultant letter or a category', function (): void {
        $withoutCategory = consultantOffer(['consultant_category_id' => null]);

        expect(fn () => $this->offers->moveTo($withoutCategory, OfferStatus::Released, $this->user->employee))
            ->toThrow(DomainException::class, 'The offer letter still has blanks: Category.');

        $this->letter->update(['is_active' => false]);
        $withoutLetter = consultantOffer(['offer_letter_template_id' => null, 'candidate_application_id' => CandidateApplication::factory()->create(['current_stage' => CandidateStage::Selected])->id]);

        expect(fn () => $this->offers->moveTo($withoutLetter, OfferStatus::Released, $this->user->employee))
            ->toThrow(DomainException::class, 'A consultant is engaged with a consultant engagement letter: choose one, or add one under Offer Letter Templates first.');

        $this->letter->update(['is_active' => true]);
        lifecycleFixture(fn () => $withoutCategory->forceFill(['consultant_category_id' => $this->category->id])->save());

        expect($this->offers->moveTo($withoutCategory->fresh(), OfferStatus::Released, $this->user->employee)->status)->toBe(OfferStatus::Released);
    });

    test('revises a consultant\'s pay through the approvers, as an employee\'s', function (): void {
        $offer = $this->offers->moveTo(consultantOffer(), OfferStatus::Released, $this->user->employee);
        SalaryApprovalLevel::factory()->people($this->approver)->create(['name' => 'Finance']);
        $branch = ConsultantCategory::factory()->create(['name' => 'Branch Partner']);

        $revision = $this->offers->requestRevision($offer, ['consultant_category_id' => $branch->id, 'offered_ctc' => 900000], 'Moved to branch partners', $this->user);

        expect($revision->status)->toBe(OfferRevisionStatus::AwaitingApproval)
            ->and(SalaryApproval::query()->sole()->offer_revision_id)->toBe($revision->id)
            ->and($offer->fresh()->offered_ctc)->toEqual(600000);
    });
});

describe('the salary structure', function (): void {
    beforeEach(function (): void {
        $this->standard = SalaryStructure::factory()->default()->create(['name' => 'Standard']);
    });

    // Owner, 2026-12-25: a consultant of a requisition for permanent staff was sent with the employees' "Standard".
    test('of a consultant is one made for consultants, never the employees\' default, on the form as on the server', function (): void {
        $commission = SalaryStructure::factory()->consultant(PayBasis::Commission)->create(['name' => 'Consultant on commission']);
        SalaryApprovalLevel::factory()->people($this->approver)->create(['name' => 'HR']);

        Livewire::test(CreateOffer::class)
            ->fillForm(consultantOnTheForm())
            ->assertFormFieldExists('salary_structure_id', fn (Select $structure): bool => $structure->getOptions() === [$this->structure->id => 'Consultant fixed pay', $commission->id => 'Consultant on commission']
                && $structure->getPlaceholder() === 'Automatic: Consultant fixed pay')
            ->call('create')
            ->assertHasNoFormErrors();

        // Referral fees of 16,000 a month, less TDS of 10%.
        $sent = SalaryApproval::query()->sole()->sent()->breakup;

        expect($sent->structure)->toBe('Consultant fixed pay')
            ->and($sent->takeHome()['monthly'])->toEqual(14400)
            ->and(Offer::query()->sole()->breakup()->structure)->toBe('Consultant fixed pay');
    });

    test('of a consultant is refused while none is made for consultants, and the form says what to do', function (): void {
        $this->structure->update(['is_active' => false]);

        expect(fn () => consultantOffer())->toThrow(DomainException::class, OfferSalary::NO_CONSULTANT_STRUCTURE);

        Livewire::test(CreateOffer::class)
            ->fillForm(consultantOnTheForm())
            ->assertSee(OfferSalary::NO_CONSULTANT_STRUCTURE)
            ->call('create')
            ->assertHasFormErrors(['salary_structure_id' => 'required']);

        expect(Offer::query()->exists())->toBeFalse();
    });

    test('chosen by hand is of the person\'s kind: the employees\' is refused for a consultant, a consultants\' one for an employee', function (): void {
        expect(fn () => consultantOffer(['salary_structure_id' => $this->standard->id]))
            ->toThrow(DomainException::class, '"Standard" is a salary structure for employees. A consultant is paid by one made for consultants: choose that one.')
            ->and(fn () => consultantOffer(['letter_type' => OfferLetterType::Employment->value, 'offer_letter_template_id' => null, 'salary_structure_id' => $this->structure->id]))
            ->toThrow(DomainException::class, '"Consultant fixed pay" is a salary structure for consultants. Choose one for employees.');
    });

    test('of a consultant\'s salary sent with the employees\' before is never approved so, and the approver changes it to the consultants\'', function (): void {
        $offer = consultantOffer(['offered_ctc' => 192000]);
        SalaryApprovalLevel::factory()->people($this->approver)->create(['name' => 'HR']);
        $approval = $this->offers->sendForApproval($offer, $this->user);
        // As the salary of a consultant was sent before 2026-12-25: worked out with the employees' default.
        $approval->update(['salary' => [...$approval->salary, 'salary_breakup' => app(OfferSalary::class)->withStructure($this->standard, 192000, 0, null, null, now()->toDateString())->toArray()]]);

        expect(fn () => app(SalaryApprovalService::class)->approve($approval->currentStep(), $this->approver))
            ->toThrow(DomainException::class, 'This salary was worked out with "Standard", a salary structure for employees. Use "Change and approve" and choose the consultants\' structure, or send it back.');

        actingAs($this->approver);

        Livewire::test(ViewSalaryApproval::class, ['record' => $approval->id])
            ->mountAction('changeAndApprove')
            ->setActionData(['remarks' => 'Paid by the consultants\' structure'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        expect($approval->refresh()->status)->toBe(SalaryApprovalStatus::Approved)
            ->and($approval->current()->breakup->structure)->toBe('Consultant fixed pay')
            ->and($approval->current()->breakup->takeHome()['monthly'])->toEqual(14400);
    });

    // Owner, 2026-12-25: the approver of a consultant's fees read that PF, ESI and the welfare fund were left out.
    test('of a consultant never says that PF, ESI or anything else statutory is left out, as it does for an employee on the same pay', function (): void {
        $bengaluru = Location::factory()->create(['state' => 'Karnataka', 'country' => 'India']);
        $forEverybody = SalaryStructure::factory()->consultant()->create(['name' => 'Fixed fees', 'applies_to' => ['employment_types' => [EmploymentType::Consultant->value, EmploymentType::Permanent->value]]]);
        $salary = app(OfferSalary::class);
        $on = now()->toDateString();

        $employee = $salary->withStructure($forEverybody, 192000, 0, null, $bengaluru, $on, new OfferPosition(EmploymentType::Permanent->value));
        $consultant = $salary->withStructure($forEverybody, 192000, 0, null, $bengaluru, $on, new OfferPosition(EmploymentType::Consultant->value));
        $triedOnTheStructurePage = $salary->withStructure($this->structure, 192000, 0, null, $bengaluru, $on);

        expect(implode(' ', $employee->warnings))->toContain('ESI is left out.', 'The labour welfare fund is left out. Karnataka asks for it.')
            ->and($consultant->warnings)->toBe([])
            ->and($triedOnTheStructurePage->warnings)->toBe([])
            ->and($consultant->takeHome())->toEqual($employee->takeHome());
    });

    test('of a consultant kept with such warnings before shows none of them on the offer or to the approver', function (): void {
        $offer = consultantOffer(['offered_ctc' => 192000]);
        SalaryApprovalLevel::factory()->people($this->approver)->create(['name' => 'HR']);
        $approval = $this->offers->sendForApproval($offer, $this->user);
        // As a consultant's salary was kept before 2026-12-25.
        $kept = $approval->sent()->breakup->withWarnings(['ESI is left out. By law it covers wages up to ₹21,000 a month where the scheme runs (10 or more people).', 'The labour welfare fund is left out. Karnataka asks for it.'])->toArray();
        $approval->update(['salary' => [...$approval->salary, 'salary_breakup' => $kept]]);
        $offer->forceFill(['salary_breakup' => $kept])->saveQuietly();

        expect($offer->fresh()->breakup()->warnings)->toBe([])
            ->and($offer->fresh()->forceFill(['letter_type' => OfferLetterType::Employment])->breakup()->warnings)->toHaveCount(2);

        actingAs($this->approver);

        Livewire::test(ViewSalaryApproval::class, ['record' => $approval->id])
            ->assertSee('Referral fees')
            ->assertDontSee(['ESI is left out', 'The labour welfare fund is left out']);
    });
});

describe('the engagement letter', function (): void {
    test('names the category, its target, the pay and the company, and lists every category in use', function (): void {
        ConsultantCategory::factory()->create(['name' => 'Branch Partner', 'sort_order' => 2]);
        ConsultantCategory::factory()->inactive()->create(['name' => 'Retired Partner']);

        $letter = consultantLetterWords((string) app(OfferLetterRenderer::class)->renderBody(consultantOffer()));

        expect($letter)->toContain('Acme Hiring engages you as a consultant.')
            ->toContain('Your category is Lead Partner: 25 qualified leads per month.')
            ->toContain('Your pay: Fixed pay,')
            ->toContain('Category Target Qualifying Basis Lead Partner 25 qualified leads per month Leads passing the first check')
            ->toContain('Branch Partner')
            ->not->toContain('Retired Partner')
            ->not->toContain('Referral Fee');
    });

    test('carries the legal name of the company chosen from HumIQ\'s list', function (): void {
        humiqWithTwoCompanies($this->tenant);

        $letter = consultantLetterWords((string) app(OfferLetterRenderer::class)->renderBody(consultantOffer(['humiq_company_code' => 'FEA'])));

        expect($letter)->toContain('FynnEdge Advisory Private Limited engages you as a consultant.');
    });

    test('in Word is filled with the category, the company and the table of categories', function (): void {
        $converter = new class extends WordToPdfConverter
        {
            public string $documentXml = '';

            public function convert(string $docxPath): string
            {
                $zip = new ZipArchive;
                $zip->open($docxPath);
                $this->documentXml = (string) $zip->getFromName('word/document.xml');
                $zip->close();

                return '%PDF-converted';
            }
        };
        app()->instance(WordToPdfConverter::class, $converter);

        $word = new PhpWord;
        $section = $word->addSection();
        foreach (['Issued by ${company_name}', 'Category: ${consultant_category}', 'Target: ${assigned_target} ${target_unit} per ${target_period}', 'Pay: ${pay_basis}', '${consultant_categories}'] as $paragraph) {
            $section->addText($paragraph);
        }
        $template = OfferLetterTemplate::factory()->word()->create(['letter_type' => OfferLetterType::Consultant, 'attach_breakup' => false]);
        IOFactory::createWriter($word, 'Word2007')->save($template->absoluteFilePath());

        app(OfferLetterRenderer::class)->pdf(consultantOffer(['offer_letter_template_id' => $template->id]));
        $text = consultantLetterWords($converter->documentXml);

        expect($text)->toContain('Issued by Acme Hiring', 'Category: Lead Partner', 'Target: 25 qualified leads per month', 'Pay: Fixed pay')
            ->toContain('Category Target Qualifying Basis Lead Partner 25 qualified leads per month Leads passing the first check')
            ->not->toContain('${');
    });

    test('in Word is accepted with every tag of the consultant engagement letter', function (): void {
        $tags = ['offer_code', 'offer_date', 'offer_valid_until', 'candidate_name', 'candidate_address', 'consultant_category', 'category_description', 'department', 'company_name',
            'assigned_target', 'target_unit', 'target_period', 'pay_basis', 'take_home_per_month', 'salary_annexure', 'payment_timeline', 'expected_joining_date', 'engagement_notice_period', 'consultant_categories', 'signatures'];
        $word = new PhpWord;
        $word->addSection()->addText(implode(' ', array_map(fn (string $tag): string => '${'.$tag.'}', $tags)));
        $path = sys_get_temp_dir().'/'.uniqid('consultant-letter-').'.docx';
        IOFactory::createWriter($word, 'Word2007')->save($path);

        Livewire::test(CreateOfferLetterTemplate::class)
            ->fillForm([
                'name' => 'Consultant Letter In Word',
                'letter_type' => OfferLetterType::Consultant->value,
                'format' => OfferLetterTemplateFormat::Word->value,
                'file_path' => UploadedFile::fake()->createWithContent('consultant-letter.docx', (string) file_get_contents($path)),
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        expect(OfferLetterTemplate::query()->where('name', 'Consultant Letter In Word')->sole()->letter_type)->toBe(OfferLetterType::Consultant);
    });

    test('in Word is refused while it still asks for the referral fee, which the salary structure pays now', function (): void {
        $word = new PhpWord;
        $word->addSection()->addText('Fee: ${referral_fee} ${referral_fee_basis}');
        $path = sys_get_temp_dir().'/'.uniqid('consultant-letter-').'.docx';
        IOFactory::createWriter($word, 'Word2007')->save($path);

        Livewire::test(CreateOfferLetterTemplate::class)
            ->fillForm([
                'name' => 'Old Consultant Letter',
                'letter_type' => OfferLetterType::Consultant->value,
                'format' => OfferLetterTemplateFormat::Word->value,
                'file_path' => UploadedFile::fake()->createWithContent('consultant-letter.docx', (string) file_get_contents($path)),
            ])
            ->call('create')
            ->assertHasFormErrors(['file_path'])
            ->assertNotified('Unknown placeholders in the Word file');

        expect(app(OfferLetterRenderer::class)->unknownPlaceholdersIn($path))->toBe(['referral_fee', 'referral_fee_basis'])
            ->and(OfferLetterTemplate::query()->where('name', 'Old Consultant Letter')->exists())->toBeFalse();
    });

    // Owner, 2026-12-26: a consultant signed a letter kept from 2026-12-23 that had neither the pay offered nor its parts.
    test('in Word kept from before has the salary breakup offered, and its referral fee is the pay', function (): void {
        $seen = wordLetterSeen();
        // As RMS kept a consultant's letter before 2026-12-24: the salary breakup switched off, whatever was chosen.
        $kept = consultantWordLetter(['Referral Fee: ${referral_fee} (${referral_fee_basis})'], ['attach_breakup' => false]);
        $employment = OfferLetterTemplate::factory()->word()->create(['attach_breakup' => false]);

        (require database_path('migrations/2026_12_26_110849_switch_on_salary_breakup_in_consultant_letters.php'))->up();
        app(OfferLetterRenderer::class)->pdf(consultantOffer(['offer_letter_template_id' => $kept->id, 'offered_ctc' => 192000]));

        expect($kept->fresh()->attach_breakup)->toBeTrue()
            ->and($employment->fresh()->attach_breakup)->toBeFalse()
            ->and(consultantLetterWords($seen->documentXml))
            ->toContain('Referral Fee: '.ClientCurrency::format(16000).' (Fixed pay)', WordSalaryLetter::TITLE, 'Referral fees', 'TDS')
            ->not->toContain('${');
    });

    test('in Word is not released while it has a placeholder RMS does not fill', function (): void {
        wordLetterSeen();
        $letter = consultantWordLetter(['Fee: ${referral_fee} ${referral_slab}'], ['name' => 'Old Consultant Letter']);
        $offer = consultantOffer(['offer_letter_template_id' => $letter->id]);

        expect(fn () => $this->offers->moveTo($offer, OfferStatus::Released, $this->user->employee))
            ->toThrow(DomainException::class, 'The letter "Old Consultant Letter" has placeholders RMS does not fill: ${referral_slab}. Upload a new version of it under Offer Letter Templates; its Placeholder guide lists every one RMS fills.');

        IOFactory::createWriter(tap(new PhpWord, fn (PhpWord $word) => $word->addSection()->addText('Fee: ${referral_fee} ${referral_fee_basis}')), 'Word2007')->save($letter->absoluteFilePath());

        expect($this->offers->moveTo($offer->fresh(), OfferStatus::Released, $this->user->employee)->status)->toBe(OfferStatus::Released);
    });

    test('is never the default letter of employment offers', function (): void {
        $default = OfferLetterTemplate::factory()->default()->create();
        $this->letter->update(['is_default' => true]);

        expect($this->letter->fresh()->is_default)->toBeFalse()
            ->and(OfferLetterTemplate::defaultTemplate()?->id)->toBe($default->id);
    });
});

describe('the hand-over', function (): void {
    test('takes the manager, shift and HumIQ details chosen on the offer to the joining when it is accepted', function (): void {
        humiqWithTwoCompanies($this->tenant);
        $shift = Shift::factory()->create(['name' => 'Morning']);
        $offer = $this->offers->moveTo(consultantOffer(['shift_id' => $shift->id, 'humiq_position' => ['team' => 'PLAT', 'salary' => 'not a list']]), OfferStatus::Released, $this->user->employee);

        $joining = $this->offers->moveTo($offer, OfferStatus::Accepted)->joining;

        expect($joining)
            ->reporting_manager_id->toBe($this->manager->id)
            ->shift_id->toBe($shift->id)
            ->humiq_position->toBe(['team' => 'PLAT']);
    });

    test('tells HumIQ a consultant is a consultant, with the CTC HumIQ works the salary out from, as for an employee', function (): void {
        humiqWithTwoCompanies($this->tenant);
        $joining = HumiqWorld::readyForHandover();
        lifecycleFixture(fn () => $joining->offer->forceFill(['letter_type' => OfferLetterType::Consultant, 'humiq_company_code' => 'FEA'])->save());
        $offer = $joining->offer->fresh();

        expect(HumiqPayload::data($offer, $joining->fresh()))
            ->offer->ctc->toEqual($offer->offered_ctc)
            ->position->toMatchArray(['company' => 'FynnEdge Advisory', 'employment_type' => 'Consultant']);

        lifecycleFixture(fn () => $offer->forceFill(['offered_ctc' => null, 'fixed_salary' => null])->save());

        expect(app(HumiqHandovers::class)->problems($joining->fresh()))->toContain('The offer has no CTC: HumIQ works out the salary from it.');
    });
});
