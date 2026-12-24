<?php

use App\Enums\CandidateStage;
use App\Enums\EmploymentType;
use App\Enums\OfferLetterTemplateFormat;
use App\Enums\OfferLetterType;
use App\Enums\OfferRevisionStatus;
use App\Enums\OfferStatus;
use App\Filament\Resources\OfferLetterTemplates\Pages\CreateOfferLetterTemplate;
use App\Filament\Resources\Offers\Pages\CreateOffer;
use App\Models\CandidateApplication;
use App\Models\ConsultantCategory;
use App\Models\Employee;
use App\Models\HumiqCatalogue;
use App\Models\Offer;
use App\Models\OfferLetterTemplate;
use App\Models\SalaryApproval;
use App\Models\SalaryApprovalLevel;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Integrations\Humiq\HumiqCatalogues;
use App\Services\Integrations\Humiq\HumiqConnectionService;
use App\Services\Integrations\Humiq\HumiqHandovers;
use App\Services\Integrations\Humiq\HumiqPayload;
use App\Services\Integrations\Humiq\HumiqPlacement;
use App\Services\OfferLetterRenderer;
use App\Services\OfferService;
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
 * Two kinds of letter (owner, 2026-12-23): an offer of employment, or the engagement of an independent consultant, who is
 * paid referral fees by category and has no CTC or salary approval. The recruiter chooses the kind, the letter, the company
 * and the category, and before the offer is made whom the person reports to and what else HumIQ keeps of them.
 */

beforeEach(function (): void {
    Storage::fake('local');
    $this->seed(RolePermissionSeeder::class);

    $this->user = User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('chro');
    actingAs($this->user);

    $this->manager = Employee::factory()->create(['first_name' => 'Anita', 'last_name' => 'Rao', 'employee_code' => 'EMP00077']);
    $this->application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::Selected]);
    $this->application->requisition->forceFill(['reporting_manager_id' => $this->manager->id, 'employment_type' => EmploymentType::Permanent])->saveQuietly();

    $this->category = ConsultantCategory::factory()->create([
        'name' => 'Lead Partner', 'target' => '25', 'target_unit' => 'qualified leads', 'target_period' => 'month',
        'qualifying_basis' => 'Leads passing the first check', 'referral_fee' => '₹500', 'referral_fee_basis' => 'per disbursed loan', 'sort_order' => 1,
    ]);
    $this->letter = OfferLetterTemplate::factory()->consultant()->create(['name' => 'Consultant Engagement Letter']);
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
        'offer_date' => now()->toDateString(),
        'offer_expiry' => now()->addWeek()->toDateString(),
        'expected_joining_date' => now()->addMonth()->toDateString(),
        ...$with,
    ], test()->user->employee);
}

function consultantLetterWords(string $html): string
{
    return (string) preg_replace('/\s+([.,:])/u', '$1', html_entity_decode((string) preg_replace('/\s+/u', ' ', strip_tags(str_replace('<', ' <', $html))), ENT_QUOTES));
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
    test('engages a consultant with a consultant letter and a category: no CTC, and no salary approval', function (): void {
        SalaryApprovalLevel::factory()->people($this->user)->create(['name' => 'Finance']);

        Livewire::test(CreateOffer::class)
            ->fillForm([
                'candidate_application_id' => $this->application->id,
                'letter_type' => OfferLetterType::Consultant->value,
                'consultant_category_id' => $this->category->id,
                'offer_date' => now()->toDateString(),
                'offer_expiry' => now()->addWeek()->toDateString(),
                'expected_joining_date' => now()->addMonth()->toDateString(),
                'details_checked' => true,
            ])
            ->assertFormFieldHidden('offered_ctc')
            ->assertFormFieldHidden('employment_type')
            ->assertFormFieldExists('offer_letter_template_id', fn (Select $letter): bool => $letter->getOptions() === [$this->letter->id => 'Consultant Engagement Letter'])
            ->call('create')
            ->assertHasNoFormErrors();

        $offer = Offer::query()->sole();

        expect($offer)
            ->letter_type->toBe(OfferLetterType::Consultant)
            ->employment_type->toBe(EmploymentType::Consultant)
            ->consultant_category_id->toBe($this->category->id)
            ->offered_ctc->toBeNull()
            ->reporting_manager_id->toBe($this->manager->id)
            ->status->toBe(OfferStatus::Initiated)
            ->and(app(OfferLetterRenderer::class)->templateFor($offer)?->id)->toBe($this->letter->id)
            ->and(SalaryApproval::query()->count())->toBe(0);
    });

    test('asks for the category of a consultant and for the reporting manager of anyone', function (): void {
        $this->application->requisition->forceFill(['reporting_manager_id' => null, 'hiring_manager_id' => null])->saveQuietly();

        Livewire::test(CreateOffer::class)
            ->fillForm([
                'candidate_application_id' => $this->application->id,
                'letter_type' => OfferLetterType::Consultant->value,
                'offer_date' => now()->toDateString(),
                'offer_expiry' => now()->addWeek()->toDateString(),
                'expected_joining_date' => now()->addMonth()->toDateString(),
            ])
            ->call('create')
            ->assertHasFormErrors(['consultant_category_id' => 'required', 'reporting_manager_id' => 'required']);

        expect(Offer::query()->count())->toBe(0);
    });

    test('lists only employment letters for an employment offer, and drops a consultant letter chosen before', function (): void {
        $sales = OfferLetterTemplate::factory()->create(['name' => 'Sales Offer Letter']);

        Livewire::test(CreateOffer::class)
            ->fillForm(['candidate_application_id' => $this->application->id, 'letter_type' => OfferLetterType::Consultant->value, 'offer_letter_template_id' => $this->letter->id])
            ->fillForm(['letter_type' => OfferLetterType::Employment->value])
            ->assertSet('data.offer_letter_template_id', null)
            ->assertFormFieldVisible('offered_ctc')
            ->assertFormFieldHidden('consultant_category_id')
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
            ->assertFormFieldHidden('offered_ctc')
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

    test('keeps no salary on a consultant offer, and no category on an employment offer', function (): void {
        $consultant = consultantOffer(['offered_ctc' => 600000, 'variable_salary' => 50000]);
        $employee = $this->offers->create([
            'offer_code' => 'OFR-EMPLOY-1',
            'candidate_application_id' => CandidateApplication::factory()->create(['current_stage' => CandidateStage::Selected])->id,
            'letter_type' => OfferLetterType::Employment->value,
            'consultant_category_id' => $this->category->id,
            'offered_ctc' => 600000,
            'offer_date' => now()->toDateString(),
        ], $this->user->employee);

        expect($consultant)->offered_ctc->toBeNull()->variable_salary->toBeNull()
            ->and($employee)->consultant_category_id->toBeNull()->offered_ctc->toEqual(600000);
    });

    test('never sends a consultant\'s pay to the approvers', function (): void {
        SalaryApprovalLevel::factory()->people($this->user)->create(['name' => 'Finance']);
        $offer = consultantOffer();

        expect(fn () => $this->offers->sendForApproval($offer, $this->user))
            ->toThrow(DomainException::class, 'A consultant is paid referral fees and has no salary to approve.');
    });

    test('releases a consultant offer with its category, and holds one without a consultant letter or a category', function (): void {
        $withoutCategory = consultantOffer(['consultant_category_id' => null]);

        expect(fn () => $this->offers->moveTo($withoutCategory, OfferStatus::Released, $this->user->employee))
            ->toThrow(DomainException::class, 'The offer letter still has blanks: Consultant category.');

        $this->letter->update(['is_active' => false]);
        $withoutLetter = consultantOffer(['offer_letter_template_id' => null, 'candidate_application_id' => CandidateApplication::factory()->create(['current_stage' => CandidateStage::Selected])->id]);

        expect(fn () => $this->offers->moveTo($withoutLetter, OfferStatus::Released, $this->user->employee))
            ->toThrow(DomainException::class, 'A consultant is engaged with a consultant engagement letter: choose one, or add one under Offer Letter Templates first.');

        $this->letter->update(['is_active' => true]);
        lifecycleFixture(fn () => $withoutCategory->forceFill(['consultant_category_id' => $this->category->id])->save());

        expect($this->offers->moveTo($withoutCategory->fresh(), OfferStatus::Released, $this->user->employee)->status)->toBe(OfferStatus::Released);
    });

    test('revises a consultant\'s category without the approvers', function (): void {
        SalaryApprovalLevel::factory()->people($this->user)->create(['name' => 'Finance']);
        $offer = $this->offers->moveTo(consultantOffer(), OfferStatus::Released, $this->user->employee);
        $branch = ConsultantCategory::factory()->create(['name' => 'Branch Partner']);

        $revision = $this->offers->requestRevision($offer, ['consultant_category_id' => $branch->id, 'offered_ctc' => 900000], 'Moved to branch partners', $this->user);

        expect($revision->status)->toBe(OfferRevisionStatus::Pending);

        $this->offers->releaseRevision($revision, $this->user);

        expect($offer->fresh())->consultant_category_id->toBe($branch->id)->offered_ctc->toBeNull()
            ->and(SalaryApproval::query()->count())->toBe(0);
    });
});

describe('the engagement letter', function (): void {
    test('names the category, its target and fee and the company, and lists every category in use', function (): void {
        ConsultantCategory::factory()->create(['name' => 'Branch Partner', 'sort_order' => 2]);
        ConsultantCategory::factory()->inactive()->create(['name' => 'Retired Partner']);

        $letter = consultantLetterWords((string) app(OfferLetterRenderer::class)->renderBody(consultantOffer()));

        expect($letter)->toContain('Acme Hiring engages you as a consultant.')
            ->toContain('Your category is Lead Partner: 25 qualified leads per month, ₹500 per disbursed loan.')
            ->toContain('Category Target Qualifying Basis Referral Fee')
            ->toContain('Lead Partner 25 qualified leads per month Leads passing the first check ₹500 per disbursed loan')
            ->toContain('Branch Partner')
            ->not->toContain('Retired Partner');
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
        foreach (['Issued by ${company_name}', 'Category: ${consultant_category}', 'Target: ${assigned_target} ${target_unit} per ${target_period}', 'Fee: ${referral_fee} ${referral_fee_basis}', '${consultant_categories}'] as $paragraph) {
            $section->addText($paragraph);
        }
        $template = OfferLetterTemplate::factory()->word()->create(['letter_type' => OfferLetterType::Consultant, 'attach_breakup' => false]);
        IOFactory::createWriter($word, 'Word2007')->save($template->absoluteFilePath());

        app(OfferLetterRenderer::class)->pdf(consultantOffer(['offer_letter_template_id' => $template->id]));
        $text = consultantLetterWords($converter->documentXml);

        expect($text)->toContain('Issued by Acme Hiring', 'Category: Lead Partner', 'Target: 25 qualified leads per month', 'Fee: ₹500 per disbursed loan')
            ->toContain('Category Target Qualifying Basis Referral Fee Lead Partner 25 qualified leads per month Leads passing the first check ₹500 per disbursed loan')
            ->not->toContain('${');
    });

    test('in Word is accepted with every tag of the consultant engagement letter', function (): void {
        $tags = ['offer_code', 'offer_date', 'offer_valid_until', 'candidate_name', 'candidate_address', 'consultant_category', 'category_description', 'department', 'company_name',
            'assigned_target', 'target_unit', 'target_period', 'referral_fee', 'referral_fee_basis', 'payment_timeline', 'expected_joining_date', 'engagement_notice_period', 'consultant_categories', 'signatures'];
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

    test('tells HumIQ a consultant is a consultant with no CTC and no salary structure, and needs none', function (): void {
        humiqWithTwoCompanies($this->tenant);
        $joining = HumiqWorld::readyForHandover();
        lifecycleFixture(fn () => $joining->offer->forceFill(['letter_type' => OfferLetterType::Consultant, 'offered_ctc' => null, 'fixed_salary' => null, 'humiq_company_code' => 'FEA'])->save());
        $offer = $joining->offer->fresh();

        $data = HumiqPayload::data($offer, $joining->fresh());
        $placement = HumiqPlacement::of($offer, app(HumiqCatalogues::class)->lists(), '2027-01-04', $joining);

        expect($data['offer'])->toMatchArray(['ctc' => null, 'salary_template' => null])
            ->and($data['position'])->toMatchArray(['company' => 'FynnEdge Advisory', 'employment_type' => 'Consultant'])
            ->and($placement->structureProblem())->toBeNull()
            ->and(app(HumiqHandovers::class)->problems($joining->fresh()))->not->toContain('The offer has no CTC: HumIQ works out the salary from it.');
    });
});
