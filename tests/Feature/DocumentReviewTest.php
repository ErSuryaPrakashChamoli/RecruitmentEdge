<?php

use App\Enums\DocumentationStatus;
use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\JoiningStatus;
use App\Filament\Resources\CandidateJoinings\Pages\OnboardingDetails;
use App\Filament\Resources\CandidateJoinings\RelationManagers\DocumentsRelationManager;
use App\Http\Controllers\CandidateDocumentsZipController;
use App\Http\Controllers\PrivateFileController;
use App\Mail\CandidatePreboardingLink;
use App\Models\AuditLog;
use App\Models\CandidateApplication;
use App\Models\CandidateDocument;
use App\Models\CandidateJoining;
use App\Models\CandidateOnboardingDetail;
use App\Models\CandidatePortalAccount;
use App\Services\CandidateOnboardingService;
use App\Services\CandidatePortalService;
use App\Services\JoiningSteps;
use App\Services\JoiningVerificationService;
use Database\Factories\CandidateOnboardingDetailFactory;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

/*
 * Owner's requirement (2026-12-30): the recruiter views or downloads each document, verifies it or keeps it to be sent back,
 * and once all are checked sends the wrong ones back together. Only those are collected again.
 */
beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    Mail::fake();
    Storage::fake('local');
    PrivateFileController::registerTemporaryUrls();
    $this->user = staffMember('chro');
    actingAs($this->user);
    $application = CandidateApplication::factory()->create(['recruiter_id' => $this->user->employee_id]);
    $this->candidate = $application->candidate;
    $this->candidate->update(['full_name' => 'Asha Verma']);
    $this->joining = CandidateJoining::factory()->withAcceptedOffer()->create(['candidate_application_id' => $application->id, 'status' => JoiningStatus::Confirmed]);
    $this->account = CandidatePortalAccount::factory()->create(['candidate_id' => $this->candidate->id]);
    CandidateOnboardingDetail::factory()->blank()->requested()->create(['candidate_id' => $this->candidate->id]);
    app(CandidateOnboardingService::class)->save($this->candidate->fresh(), CandidateOnboardingDetailFactory::complete());

    foreach ([DocumentType::IdProof, DocumentType::AddressProof, DocumentType::EducationCertificate, DocumentType::ExperienceLetter] as $type) {
        documentForReview($type);
    }

    // What the candidate sends from here on is newer than what was sent back.
    $this->travel(1)->minutes();
});

function documentForReview(DocumentType $type, ?string $file = null): CandidateDocument
{
    $path = 'candidate-documents/'.($file ?? $type->value.'.pdf');
    Storage::disk('local')->put($path, "%PDF {$path}");

    return CandidateDocument::factory()->create([
        'candidate_id' => test()->candidate->id, 'candidate_joining_id' => test()->joining->id,
        'document_type' => $type, 'file_path' => $path, 'status' => DocumentStatus::Submitted,
    ]);
}

function reviewedDocument(DocumentType $type): CandidateDocument
{
    return CandidateDocument::query()->where('document_type', $type)->orderBy('id')->firstOrFail();
}

function documentReviewTable(): Testable
{
    return Livewire::test(DocumentsRelationManager::class, ['ownerRecord' => test()->joining->fresh(), 'pageClass' => OnboardingDetails::class]);
}

function sendBackForReview(DocumentType ...$types): void
{
    $verification = app(JoiningVerificationService::class);

    foreach ($types as $type) {
        $verification->keepToSendBack(reviewedDocument($type), test()->user, "Wrong {$type->label()}");
    }

    $verification->sendBack(test()->candidate->fresh(), test()->user);
}

test('wrong documents are kept without a word to the candidate, then sent back together in one email', function (): void {
    [$id, $address, $education, $experience] = CandidateDocument::query()->orderBy('id')->get()->all();
    documentForReview(DocumentType::SalarySlip);

    documentReviewTable()
        ->assertActionHidden(TestAction::make('sendBack')->table())
        ->callAction(TestAction::make('verify')->table($id))
        ->callAction(TestAction::make('notCorrect')->table($address), ['reason' => 'The bill is too old'])
        ->callAction(TestAction::make('notCorrect')->table($experience), ['reason' => 'The last page is missing'])
        ->assertActionHasLabel(TestAction::make('sendBack')->table(), 'Send back 2 documents')
        ->mountAction(TestAction::make('sendBack')->table())
        ->assertMountedActionModalSee(['Address Proof: The bill is too old', 'Experience Letter: The last page is missing', '2 other documents are not checked yet.']);

    Mail::assertNothingQueued();
    expect($address->fresh())->status->toBe(DocumentStatus::Submitted)->rejection_reason->toBeNull();

    documentReviewTable()->callAction(TestAction::make('sendBack')->table())->assertNotified('2 documents sent back');

    Mail::queued(CandidatePreboardingLink::class)->sole()
        ->assertSeeInHtml('Address Proof: The bill is too old')->assertSeeInHtml('Experience Letter: The last page is missing')
        ->assertDontSeeInHtml('ID Proof')->assertDontSeeInHtml('Education Certificate');
    documentReviewTable()->assertSee('Waiting for a new copy: Address Proof, Experience Letter.')->assertDontSee('Still missing:');
    expect($address->fresh())->status->toBe(DocumentStatus::Rejected)->rejection_reason->toBe('The bill is too old')->send_back_reason->toBeNull()
        ->and($id->fresh()->status)->toBe(DocumentStatus::Verified)
        ->and($education->fresh()->status)->toBe(DocumentStatus::Submitted)
        ->and($this->joining->fresh()->documentationStatus())->toBe(DocumentationStatus::Waiting);
});

test('a document found right after all is no longer sent back', function (): void {
    $document = reviewedDocument(DocumentType::IdProof);

    documentReviewTable()
        ->callAction(TestAction::make('notCorrect')->table($document), ['reason' => 'Blurred'])
        ->callAction(TestAction::make('verify')->table($document))
        ->assertActionHidden(TestAction::make('sendBack')->table());

    expect($document->fresh())->status->toBe(DocumentStatus::Verified)->send_back_reason->toBeNull();
});

test('another document of the same kind does not stand in for the one sent back: the joining waits for the new copy', function (): void {
    documentForReview(DocumentType::EducationCertificate, 'second.pdf');
    $this->travel(1)->minutes();
    sendBackForReview(DocumentType::EducationCertificate);
    $verification = app(JoiningVerificationService::class);
    CandidateDocument::query()->where('status', DocumentStatus::Submitted)->get()->each(fn (CandidateDocument $document) => $verification->verifyDocument($document, $this->user));
    $verification->verifyDetails($this->joining->fresh(), $this->user);
    $steps = fn (): string => implode(' ', app(JoiningSteps::class)->beforeJoining($this->joining->fresh()));

    expect($steps())->toContain('Waiting for a new copy: Education Certificate.')
        ->and($this->joining->fresh()->documents_status)->not->toBe(DocumentStatus::Verified);

    auth()->logout();
    actingAs($this->account, 'candidate');
    $this->get(route('portal.preboarding.show'))->assertOk()->assertSee('Education Certificate: Wrong Education Certificate')->assertSee('Upload a new copy');
    $this->post(route('portal.preboarding.submit'))->assertSessionHasErrors(['preboarding' => 'Still needed — a new copy of: Education Certificate.']);

    app(CandidatePortalService::class)->uploadDocument($this->account, UploadedFile::fake()->create('new.pdf', 20, 'application/pdf'), DocumentType::EducationCertificate);
    $this->post(route('portal.preboarding.submit'))->assertSessionHasNoErrors();

    expect($steps())->toContain('Not verified yet: Education Certificate.')->not->toContain('Waiting for a new copy');

    $verification->verifyDocument(CandidateDocument::query()->latest('id')->firstOrFail(), $this->user);

    expect($steps())->not->toContain('Education Certificate')
        ->and($this->joining->fresh()->documents_status)->toBe(DocumentStatus::Verified);
});

test('a new copy counts when it comes in through the one place its kind has on the form', function (DocumentType $sentBack, DocumentType $place): void {
    documentForReview($sentBack, 'wrong.pdf');
    sendBackForReview($sentBack);
    $onboarding = app(CandidateOnboardingService::class);

    expect($onboarding->awaitedCopies($this->candidate))->toBe([$sentBack])
        ->and(collect($onboarding->documentPlaces($this->candidate))->where('again', true)->pluck('type')->all())->toBe([$place]);

    app(CandidatePortalService::class)->uploadDocument($this->account, UploadedFile::fake()->create('new.pdf', 20, 'application/pdf'), $place);

    expect($onboarding->awaitedCopies($this->candidate))->toBe([])
        ->and($onboarding->corrections($this->candidate))->toBe([]);
})->with([
    'photo ID' => [DocumentType::PhotoId, DocumentType::IdProof],
    'relieving letter' => [DocumentType::RelievingLetter, DocumentType::ExperienceLetter],
    'bank statement, which does not go to HumIQ' => [DocumentType::BankStatement, DocumentType::SalarySlip],
]);

test('each document is saved under the candidate\'s name and what it is, and opened as before', function (): void {
    $document = reviewedDocument(DocumentType::ExperienceLetter);

    expect($document->downloadName())->toBe('Asha Verma - Experience Letter.pdf');
    documentReviewTable()
        ->assertActionHasLabel(TestAction::make('openFile')->table($document), 'View')
        ->assertActionVisible(TestAction::make('downloadFile')->table($document));

    $url = Storage::disk('local')->temporaryUrl($document->file_path, now()->addMinutes(5), ['download' => $document->downloadName()]);
    expect($this->get($url)->assertOk()->headers->get('Content-Disposition'))->toBe('attachment; filename="Asha Verma - Experience Letter.pdf"')
        ->and($this->get(Storage::disk('local')->temporaryUrl($document->file_path, now()->addMinutes(5)))->headers->get('Content-Disposition'))->toStartWith('inline');
});

describe('all documents in one ZIP', function (): void {
    test('hold a folder for each kind, without a file already sorted, and every document is audited', function (): void {
        documentForReview(DocumentType::EducationCertificate, 'second.pdf');
        documentForReview(DocumentType::Other, 'sorted.pdf')->update(['sorted_at' => now()]);
        documentReviewTable()->assertActionVisible(TestAction::make('downloadAll')->table());

        $response = $this->get(CandidateDocumentsZipController::url($this->candidate))->assertOk()->assertDownload('Asha Verma - documents.zip');
        $zip = new ZipArchive;
        $zip->open($response->baseResponse->getFile()->getPathname());
        $names = array_map(fn (int $index): string => $zip->getNameIndex($index), range(0, $zip->numFiles - 1));

        expect($names)->toBe([
            'ID proof/ID Proof.pdf', 'Address proof/Address Proof.pdf', 'Education certificates/Education Certificate.pdf',
            'Experience or relieving letter/Experience Letter.pdf', 'Education certificates/Education Certificate 2.pdf',
        ])
            ->and($zip->getFromName('Education certificates/Education Certificate 2.pdf'))->toBe('%PDF candidate-documents/second.pdf')
            ->and(AuditLog::query()->where('action', 'private_file_downloaded')->count())->toBe(5);
        $zip->close();
        unlink($response->baseResponse->getFile()->getPathname());
    });

    test('open only for the person the link was made for, with only what they may see', function (): void {
        $url = CandidateDocumentsZipController::url($this->candidate);
        $stranger = staffMember('recruiter');

        $this->actingAs($stranger)->get($url)->assertForbidden();
        $this->actingAs($stranger)->get(CandidateDocumentsZipController::url($this->candidate))->assertNotFound();
        $this->actingAs($this->user)->get(str_replace("candidate={$this->candidate->id}", 'candidate=999', $url))->assertForbidden();

        expect(AuditLog::query()->where('action', 'private_file_downloaded')->exists())->toBeFalse();
    });
});
