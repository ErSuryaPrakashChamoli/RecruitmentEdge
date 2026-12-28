<?php

use App\Enums\DocumentationStatus;
use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\JoiningStatus;
use App\Filament\Resources\CandidateJoinings\Pages\OnboardingDetails;
use App\Filament\Resources\CandidateJoinings\RelationManagers\DocumentsRelationManager;
use App\Models\CandidateApplication;
use App\Models\CandidateDocument;
use App\Models\CandidateJoining;
use App\Models\CandidateOnboardingDetail;
use App\Models\CandidatePortalAccount;
use App\Services\CandidateOnboardingService;
use App\Services\DocumentSorting;
use App\Services\PdfPages;
use Barryvdh\DomPDF\Facade\Pdf;
use Database\Factories\CandidateOnboardingDetailFactory;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

/*
 * Owner's requirement (2026-12-28): candidates sent every paper as "Resume", often in one PDF. The recruiter files each
 * under what it is, sees what is missing, and does not wait for a Submit once everything is in.
 */
beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    Mail::fake();
    Storage::fake('local');
    $this->user = staffMember('chro');
    actingAs($this->user);
    $application = CandidateApplication::factory()->create(['recruiter_id' => $this->user->employee_id]);
    $this->candidate = $application->candidate;
    $this->joining = CandidateJoining::factory()->withAcceptedOffer()->create(['candidate_application_id' => $application->id, 'status' => JoiningStatus::Expected]);
    CandidateOnboardingDetail::factory()->blank()->requested()->create(['candidate_id' => $this->candidate->id]);
    app(CandidateOnboardingService::class)->save($this->candidate->fresh(), CandidateOnboardingDetailFactory::complete());
});

function sentAsResume(string $name = 'papers.pdf', ?string $contents = null): CandidateDocument
{
    Storage::disk('local')->put("sent/{$name}", $contents ?? 'the papers');

    return CandidateDocument::factory()->create([
        'candidate_id' => test()->candidate->id, 'candidate_joining_id' => test()->joining->id,
        'document_type' => DocumentType::Resume, 'file_path' => "sent/{$name}", 'original_name' => $name, 'status' => DocumentStatus::Submitted,
    ]);
}

test('one file with every paper is sorted into its documents, after which it is the recruiter\'s turn', function (): void {
    $sent = sentAsResume();
    $needed = [DocumentType::IdProof, DocumentType::AddressProof, DocumentType::EducationCertificate, DocumentType::ExperienceLetter];
    $table = fn () => Livewire::test(DocumentsRelationManager::class, ['ownerRecord' => $this->joining->fresh(), 'pageClass' => OnboardingDetails::class]);

    expect($this->joining->fresh()->documentationStatus())->toBe(DocumentationStatus::Waiting);
    $table()->assertSee(['Still missing:', 'Sort documents', 'papers.pdf'])
        ->callAction(TestAction::make('sortDocument')->table($sent), ['parts' => array_map(fn (DocumentType $type): array => ['document_type' => $type->value], $needed)])
        ->assertNotified('Sorted into 4 documents');

    expect($this->joining->fresh()->documentationStatus())->toBe(DocumentationStatus::ToVerify)
        ->and(CandidateDocument::query()->whereNull('sorted_at')->orderBy('id')->pluck('document_type')->all())->toBe($needed)
        ->and($sent->fresh())->document_type->toBe(DocumentType::Other)->sorted_at->not->toBeNull();
    $table()->assertDontSee('Still missing:')
        ->assertActionHidden(TestAction::make('sortDocument')->table($sent))
        ->assertActionHidden(TestAction::make('verify')->table($sent));
});

test('the documents are listed by what they prove, in the order of review, the newest first within each', function (): void {
    $types = [DocumentType::Other, DocumentType::ExperienceLetter, DocumentType::IdProof, DocumentType::Resume, DocumentType::IdProof, DocumentType::AddressProof];
    $documents = array_map(fn (DocumentType $type): CandidateDocument => CandidateDocument::factory()->create(['candidate_id' => $this->candidate->id, 'candidate_joining_id' => $this->joining->id, 'document_type' => $type]), $types);

    Livewire::test(DocumentsRelationManager::class, ['ownerRecord' => $this->joining, 'pageClass' => OnboardingDetails::class])
        ->assertCanSeeTableRecords(array_map(fn (int $n): CandidateDocument => $documents[$n], [4, 2, 5, 1, 3, 0]), inOrder: true);
});

test('a file that is one other document only changes its type and is checked again', function (): void {
    $sent = sentAsResume();
    $sent->update(['status' => DocumentStatus::Verified, 'verified_at' => now(), 'verified_by' => $this->user->id]);

    app(DocumentSorting::class)->sort($sent, $this->user, [['document_type' => 'id_proof']]);

    expect(CandidateDocument::query()->sole())->document_type->toBe(DocumentType::IdProof)->status->toBe(DocumentStatus::Submitted)->verified_at->toBeNull();
});

test('the pages of a PDF become a document of their own', function (): void {
    $sent = sentAsResume(contents: Pdf::loadHTML('<p>one</p><div style="page-break-before: always">two</div><div style="page-break-before: always">three</div>')->output());
    $sorting = app(DocumentSorting::class);

    expect(fn () => $sorting->sort($sent, $this->user, [['document_type' => 'id_proof', 'from' => 7, 'to' => 9]]))->toThrow(DomainException::class, 'could not be read')
        ->and(CandidateDocument::query()->count())->toBe(1);

    $sorted = $sorting->sort($sent->fresh(), $this->user, [['document_type' => 'id_proof', 'from' => 2, 'to' => 3]])->sole();

    expect(preg_match_all('~/Type\s*/Page\b~', Storage::disk('local')->get($sorted->file_path)))->toBe(2)
        ->and($sorted->remarks)->toContain('pages 2 to 3')
        ->and($sorting->sort($sent = sentAsResume('again.pdf', Storage::disk('local')->get($sent->file_path)), $this->user, [['document_type' => 'id_proof', 'from' => 2]])->sole()->remarks)->toContain('page 2.');
})->skip(fn (): bool => PdfPages::ghostscript() === null, 'Ghostscript is not installed');

test('parts that make no sense are refused', function (string $file, array $parts, string $why): void {
    expect(fn () => app(DocumentSorting::class)->sort(sentAsResume($file), $this->user, $parts))->toThrow(DomainException::class, $why);
})->with([
    'nothing' => ['a.pdf', [], 'which documents'],
    'no type' => ['a.pdf', [['document_type' => null]], 'what each document is'],
    'pages the wrong way round' => ['a.pdf', [['document_type' => 'id_proof', 'from' => 3, 'to' => 1]], 'before the first'],
    'pages of a photo' => ['a.jpg', [['document_type' => 'id_proof', 'from' => 1]], 'for a PDF only'],
]);

test('somebody who may not change the document may not sort it', function (): void {
    $sent = sentAsResume();

    expect(fn () => app(DocumentSorting::class)->sort($sent, staffMember('recruiter'), [['document_type' => 'id_proof']]))->toThrow(DomainException::class, 'cannot be sorted')
        ->and($sent->fresh()->document_type)->toBe(DocumentType::Resume);
});

describe('the candidate\'s page', function (): void {
    beforeEach(function (): void {
        auth()->logout();
        actingAs(CandidatePortalAccount::factory()->create(['candidate_id' => $this->candidate->id]), 'candidate');
    });

    test('has a place for each document, and takes both sides of a card at once', function (): void {
        $this->get(route('portal.preboarding.show'))->assertOk()->assertSeeInOrder(['ID proof', 'Address proof', 'Education certificates', 'Experience or relieving letter', 'Updated resume']);

        $this->post(route('portal.documents.store'), ['document_type' => 'id_proof', 'files' => [UploadedFile::fake()->create('front.jpg', 20, 'image/jpeg'), UploadedFile::fake()->create('back.jpg', 20, 'image/jpeg')]])
            ->assertSessionHasNoErrors();

        expect(CandidateDocument::query()->orderBy('id')->pluck('original_name')->all())->toBe(['front.jpg', 'back.jpg'])
            ->and(CandidateDocument::query()->where('document_type', DocumentType::IdProof)->count())->toBe(2);
        $this->get(route('portal.preboarding.show'))->assertSee(['front.jpg', 'back.jpg']);
    });

    test('refuses an upload without a file, without a type, or with too many files', function (array $data, string $field): void {
        $this->post(route('portal.documents.store'), $data)->assertSessionHasErrors($field);

        expect(CandidateDocument::query()->count())->toBe(0);
    })->with([
        'no file' => [['document_type' => 'id_proof'], 'files'],
        'no type' => [fn () => ['files' => [UploadedFile::fake()->create('a.pdf', 20, 'application/pdf')]], 'document_type'],
        'six files' => [fn () => ['document_type' => 'id_proof', 'files' => array_fill(0, 6, UploadedFile::fake()->create('a.pdf', 20, 'application/pdf'))], 'files'],
        'a program' => [fn () => ['document_type' => 'id_proof', 'files' => [UploadedFile::fake()->create('a.exe', 20)]], 'files.0'],
    ]);
});
