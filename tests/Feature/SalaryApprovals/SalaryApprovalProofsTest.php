<?php

use App\Enums\CandidateStage;
use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\InterviewStatus;
use App\Enums\SalaryApprovalStatus;
use App\Enums\SalaryBasis;
use App\Filament\Actions\OpenFileAction;
use App\Filament\Resources\Offers\Pages\CreateOffer;
use App\Filament\Resources\Offers\Pages\EditOffer;
use App\Filament\Resources\SalaryApprovals\Pages\ViewSalaryApproval;
use App\Http\Controllers\InterviewResumeController;
use App\Models\AuditLog;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\CandidateDocument;
use App\Models\CandidateInformationSheet;
use App\Models\Employee;
use App\Models\Interview;
use App\Models\InterviewFeedback;
use App\Models\Location;
use App\Models\Offer;
use App\Models\SalaryApproval;
use App\Models\SalaryApprovalLevel;
use App\Models\SalaryStructure;
use App\Services\Integrations\Humiq\HumiqDocuments;
use App\Services\MaskedResumes;
use App\Services\OfferService;
use App\Services\SalaryApprovals\SalaryApprovalService;
use App\Services\SalaryApprovals\SalaryProofs;
use Database\Factories\CandidateInformationSheetFactory;
use Database\Seeders\RolePermissionSeeder;
use Filament\Forms\Components\Repeater;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

/**
 * The salary of a candidate who has worked before goes for approval with proof of what they earn now (owner, 2026-12-25),
 * and its approvers read on the request all they need to decide: what the candidate brings, earns and expects, those papers,
 * every interviewer's feedback and the information form the candidate filled in.
 */
beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    $this->recruiter = staffMember('recruiter', staffMember('manager'));
    // Approves salaries and may open no candidate.
    $this->finance = staffMember('employee');

    SalaryStructure::factory()->default()->create(['name' => 'Standard']);
    $this->mumbai = Location::factory()->create(['state' => 'Maharashtra', 'country' => 'India']);
    $this->candidate = Candidate::factory()->create([
        'full_name' => 'Asha Verma',
        'created_by' => $this->recruiter->employee_id,
        'current_company' => 'Example Travels',
        'current_designation' => 'Travel Consultant',
        'total_experience' => 4.5,
        'current_salary' => 35000,
        'current_salary_basis' => SalaryBasis::MonthlyCtc,
        'expected_salary' => 42000,
        'expected_salary_basis' => SalaryBasis::MonthlyCtc,
        'notice_period_days' => 30,
    ]);
    $this->application = CandidateApplication::factory()->create([
        'candidate_id' => $this->candidate->id,
        'current_stage' => CandidateStage::Selected,
        'recruiter_id' => $this->recruiter->employee_id,
    ]);
});

function proofsLevel(): void
{
    SalaryApprovalLevel::factory()->people(test()->finance)->create(['name' => 'Finance desk']);
}

/**
 * @return array<string, mixed>
 */
function proofsTerms(): array
{
    return [
        'offer_code' => fake()->unique()->lexify('OFR-????'),
        'candidate_application_id' => test()->application->id,
        'designation_id' => test()->application->requisition->designation_id,
        'location_id' => test()->mumbai->id,
        'offer_date' => now()->toDateString(),
        'offer_expiry' => now()->addMonth()->toDateString(),
        'expected_joining_date' => now()->addWeeks(3)->toDateString(),
        'offered_ctc' => 600000,
    ];
}

function proofsPdf(string $name = 'payslip-november.pdf'): UploadedFile
{
    return UploadedFile::fake()->create($name, 40, 'application/pdf');
}

/**
 * The candidate's information form, as it came in: experienced unless said otherwise.
 */
function proofsSheet(bool $fresher = false): CandidateInformationSheet
{
    $details = CandidateInformationSheetFactory::details('Asha Verma', '9876543210', 'asha.verma@example.test');

    return CandidateInformationSheet::factory()->received()->create([
        'recruiter_id' => test()->recruiter->employee_id,
        'candidate_id' => test()->candidate->id,
        'details_encrypted' => $fresher ? [...$details, 'is_fresher' => true, 'notice_period_days' => 0, 'employment' => [], 'references' => []] : $details,
    ]);
}

test('the salary of a candidate who has worked before goes for approval only with proof of what they earn now', function (): void {
    proofsLevel();
    $offers = app(OfferService::class);

    expect(fn () => $offers->propose(proofsTerms(), $this->recruiter))->toThrow(DomainException::class, SalaryProofs::MISSING)
        ->and(Offer::query()->exists())->toBeFalse();

    // A paper that was refused does not count.
    CandidateDocument::factory()->payProof($this->candidate)->create(['status' => DocumentStatus::Rejected, 'rejection_reason' => 'Blurred']);
    expect(fn () => $offers->propose(proofsTerms(), $this->recruiter))->toThrow(DomainException::class, SalaryProofs::MISSING);

    $approval = $offers->propose(proofsTerms(), $this->recruiter, null, [['document_type' => DocumentType::BankStatement->value, 'file' => proofsPdf('statement.pdf')]])->latestSalaryApproval();
    $sent = CandidateDocument::query()->where('document_type', DocumentType::BankStatement->value)->sole();

    expect($approval->status)->toBe(SalaryApprovalStatus::Pending)
        ->and($sent->candidate_id)->toBe($this->candidate->id)
        ->and($sent->candidate_joining_id)->toBeNull()
        ->and($sent->status)->toBe(DocumentStatus::Submitted)
        ->and($sent->remarks)->toBe("Sent with the salary of offer {$approval->offer->offer_code}.");
    Storage::disk('local')->assertExists($sent->file_path);
});

test('what is not a proof of pay is refused, and papers of a salary that was not sent are not kept', function (): void {
    $offers = app(OfferService::class);
    proofsLevel();

    expect(fn () => $offers->propose(proofsTerms(), $this->recruiter, null, [['document_type' => DocumentType::IdProof->value, 'file' => proofsPdf()]]))
        ->toThrow(DomainException::class, 'Say what each supporting document is')
        ->and(fn () => $offers->propose(proofsTerms(), $this->recruiter, null, [['document_type' => DocumentType::SalarySlip->value, 'file' => UploadedFile::fake()->create('page.html', 5, 'text/html')]]))
        ->toThrow(DomainException::class, 'a PDF, a Word file or a JPEG or PNG picture');

    // Nobody but the recruiter could approve it: the salary is not sent, and the slip stored for it goes again.
    SalaryApprovalLevel::query()->delete();
    SalaryApprovalLevel::factory()->people($this->recruiter)->create(['name' => 'Themselves']);

    expect(fn () => $offers->propose(proofsTerms(), $this->recruiter, null, [['document_type' => DocumentType::SalarySlip->value, 'file' => proofsPdf()]]))
        ->toThrow(DomainException::class, 'Nobody else can approve this salary')
        ->and(CandidateDocument::query()->exists())->toBeFalse()
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

test('a fresher\'s salary goes without, as their information form says, or else their record', function (): void {
    proofsLevel();
    $offers = app(OfferService::class);

    // The form says experienced, though the record has no experience.
    $this->candidate->update(['total_experience' => 0, 'current_salary' => null]);
    proofsSheet();
    expect(fn () => $offers->propose(proofsTerms(), $this->recruiter))->toThrow(DomainException::class, SalaryProofs::MISSING);

    // The latest form says fresher, though the record has experience.
    $this->travel(1)->minutes();
    $this->candidate->update(['total_experience' => 4.5, 'current_salary' => 35000]);
    proofsSheet(fresher: true);
    expect($offers->propose(proofsTerms(), $this->recruiter)->latestSalaryApproval()->status)->toBe(SalaryApprovalStatus::Pending);
});

test('the recruiter adds documents while the salary waits for approval, and not once it is decided', function (): void {
    proofsLevel();
    $approval = app(OfferService::class)->propose(proofsTerms(), $this->recruiter, null, [['document_type' => DocumentType::SalarySlip->value, 'file' => proofsPdf()]])->latestSalaryApproval();
    $undo = Repeater::fake();
    actingAs($this->recruiter);

    Livewire::test(ViewSalaryApproval::class, ['record' => $approval->id])
        ->callAction('addSalaryProofs', data: ['salary_proofs' => []])
        ->assertHasFormErrors(['salary_proofs' => 'required']);
    Livewire::test(ViewSalaryApproval::class, ['record' => $approval->id])
        ->callAction('addSalaryProofs', data: ['salary_proofs' => [['document_type' => DocumentType::BankStatement->value, 'file' => [proofsPdf('statement.pdf')]]]])
        ->assertHasNoFormErrors()
        ->assertNotified('Supporting documents added');
    $undo();

    expect(SalaryProofs::of($this->candidate)->pluck('document_type')->all())->toBe([DocumentType::BankStatement, DocumentType::SalarySlip])
        ->and($approval->fresh()->status)->toBe(SalaryApprovalStatus::Pending)
        ->and(AuditLog::query()->where('action', 'salary_documents_added')->count())->toBe(1);

    // The approver reads them and adds none; nobody does once it is decided.
    $proofs = [['document_type' => DocumentType::SalarySlip->value, 'file' => proofsPdf()]];
    expect(fn () => app(OfferService::class)->addSalaryProofs($approval->fresh(), $this->finance, $proofs))->toThrow(DomainException::class, 'only while the salary is waiting');
    app(SalaryApprovalService::class)->approve($approval->fresh()->currentStep(), $this->finance);
    expect(fn () => app(OfferService::class)->addSalaryProofs($approval->fresh(), $this->recruiter, $proofs))->toThrow(DomainException::class, 'only while the salary is waiting');
});

test('the new offer form asks for the papers and sends them with the salary', function (): void {
    proofsLevel();
    $undo = Repeater::fake();
    actingAs($this->recruiter);
    $offer = fn (array $with = []) => Livewire::test(CreateOffer::class)->fillForm([
        'candidate_application_id' => $this->application->id,
        'location_id' => $this->mumbai->id,
        'offer_date' => now()->toDateString(),
        'offer_expiry' => now()->addMonth()->toDateString(),
        'expected_joining_date' => now()->addWeeks(3)->toDateString(),
        'offered_ctc' => 600000,
        'reporting_manager_id' => Employee::factory()->create()->id,
        'details_checked' => true,
        ...$with,
    ]);

    $offer()
        ->assertSee(['Supporting documents for the salary', 'Required. Add at least one paper that shows what they earn now'])
        ->call('create')
        ->assertHasFormErrors(['salary_proofs' => 'required']);
    expect(Offer::query()->exists())->toBeFalse();

    // As the browser sends it: a list of the files chosen.
    $offer(['salary_proofs' => [['document_type' => DocumentType::SalarySlip->value, 'file' => [proofsPdf()]]]])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertNotified('Salary sent for approval');
    $undo();

    expect(Offer::query()->sole()->latestSalaryApproval()->status)->toBe(SalaryApprovalStatus::Pending)
        ->and(CandidateDocument::query()->sole()->document_type)->toBe(DocumentType::SalarySlip);
});

test('sending the salary of an offer asks for them too, and takes what the candidate has already', function (): void {
    $offer = app(OfferService::class)->raise(proofsTerms(), $this->recruiter->employee);
    proofsLevel();
    actingAs($this->recruiter);

    Livewire::test(EditOffer::class, ['record' => $offer->getRouteKey()])
        ->callAction('sendSalaryForApproval', data: ['note' => 'Earns 35,000 a month now'])
        ->assertHasActionErrors(['salary_proofs' => 'required']);

    Livewire::test(EditOffer::class, ['record' => $offer->getRouteKey()])
        ->callAction('sendSalaryForApproval', data: ['salary_proofs' => [['document_type' => DocumentType::PreviousOfferLetter->value, 'file' => [proofsPdf('last-offer.pdf')]]]])
        ->assertHasNoActionErrors()
        ->assertNotified('Salary sent for approval');

    expect($offer->latestSalaryApproval()->status)->toBe(SalaryApprovalStatus::Pending)
        ->and(CandidateDocument::query()->sole()->document_type)->toBe(DocumentType::PreviousOfferLetter);

    // Sent back and sent again: the letter of the last employer is there already.
    app(SalaryApprovalService::class)->sendBack($offer->latestSalaryApproval()->currentStep(), $this->finance, 'Too high');

    Livewire::test(EditOffer::class, ['record' => $offer->refresh()->getRouteKey()])
        ->mountAction('sendSalaryForApproval')
        ->assertMountedActionModalSee('Already with the candidate: Offer Letter from Last Employer')
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('Salary sent for approval');
});

test('the approver reads the candidate, the papers, every round\'s feedback and the form beside the salary', function (): void {
    proofsSheet();
    $interview = Interview::factory()->create([
        'candidate_application_id' => $this->application->id,
        'round_number' => 1,
        'scheduled_at' => now()->subDay(),
        'status' => InterviewStatus::Completed,
    ]);
    InterviewFeedback::factory()->create(['interview_id' => $interview->id, 'feedback' => 'Strong on itineraries', 'proposed_net_salary' => 38000]);
    proofsLevel();
    $approval = app(OfferService::class)->propose(proofsTerms(), $this->recruiter, null, [['document_type' => DocumentType::SalarySlip->value, 'file' => proofsPdf()]])->latestSalaryApproval();
    actingAs($this->finance);

    Livewire::test(ViewSalaryApproval::class, ['record' => $approval->id])
        ->assertSee(['About the candidate', 'Has worked before, 4 yrs 6 mos in all', 'Example Travels', 'Travel Consultant', 'Current salary', '35,000', '30 days'])
        ->assertSee(['Supporting documents for the salary', 'Salary Slip', "Sent with the salary of offer {$approval->offer->offer_code}."])
        ->assertSee(['Interview feedback', 'Strong on itineraries', 'Proposed net pay: ₹38,000 a month'])
        ->assertSee(['Information form', 'Ramesh Verma', 'B.Com', 'XXXX XXXX XXXX', 'are masked'])
        ->assertDontSee(['9876543210', '7058']);
});

test('the approver opens the papers and the masked resume, and somebody the salary did not come to opens neither', function (): void {
    $resume = "tenants/{$this->tenant->id}/resumes/asha-verma.pdf";
    Storage::disk('local')->put($resume, '%PDF-1.4 the original');
    Storage::disk('local')->put(MaskedResumes::copyPath($resume), '%PDF-1.4 the copy');
    $this->candidate->update(['resume_path' => $resume]);
    proofsLevel();
    $approval = app(OfferService::class)->propose(proofsTerms(), $this->recruiter, null, [['document_type' => DocumentType::SalarySlip->value, 'file' => proofsPdf()]])->latestSalaryApproval();
    $slip = CandidateDocument::query()->sole();

    actingAs($this->finance);
    $this->get(OpenFileAction::url($slip->file_path))->assertOk();
    $this->get(InterviewResumeController::url($approval))->assertOk()->assertStreamedContent('%PDF-1.4 the copy');
    expect(AuditLog::query()->where('action', 'masked_resume_opened')->sole()->auditable_type)->toBe((new SalaryApproval)->getMorphClass());

    actingAs(staffMember('employee'));
    $this->get(OpenFileAction::url($slip->file_path))->assertNotFound();
    $this->get(InterviewResumeController::url($approval))->assertNotFound();
});

test('the proofs of pay stay in RMS whatever HumIQ is set to receive', function (): void {
    config(['humiq.documents.types' => ['id_proof', 'salary_slip', 'bank_statement', 'previous_offer_letter', 'other_pay_proof']]);

    expect(HumiqDocuments::types())->toBe(['id_proof']);
});
