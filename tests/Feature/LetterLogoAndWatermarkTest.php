<?php

use App\Enums\OfferLetterDesign;
use App\Enums\OfferStatus;
use App\Filament\Resources\OfferLetterTemplates\Pages\EditOfferLetterTemplate;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\Offer;
use App\Models\OfferLetterTemplate;
use App\Models\User;
use App\Services\LetterLogo;
use App\Services\LetterWatermark;
use App\Services\OfferLetterRenderer;
use App\Services\WordToPdfConverter;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;

use function Pest\Laravel\actingAs;

/*
 * The company's logo on its offer letters, and a watermark of its name and "CONFIDENTIAL" across every page unless the
 * letter is set to have none (owner, 2026-12-23).
 */

beforeEach(function (): void {
    Storage::fake('local');
    $this->seed(RolePermissionSeeder::class);
    $this->tenant->update(['legal_name' => 'Fynn Edge Private Limited']);

    actingAs(User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('chro'));
    $this->letters = app(OfferLetterRenderer::class);
});

/**
 * A logo: a dark box on white.
 */
function pictureOfLogo(string $name = 'logo.png'): UploadedFile
{
    $picture = imagecreatetruecolor(600, 200);
    imagefill($picture, 0, 0, imagecolorallocate($picture, 255, 255, 255));
    imagefilledrectangle($picture, 20, 20, 580, 180, imagecolorallocate($picture, 10, 60, 90));

    ob_start();
    str_ends_with($name, '.png') ? imagepng($picture) : imagejpeg($picture);

    return UploadedFile::fake()->createWithContent($name, (string) ob_get_clean());
}

/**
 * A logo kept as the letter form keeps it.
 */
function storedLogo(): string
{
    $picture = pictureOfLogo();

    return LetterLogo::store((string) $picture->getRealPath());
}

/**
 * A Word letter of these paragraphs, with a header of these words when given.
 *
 * @param  array<int, string>  $paragraphs
 * @param  array<string, mixed>  $with
 */
function wordLetterWith(array $paragraphs, ?string $header = null, array $with = []): OfferLetterTemplate
{
    $word = new PhpWord;
    $section = $word->addSection();

    if ($header !== null) {
        $section->addHeader()->addText($header);
    }

    array_map(fn (string $text) => $section->addText($text), $paragraphs);
    $letter = OfferLetterTemplate::factory()->word()->create($with);
    IOFactory::createWriter($word, 'Word2007')->save($letter->absoluteFilePath());

    return $letter;
}

function offerWithLetter(OfferLetterTemplate $letter): Offer
{
    $application = CandidateApplication::factory()->create();
    $application->candidate->update(['full_name' => 'Asha Verma']);

    return Offer::factory()->create([
        'candidate_application_id' => $application->id,
        'status' => OfferStatus::Initiated,
        'offered_ctc' => 600000,
        'offer_letter_template_id' => $letter->id,
    ]);
}

/**
 * Every file in the filled Word letter, by its name.
 *
 * @return array<string, string>
 */
function partsOfFilledLetter(OfferLetterRenderer $letters, Offer $offer): array
{
    $path = $letters->fillWordTemplate($offer->offerLetterTemplate, $offer);
    $file = new ZipArchive;
    $file->open($path);
    $parts = [];

    for ($index = 0; $index < $file->numFiles; $index++) {
        $parts[(string) $file->getNameIndex($index)] = (string) $file->getFromIndex($index);
    }

    $file->close();
    File::delete($path);

    return $parts;
}

/**
 * @param  array<string, string>  $parts
 * @return array<int, string>
 */
function headersOf(array $parts): array
{
    return array_values(array_filter($parts, fn (string $name): bool => (bool) preg_match('#^word/header\d*\.xml$#', $name), ARRAY_FILTER_USE_KEY));
}

describe('the letter form', function (): void {
    test('keeps an uploaded logo as a PNG in the organisation\'s own folder, and has the watermark on', function (): void {
        $letter = OfferLetterTemplate::factory()->create();

        Livewire::test(EditOfferLetterTemplate::class, ['record' => $letter->id])
            ->assertFormSet(['watermark' => true])
            ->fillForm(['logo_path' => pictureOfLogo('logo.jpg')])
            ->call('save')
            ->assertHasNoFormErrors();

        $logo = (string) $letter->fresh()->logo_path;

        expect($logo)->toStartWith("tenants/{$this->tenant->id}/offer-letter-logos/")->toEndWith('.png')
            ->and(getimagesizefromstring((string) Storage::disk('local')->get($logo))['mime'])->toBe('image/png')
            ->and($letter->fresh()->watermark)->toBeTrue();
    });

    test('refuses a file that is not a picture', function (): void {
        $letter = OfferLetterTemplate::factory()->create();

        Livewire::test(EditOfferLetterTemplate::class, ['record' => $letter->id])
            ->fillForm(['logo_path' => UploadedFile::fake()->createWithContent('logo.png', 'not a picture')])
            ->call('save')
            ->assertHasFormErrors(['logo_path']);

        expect($letter->fresh()->logo_path)->toBeNull();
    });

    test('deletes the old logo when it is replaced, and the logo when the letter is deleted', function (): void {
        $letter = OfferLetterTemplate::factory()->create(['logo_path' => $old = storedLogo()]);

        $letter->update(['logo_path' => $new = storedLogo()]);

        Storage::disk('local')->assertMissing($old);
        Storage::disk('local')->assertExists($new);

        $letter->delete();

        Storage::disk('local')->assertMissing($new);
    });
});

describe('a rich-text letter', function (): void {
    test('has the logo where its tag stands, else at the top, and in the letterhead design only in the header', function (string $body, OfferLetterDesign $design, string $where): void {
        $offer = offerWithLetter(OfferLetterTemplate::factory()->create(['body' => $body, 'design' => $design, 'logo_path' => storedLogo()]));
        $html = (string) $this->letters->renderBody($offer);
        $logo = strpos($html, '<img src="data:image/png');

        expect(match ($where) {
            'at the tag' => $logo > strpos($html, 'Dear') && $logo < strpos($html, 'Welcome'),
            'at the top' => $logo === strlen('<p style="margin: 0 0 14px;">'),
            'not in the body' => $logo === false,
        })->toBeTrue();
    })->with([
        'its tag' => ['<p>Dear</p><p><span data-type="mergeTag" data-id="company_logo"></span></p><p>Welcome</p>', OfferLetterDesign::Plain, 'at the tag'],
        'no tag' => ['<p>Dear</p><p>Welcome</p>', OfferLetterDesign::Plain, 'at the top'],
        'letterhead' => ['<p>Dear</p><p>Welcome</p>', OfferLetterDesign::Letterhead, 'not in the body'],
    ]);

    test('without a logo leaves its tag empty', function (): void {
        $offer = offerWithLetter(OfferLetterTemplate::factory()->create(['body' => '<p>Dear <span data-type="mergeTag" data-id="company_logo"></span>Asha</p>']));

        expect((string) $this->letters->renderBody($offer))->not->toContain('<img', 'company_logo', '[[');
    });

    test('carries the watermark unless the letter is set to have none', function (bool $watermark, int $pictures): void {
        $offer = offerWithLetter(OfferLetterTemplate::factory()->create(['watermark' => $watermark]));

        expect(substr_count($this->letters->pdf($offer), '/Subtype /Image'))->toBe($pictures);
    })->with(['on' => [true, 1], 'off' => [false, 0]]);
});

test('the watermark says the company\'s legal name and CONFIDENTIAL', function (): void {
    $offer = offerWithLetter(OfferLetterTemplate::factory()->create());

    expect($this->letters->watermarkOf($offer))->toBe('FYNN EDGE PRIVATE LIMITED  ·  CONFIDENTIAL')
        ->and(LetterWatermark::text(''))->toBe('CONFIDENTIAL');
});

describe('a Word letter', function (): void {
    test('has the watermark behind the words, in the header of its pages', function (): void {
        $parts = partsOfFilledLetter($this->letters, offerWithLetter(wordLetterWith(['Dear ${candidate_name},'], header: 'Fynn Edge')));
        [$header] = headersOf($parts);

        expect($parts)->toHaveKey('word/media/rms-watermark.png')
            ->and($header)->toContain('Fynn Edge', 'behindDoc="1"', 'descr="FYNN EDGE PRIVATE LIMITED  ·  CONFIDENTIAL"')
            ->and(simplexml_load_string($header))->not->toBeFalse()
            ->and($parts['[Content_Types].xml'])->toContain('Extension="png"');
    });

    test('without a header is given one, so the watermark is on its pages too', function (): void {
        $parts = partsOfFilledLetter($this->letters, offerWithLetter(wordLetterWith(['Dear ${candidate_name},'])));

        expect(implode('', headersOf($parts)))->toContain('name="RMS watermark"')
            ->and($parts['word/document.xml'])->toContain('<w:headerReference w:type="default"');
    });

    test('set to have no watermark has none', function (): void {
        $parts = partsOfFilledLetter($this->letters, offerWithLetter(wordLetterWith(['Dear ${candidate_name},'], header: 'Fynn Edge', with: ['watermark' => false])));

        expect($parts)->not->toHaveKey('word/media/rms-watermark.png')
            ->and(implode('', headersOf($parts)))->not->toContain('RMS watermark');
    });

    test('has the logo where its tag stands, else at the top', function (array $paragraphs, string $after): void {
        $document = partsOfFilledLetter($this->letters, offerWithLetter(wordLetterWith($paragraphs, with: ['logo_path' => storedLogo(), 'watermark' => false])))['word/document.xml'];

        expect($document)->toContain('v:imagedata')->not->toContain('${')
            ->and(strpos($document, 'v:imagedata'))->toBeLessThan(strpos($document, $after));
    })->with([
        'its tag' => [['Dear Asha,', '${company_logo}', 'Welcome'], 'Welcome'],
        'no tag' => [['Dear Asha,', 'Welcome'], 'Dear Asha'],
    ]);

    test('without a logo leaves its tag empty', function (): void {
        $document = partsOfFilledLetter($this->letters, offerWithLetter(wordLetterWith(['Dear Asha,', '${company_logo}'])))['word/document.xml'];

        expect($document)->not->toContain('${', 'v:imagedata');
    });

    test('whose header has an empty list of pictures, closed in one tag, still gets the logo and the watermark in it', function (): void {
        $letter = wordLetterWith(['Dear ${candidate_name},'], header: '${company_logo}', with: ['logo_path' => storedLogo()]);
        $file = new ZipArchive;
        $file->open($letter->absoluteFilePath());
        $file->addFromString('word/_rels/header1.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>');
        $file->close();
        $offer = offerWithLetter($letter);

        $pictures = simplexml_load_string(partsOfFilledLetter($this->letters, $offer)['word/_rels/header1.xml.rels']);

        expect($pictures)->not->toBeFalse()
            ->and($pictures->children())->toHaveCount(2);

        $path = $this->letters->fillWordTemplate($letter, $offer);

        try {
            expect(app(WordToPdfConverter::class)->convertWithPhpWord($path))->toStartWith('%PDF');
        } finally {
            File::delete($path);
        }
    });

    test('keeps its watermark when made a PDF without LibreOffice', function (bool $watermark, int $pictures): void {
        $offer = offerWithLetter(wordLetterWith(['Dear ${candidate_name},'], with: ['watermark' => $watermark]));
        $path = $this->letters->fillWordTemplate($offer->offerLetterTemplate, $offer);

        try {
            expect(substr_count(app(WordToPdfConverter::class)->convertWithPhpWord($path), '/Subtype /Image'))->toBe($pictures);
        } finally {
            File::delete($path);
        }
    })->with(['on' => [true, 1], 'off' => [false, 0]]);
});
