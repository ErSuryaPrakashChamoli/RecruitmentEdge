<?php

use App\Enums\OfferStatus;
use App\Enums\TemplateLibraryCategory;
use App\Filament\Resources\OfferLetterTemplates\Pages\EditOfferLetterTemplate;
use App\Filament\Resources\Offers\Pages\EditOffer;
use App\Filament\Resources\Offers\Pages\ListOffers;
use App\Filament\Resources\SigningAuthorities\Pages\ManageSigningAuthorities;
use App\Filament\Resources\SigningAuthorities\SigningAuthorityResource;
use App\Http\Controllers\PrivateFileController;
use App\Jobs\ConvertOfferLetterJob;
use App\Models\AuditLog;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\Offer;
use App\Models\OfferLetterConversion;
use App\Models\OfferLetterTemplate;
use App\Models\SalaryStructure;
use App\Models\SigningAuthority;
use App\Models\User;
use App\Services\OfferLetterDetails;
use App\Services\OfferLetterIssuanceService;
use App\Services\OfferLetterRenderer;
use App\Services\OfferService;
use App\Services\Salary\OfferSalary;
use App\Services\SignaturePicture;
use App\Services\TemplateLibrary\TemplateLibraryService;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

/*
 * Who signs offer letters for the company (owner, 2026-12-21): a list of people with their designation and signature, one,
 * two or more of them on a letter, and their signatures in the letter that is sent.
 */

beforeEach(function (): void {
    Storage::fake('local');
    PrivateFileController::registerTemporaryUrls();
    $this->seed(RolePermissionSeeder::class);

    $this->user = User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('chro');
    actingAs($this->user);

    $this->meera = SigningAuthority::factory()->signed()->create(['name' => 'Meera Joshi', 'designation' => 'Head of HR']);
    $this->ravi = SigningAuthority::factory()->signed()->create(['name' => 'Ravi Kumar', 'designation' => 'Director']);
    $this->letters = app(OfferLetterRenderer::class);
    $this->details = app(OfferLetterDetails::class);
    $this->offers = app(OfferService::class);
});

const PLACE_TO_SIGN = '<p>Welcome.</p><p><span data-type="mergeTag" data-id="signatures"></span></p><p>See you soon.</p>';

/**
 * @param  array<int, SigningAuthority>  $people  who usually sign it, in their order
 */
function letterSignedBy(array $people, string $body = PLACE_TO_SIGN, ?int $signatures = null): OfferLetterTemplate
{
    return OfferLetterTemplate::factory()->create([
        'body' => $body,
        'company_signatures' => $signatures ?? count($people),
        'letter_details' => array_combine(OfferLetterDetails::signatures(count($people)), array_map(fn (SigningAuthority $person): int => $person->id, $people)),
    ]);
}

/**
 * @param  array<string, mixed>  $with
 */
function offerToSign(OfferLetterTemplate $letter, array $with = []): Offer
{
    SalaryStructure::query()->where('is_default', true)->exists() || SalaryStructure::factory()->default()->create();
    $offer = Offer::factory()->create([
        'candidate_application_id' => CandidateApplication::factory()->create()->id,
        'status' => OfferStatus::Initiated,
        'offered_ctc' => 600000,
        'offer_letter_template_id' => $letter->id,
        ...$with,
    ]);
    $offer->forceFill(['salary_breakup' => app(OfferSalary::class)->workOut($offer->only(OfferSalary::DEPENDS_ON), $offer->candidateApplication)->toArray()])->save();

    return $offer->fresh();
}

/**
 * A picture with this drawn on white paper: x, y, width and height of a dark box.
 *
 * @param  array{int, int, int, int}|null  $ink
 */
function photoOfSignature(int $width, int $height, ?array $ink, string $name = 'signature.png'): UploadedFile
{
    $photo = imagecreatetruecolor($width, $height);
    imagefill($photo, 0, 0, imagecolorallocate($photo, 244, 243, 240));

    if ($ink !== null) {
        imagefilledrectangle($photo, $ink[0], $ink[1], $ink[0] + $ink[2], $ink[1] + $ink[3], imagecolorallocate($photo, 20, 30, 90));
    }

    ob_start();
    str_ends_with($name, '.png') ? imagepng($photo) : imagejpeg($photo);

    return UploadedFile::fake()->createWithContent($name, (string) ob_get_clean());
}

/** The Word letter's text and the pictures in it, other than its watermark's. */
function filledWordLetter(string $contents): array
{
    $path = tempnam(sys_get_temp_dir(), 'word');
    file_put_contents($path, $contents);
    $file = new ZipArchive;
    $file->open($path);
    $xml = (string) $file->getFromName('word/document.xml');
    $pictures = array_filter(array_map(fn (int $index): string => (string) $file->getNameIndex($index), range(0, $file->numFiles - 1)), fn (string $name): bool => str_starts_with($name, 'word/media/') && $name !== 'word/media/rms-watermark.png');
    $file->close();
    unlink($path);

    return ['xml' => $xml, 'words' => (string) preg_replace('/\s+/u', ' ', strip_tags(str_replace('<', ' <', $xml))), 'pictures' => count($pictures)];
}

describe('the list', function (): void {
    test('is kept by whoever manages the offer letters, and by nobody else', function (): void {
        get(SigningAuthorityResource::getUrl('index'))->assertOk()->assertSee('Meera Joshi')->assertSee('Head of HR');

        actingAs(User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('recruiter'));

        get(SigningAuthorityResource::getUrl('index'))->assertForbidden();
    });

    test('a person is added with name, designation and signature', function (): void {
        Livewire::test(ManageSigningAuthorities::class)
            ->callAction('create', ['name' => 'anita rao', 'designation' => 'Managing Director', 'signature_path' => null])
            ->assertHasFormErrors(['signature_path' => 'required'])
            ->fillForm(['signature_path' => [photoOfSignature(1600, 1200, [400, 500, 800, 200])]])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $anita = SigningAuthority::query()->where('name', 'Anita Rao')->sole();

        expect($anita)->designation->toBe('Managing Director')->is_active->toBeTrue()->canSign()->toBeTrue()
            ->and($anita->signature_path)->toStartWith("tenants/{$this->tenant->id}/signing-authorities/");
        Storage::disk('local')->assertExists($anita->signature_path);
    });

    test('a picture without a signature is refused', function (): void {
        Livewire::test(ManageSigningAuthorities::class)
            ->callAction('create', ['name' => 'Anita Rao', 'designation' => 'Managing Director', 'signature_path' => photoOfSignature(600, 400, null)])
            ->assertHasFormErrors(['signature_path'])
            ->assertMountedActionModalSee('No signature can be seen in that picture');

        expect(SigningAuthority::query()->count())->toBe(2);
    });

    test('nobody is deleted, and a deactivated person cannot be chosen any more', function (): void {
        $letter = letterSignedBy([$this->meera]);

        Livewire::test(ManageSigningAuthorities::class)
            ->assertTableColumnStateSet('letters', [$letter->name], $this->meera)
            ->mountAction(TestAction::make('deactivateSigningAuthority')->table($this->meera))
            ->assertMountedActionModalSee("Choose somebody else in \"{$letter->name}\"")
            ->callMountedAction();

        expect($this->meera->fresh()->is_active)->toBeFalse()
            ->and(SigningAuthority::options())->toBe([$this->ravi->id => 'Ravi Kumar, Director'])
            ->and($this->user->can('delete', $this->ravi))->toBeFalse()
            ->and(fn () => $this->ravi->delete())->toThrow(DomainException::class);
    });

    test('a new signature takes the place of the old one', function (): void {
        $old = $this->meera->signature_path;

        Livewire::test(ManageSigningAuthorities::class)
            ->mountAction(TestAction::make('edit')->table($this->meera))
            ->fillForm(['signature_path' => []])
            ->fillForm(['signature_path' => [photoOfSignature(900, 400, [100, 100, 500, 150])]])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        expect($this->meera->fresh()->signature_path)->not->toBe($old);
        Storage::disk('local')->assertMissing($old)->assertExists($this->meera->fresh()->signature_path);
    });

    test('the picture opens only for whoever manages the offer letters', function (): void {
        $link = fn (): string => PrivateFileController::temporaryUrl($this->meera->signature_path, now()->addMinutes(5));

        get($link())->assertOk();

        actingAs(User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('recruiter'));

        get($link())->assertNotFound();
    });
});

test('the paper around a signature is cut away and a large photo made small', function (string $name): void {
    $photo = photoOfSignature(3000, 2000, [600, 900, 1800, 400], $name);
    $signature = imagecreatefromstring(SignaturePicture::prepare($photo->getRealPath()));
    $corner = imagecolorsforindex($signature, imagecolorat($signature, 0, 0));

    // Four and a half times as wide as high, as it was drawn, on white and not on the grey of the photo.
    expect(imagesx($signature) / imagesy($signature))->toBeGreaterThan(4.2)->toBeLessThan(4.7)
        ->and(imagesx($signature))->toBeLessThanOrEqual(900)
        ->and($corner)->toMatchArray(['red' => 255, 'green' => 255, 'blue' => 255]);
})->with(['signature.png', 'signature.jpg']);

describe('on the letter', function (): void {
    test('one, two or more people sign, each with name and designation', function (int $count): void {
        $people = SigningAuthority::factory()->signed()->count($count)->create()->all();
        $offer = offerToSign(letterSignedBy($people));
        $html = (string) $this->letters->renderBody($offer, signed: true);

        expect($this->details->missing($offer))->toBe([])
            ->and(substr_count($html, 'Authorised signatory'))->toBe($count)
            ->and(substr_count($html, 'data:image/png;base64,'))->toBe($count)
            ->and(substr_count($html, 'Candidate signature'))->toBe(1);

        foreach ($people as $person) {
            expect($html)->toContain('Name: '.e($person->name), 'Designation: '.e($person->designation));
        }

        // They stand where the letter has its place to sign.
        expect(strpos($html, 'Candidate signature'))->toBeLessThan(strpos($html, 'See you soon.'))
            ->and($this->letters->pdf($offer, signed: true))->toStartWith('%PDF');
    })->with([1, 2, 3, 4]);

    test('a draft shows who will sign, without their signature', function (): void {
        $offer = offerToSign(letterSignedBy([$this->meera, $this->ravi]));

        expect((string) $this->letters->renderBody($offer))->toContain('Meera Joshi', 'Ravi Kumar')->not->toContain('data:image');
    });

    test('a letter without a place to sign has the signatures at its end', function (): void {
        $offer = offerToSign(letterSignedBy([$this->meera, $this->ravi], '<p>Welcome.</p>'));
        $html = (string) $this->letters->renderBody($offer, signed: true);

        expect(substr_count($html, 'data:image/png;base64,'))->toBe(2)
            ->and(strpos($html, 'Ravi Kumar'))->toBeGreaterThan(strpos($html, 'Welcome.'))
            // Before the salary breakup, which starts a page of its own; and it asks for the candidate's signature itself.
            ->toBeLessThan(strpos($html, 'Salary breakup'))
            ->and($html)->not->toContain('Candidate signature');
    });

    test('a letter that says nothing about signatures stays as it was', function (): void {
        $offer = offerToSign(OfferLetterTemplate::factory()->create(['body' => '<p>Welcome.</p>']));

        expect($this->letters->signatoriesOf($offer))->toBe([])
            ->and((string) $this->letters->renderBody($offer, signed: true))->not->toContain('Authorised signatory');
    });

    test('a Word letter carries them too', function (string $text, bool $atTheEnd): void {
        $word = new PhpWord;
        $section = $word->addSection();
        $section->addText('Dear ${candidate_name},');
        $section->addText($text);
        $letter = OfferLetterTemplate::factory()->word()->create(['company_signatures' => 2, 'letter_details' => ['signatory_1' => $this->meera->id, 'signatory_2' => $this->ravi->id]]);
        IOFactory::createWriter($word, 'Word2007')->save($letter->absoluteFilePath());
        $offer = offerToSign($letter);
        $filled = function (bool $signed) use ($letter, $offer): array {
            $path = $this->letters->fillWordTemplate($letter, $offer, $signed);

            return tap(filledWordLetter((string) file_get_contents($path)), fn () => unlink($path));
        };

        expect(simplexml_load_string($filled(true)['xml']))->not->toBeFalse()
            ->and($filled(true))->pictures->toBe(2)->words->toContain('Name: Meera Joshi', 'Designation: Director')->not->toContain('${')
            ->and($filled(false))->pictures->toBe(0)->words->toContain('Name: Meera Joshi')->not->toContain('${')
            ->and(str_contains($filled(true)['words'], 'Candidate signature'))->toBe(! $atTheEnd);
    })->with([
        'where its placeholder stands' => ['${signatures}', false],
        'at its end' => ['Yours sincerely', true],
    ]);

    test('every ready-made letter has a place to sign', function (): void {
        $library = app(TemplateLibraryService::class);

        foreach (['full_employment', 'full_time', 'internship', 'fixed_term', 'campus'] as $key) {
            $library->add($this->user, TemplateLibraryCategory::OfferLetters, $key);
        }

        $added = OfferLetterTemplate::query()->where('company_signatures', 1)->get();

        expect($added)->toHaveCount(5)
            ->and($added->every(fn (OfferLetterTemplate $letter): bool => $this->details->hasPlaceToSign($letter)))->toBeTrue();
    });
});

describe('releasing', function (): void {
    test('the letter that is sent carries the signatures, and the audit log says whose', function (): void {
        $letter = letterSignedBy([$this->meera, $this->ravi]);
        $letter->update(['watermark' => false]);
        $offer = offerToSign($letter);
        $this->offers->moveTo($offer, OfferStatus::Released, $this->user->employee);
        $sent = app(OfferLetterIssuanceService::class)->pdfFor($offer->fresh());

        expect($sent['issued'])->not->toBeNull()
            ->and(substr_count($sent['pdf'], '/Subtype /Image'))->toBe(2)
            ->and(substr_count($this->letters->pdf($offer->fresh()), '/Subtype /Image'))->toBe(0)
            ->and(AuditLog::query()->where('action', 'offer_letter_signed')->sole()->getAttribute('changes'))->toEqual(['revision' => 1, 'signed_by' => ['Meera Joshi, Head of HR', 'Ravi Kumar, Director']]);
    });

    test('a Word letter waits for its PDF with the signatures already in it', function (): void {
        Queue::fake([ConvertOfferLetterJob::class]);
        $word = new PhpWord;
        $word->addSection()->addText('${signatures}');
        $letter = OfferLetterTemplate::factory()->word()->create(['company_signatures' => 1, 'letter_details' => ['signatory_1' => $this->meera->id]]);
        IOFactory::createWriter($word, 'Word2007')->save($letter->absoluteFilePath());
        $offer = offerToSign($letter);
        $this->offers->moveTo($offer, OfferStatus::Released, $this->user->employee);

        $waiting = OfferLetterConversion::query()->where('offer_id', $offer->id)->sole();

        expect(filledWordLetter((string) Storage::disk('local')->get($waiting->document_path)))->pictures->toBe(1)->words->toContain('Meera Joshi');
    });

    test('is refused while somebody who has to sign is missing', function (Closure $unready, array $missing): void {
        $offer = offerToSign(letterSignedBy([$this->meera, $this->ravi], signatures: 2));
        $unready($offer);

        expect($this->details->missing($offer->fresh()))->toBe($missing)
            ->and(fn () => $this->offers->moveTo($offer->fresh(), OfferStatus::Released, $this->user->employee))->toThrow(DomainException::class, 'still has blanks: '.implode(' and ', $missing).'.');
    })->with([
        'deactivated since' => [fn () => test()->ravi->update(['is_active' => false]), ['Signed by (2nd)']],
        'no signature on file' => [fn () => Storage::disk('local')->delete(test()->meera->signature_path), ['Signed by']],
        'the same person twice' => [fn (Offer $offer) => $offer->forceFill(['letter_details' => ['signatory_1' => test()->ravi->id]])->save(), ['Signed by (2nd)']],
        'one more signature than people' => [fn (Offer $offer) => $offer->offerLetterTemplate->update(['company_signatures' => 3]), ['Signed by (3rd)']],
    ]);

    test('the dialog says who signs', function (): void {
        Livewire::test(ListOffers::class)
            ->mountAction(TestAction::make('releaseOffer')->table(offerToSign(letterSignedBy([$this->meera, $this->ravi]))))
            ->assertMountedActionModalSee('Meera Joshi, Head of HR')
            ->assertMountedActionModalSee('Ravi Kumar, Director')
            ->assertMountedActionModalSee('The letter goes out with their signature.');
    });
});

describe('the forms', function (): void {
    test('the letter says how many people sign, and asks for that many', function (): void {
        $letter = letterSignedBy([$this->meera]);

        Livewire::test(EditOfferLetterTemplate::class, ['record' => $letter->id])
            ->assertFormFieldVisible('letter_details.signatory_1')
            ->assertFormFieldHidden('letter_details.signatory_2')
            ->fillForm(['company_signatures' => 2])
            ->assertFormFieldVisible('letter_details.signatory_2')
            ->assertFormFieldHidden('letter_details.signatory_3')
            ->fillForm(['letter_details' => ['signatory_2' => $this->meera->id]])
            ->call('save')
            ->assertHasFormErrors(['letter_details.signatory_2'])
            ->fillForm(['letter_details' => ['signatory_2' => $this->ravi->id]])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($letter->fresh())->company_signatures->toBe(2)->usualSigners()->toBe([$this->meera->id, $this->ravi->id]);

        // Fewer signatures again: the second person is forgotten.
        $letter->fresh()->update(['company_signatures' => 1]);
        expect($letter->fresh()->usualSigners())->toBe([$this->meera->id]);
    });

    test('a new signing authority can be added from the letter', function (): void {
        Livewire::test(EditOfferLetterTemplate::class, ['record' => letterSignedBy([], signatures: 1)->id])
            ->callAction(TestAction::make('createOption')->schemaComponent('letter_details.signatory_1'), ['name' => 'Anita Rao', 'designation' => 'Managing Director', 'signature_path' => photoOfSignature(600, 300, [100, 100, 300, 100])])
            ->assertHasNoFormErrors()
            ->assertFormSet(['letter_details.signatory_1' => SigningAuthority::query()->where('name', 'Anita Rao')->sole()->id]);
    });

    test('for one offer somebody else can sign', function (): void {
        $offer = offerToSign(letterSignedBy([$this->meera, $this->ravi]));
        $anita = SigningAuthority::factory()->signed()->create(['name' => 'Anita Rao', 'designation' => 'Managing Director']);
        $offer->update(['designation_id' => $offer->candidateApplication->requisition->designation_id, 'location_id' => $offer->candidateApplication->requisition->location_id, 'reporting_manager_id' => Employee::factory()->create()->id]);

        Livewire::test(EditOffer::class, ['record' => $offer->id])
            ->assertFormFieldHidden('letter_details.signatory_3')
            ->assertSee('Usual: Meera Joshi, Head of HR')
            ->fillForm(['letter_details' => ['signatory_1' => $this->ravi->id]])
            ->call('save')
            ->assertHasFormErrors(['letter_details.signatory_1'])
            ->fillForm(['letter_details' => ['signatory_1' => $anita->id]])
            ->call('save')
            ->assertHasNoFormErrors();

        expect(array_map(fn (?SigningAuthority $person): ?string => $person?->name, $this->letters->signatoriesOf($offer->fresh())))->toBe(['Anita Rao', 'Ravi Kumar'])
            ->and($this->letters->mergeTagValues($offer->fresh())['signatory_name'])->toBe('Anita Rao');
    });
});
