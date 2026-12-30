<?php

use App\Enums\CandidateStage;
use App\Enums\OfferRevisionStatus;
use App\Enums\OfferStatus;
use App\Filament\Resources\Offers\Pages\ListOffers;
use App\Filament\Resources\Offers\Pages\ViewOffer;
use App\Filament\Resources\Offers\RelationManagers\RevisionsRelationManager;
use App\Jobs\ConvertOfferLetterJob;
use App\Jobs\MakeSignedOfferLetterJob;
use App\Mail\CandidateOfferLink;
use App\Models\AuditLog;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\Offer;
use App\Models\OfferAcceptance;
use App\Models\OfferLetterConversion;
use App\Models\OfferLetterTemplate;
use App\Models\SigningAuthority;
use App\Models\User;
use App\Services\Metrics\MetricPeriod;
use App\Services\OfferLetterDetails;
use App\Services\OfferResponseService;
use App\Services\OfferService;
use App\Services\Tenancy\TenantStorage;
use App\Services\WordToPdfConverter;
use App\Services\WorkerHeartbeat;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;

use function Pest\Laravel\actingAs;

/*
 * The recruiter sends the offer by email from RMS or copies the link to send it on; the candidate opens the letter, ticks
 * that they agree to its terms and signs it, and their signature goes into their place to sign in the letter
 * (owner, 2026-12-23).
 */

beforeEach(function (): void {
    Storage::fake('local');
    $this->seed(RolePermissionSeeder::class);
    $this->withoutVite();
    Mail::fake();

    $this->releaser = Employee::factory()->create();
    $this->chro = User::factory()->create(['employee_id' => $this->releaser->id])->assignRole('chro');
    $this->candidate = Candidate::factory()->create(['full_name' => 'Asha Verma', 'email' => 'asha@example.test']);
    $this->application = CandidateApplication::factory()->create([
        'candidate_id' => $this->candidate->id,
        'current_stage' => CandidateStage::OfferInitiated,
    ]);
    $this->signer = SigningAuthority::factory()->signed()->create(['name' => 'Meera Joshi', 'designation' => 'Head of HR']);
});

/**
 * What a letter with the signatures table needs: who signs it for the company.
 *
 * @return array<string, mixed>
 */
function signedForTheCompany(): array
{
    return ['company_signatures' => 1, 'letter_details' => [OfferLetterDetails::signatures(1)[0] => test()->signer->id]];
}

function offerForSigning(?OfferLetterTemplate $letter = null): Offer
{
    return Offer::factory()->create([
        'candidate_application_id' => test()->application->id,
        'status' => OfferStatus::Initiated,
        'offered_ctc' => 600000,
        'offer_expiry' => MetricPeriod::now()->addDays(7)->toDateString(),
        'offer_letter_template_id' => $letter?->id,
    ]);
}

function releasedForSigning(?OfferLetterTemplate $letter = null): Offer
{
    return app(OfferService::class)->moveTo(offerForSigning($letter), OfferStatus::Released, test()->releaser);
}

/**
 * A Word letter of these paragraphs.
 *
 * @param  array<int, string>  $paragraphs
 */
function wordLetterToSign(array $paragraphs): OfferLetterTemplate
{
    $with = in_array('${signatures}', $paragraphs, true) ? signedForTheCompany() : [];
    $word = new PhpWord;
    $section = $word->addSection();
    array_map(fn (string $text) => $section->addText($text), $paragraphs);
    $letter = OfferLetterTemplate::factory()->word()->create($with);
    IOFactory::createWriter($word, 'Word2007')->save($letter->absoluteFilePath());

    return $letter;
}

/**
 * A converter that keeps the words and the number of pictures of every Word letter it is given.
 */
function convertingWordLetters(): WordToPdfConverter
{
    $converter = new class extends WordToPdfConverter
    {
        /** @var list<array{words: string, pictures: int}> */
        public array $letters = [];

        public function convert(string $docxPath): string
        {
            $file = new ZipArchive;
            $file->open($docxPath);
            $xml = (string) $file->getFromName('word/document.xml');
            $pictures = count(array_filter(
                array_map(fn (int $index): string => (string) $file->getNameIndex($index), range(0, $file->numFiles - 1)),
                fn (string $name): bool => str_starts_with($name, 'word/media/') && $name !== 'word/media/rms-watermark.png',
            ));
            $file->close();
            $this->letters[] = ['words' => (string) preg_replace('/\s+/u', ' ', strip_tags(str_replace('<', ' <', $xml))), 'pictures' => $pictures];

            return '%PDF-letter-'.count($this->letters);
        }
    };
    app()->instance(WordToPdfConverter::class, $converter);

    return $converter;
}

function openLetterToSign(Offer $offer): void
{
    test()->get(app(OfferResponseService::class)->signed('portal.offers.letter', $offer, false))->assertOk();
}

/**
 * @param  array<string, string>  $with
 */
function signTheOffer(Offer $offer, array $with = []): TestResponse
{
    $responses = app(OfferResponseService::class);

    return test()->post(
        $responses->signed('portal.offers.answer', $offer, false, ['release' => $responses->release($offer)]),
        [...['answer' => 'accept', 'agree' => '1', 'signature' => drawnSignature()], ...$with],
    );
}

/**
 * The words a DomPDF letter writes on its pages.
 */
function wordsOfPdf(string $pdf): string
{
    preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $streams);
    $words = [];

    foreach ($streams[1] as $stream) {
        $content = @gzuncompress($stream);

        // DomPDF writes each run of text as [(...)] TJ.
        if (is_string($content) && preg_match_all('/\[(.*?)\]\s*TJ/s', $content, $runs)) {
            foreach ($runs[1] as $run) {
                preg_match_all('/\((.*?)(?<!\\\\)\)/s', $run, $parts);
                $words[] = stripcslashes(implode('', $parts[1]));
            }
        }
    }

    return (string) preg_replace('/\s+/', ' ', implode(' ', $words));
}

/**
 * The box sent without anything drawn in it.
 */
function whiteSignatureBox(): string
{
    $box = imagecreatetruecolor(600, 200);
    imagefill($box, 0, 0, (int) imagecolorallocate($box, 255, 255, 255));

    ob_start();
    imagepng($box);

    return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
}

function picturesInPdf(string $pdf): int
{
    return preg_match_all('#/Subtype\s*/Image#', $pdf);
}

describe('sending the offer', function (): void {
    test('released by email, the candidate is emailed the link to read and sign the offer', function (): void {
        $offer = offerForSigning();
        actingAs($this->chro);

        Livewire::test(ListOffers::class)
            ->callAction(TestAction::make('releaseOffer')->table($offer), data: ['details_checked' => true])
            ->assertHasNoFormErrors()
            ->assertNotified('Offer released');

        expect($offer->fresh()->status)->toBe(OfferStatus::Released);
        Mail::assertQueued(CandidateOfferLink::class, fn (CandidateOfferLink $mail): bool => $mail->hasTo('asha@example.test')
            && str_contains($mail->envelope()->subject, 'please read and sign'));
    });

    test('released to send on, no email goes out and the releaser is told to copy the link', function (): void {
        $offer = offerForSigning();
        actingAs($this->chro);

        Livewire::test(ListOffers::class)
            ->callAction(TestAction::make('releaseOffer')->table($offer), data: ['details_checked' => true, 'send_link' => 'myself'])
            ->assertHasNoFormErrors()
            ->assertNotified('Now send the candidate the link');

        expect($offer->fresh()->status)->toBe(OfferStatus::Released);
        Mail::assertNotQueued(CandidateOfferLink::class);
    });

    test('a revised offer is released to send on in the same way', function (): void {
        $offer = releasedForSigning();
        $revision = app(OfferService::class)->requestRevision($offer, ['expected_joining_date' => MetricPeriod::now()->addDays(40)->toDateString()], 'Later start', $this->chro);
        actingAs($this->chro);

        Livewire::test(RevisionsRelationManager::class, ['ownerRecord' => $offer, 'pageClass' => ViewOffer::class])
            ->callAction(TestAction::make('releaseRevision')->table($revision), data: ['send_link' => 'myself'])
            ->assertNotified('Now send the candidate the link');

        expect(app(OfferResponseService::class)->release($offer))->toBe(2);
        Mail::assertQueued(CandidateOfferLink::class, 1);
    });

    test('a waiting revision is released from the row of its offer, and the new last date is in force', function (): void {
        $offer = releasedForSigning();
        actingAs($this->chro);
        Livewire::test(ListOffers::class)->assertActionHidden(TestAction::make('releaseRevision')->table($offer));

        $until = MetricPeriod::now()->addDays(20)->toDateString();
        app(OfferService::class)->requestRevision($offer, ['offer_expiry' => $until], 'More time', $this->chro);

        Livewire::test(ListOffers::class)
            ->mountAction(TestAction::make('releaseRevision')->table($offer))
            ->assertMountedActionModalSee('More time')
            ->assertMountedActionModalDontSee('This date has passed')
            ->setActionData(['send_link' => 'myself'])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertNotified('Now send the candidate the link');

        expect($offer->fresh()->offer_expiry->toDateString())->toBe($until)
            ->and(app(OfferResponseService::class)->release($offer))->toBe(2);
        Livewire::test(ListOffers::class)->assertActionHidden(TestAction::make('releaseRevision')->table($offer));
    });

    test('who may not release an offer does not get the button', function (): void {
        $offer = releasedForSigning();
        app(OfferService::class)->requestRevision($offer, ['expected_joining_date' => MetricPeriod::now()->addDays(40)->toDateString()], 'Later start', $this->chro);
        $recruiter = $offer->candidateApplication->recruiter;
        actingAs(User::factory()->create(['employee_id' => $recruiter->id])->assignRole('recruiter'));

        Livewire::test(ListOffers::class)
            ->assertCanSeeTableRecords([$offer])
            ->assertActionHidden(TestAction::make('releaseRevision')->table($offer));
    });

    test('the window warns when the last date of the revision has passed', function (): void {
        $offer = releasedForSigning();
        app(OfferService::class)->requestRevision($offer, ['offer_expiry' => MetricPeriod::now()->subDay()->toDateString()], 'Old date', $this->chro);
        actingAs($this->chro);

        Livewire::test(ListOffers::class)
            ->mountAction(TestAction::make('releaseRevision')->table($offer))
            ->assertMountedActionModalSee('This date has passed');
    });

    test('a revision requested while the window was open is not released unseen', function (): void {
        $offer = releasedForSigning();
        $service = app(OfferService::class);
        $shown = $service->requestRevision($offer, ['expected_joining_date' => MetricPeriod::now()->addDays(40)->toDateString()], 'Shown', $this->chro);
        actingAs($this->chro);
        $page = Livewire::test(ListOffers::class)->mountAction(TestAction::make('releaseRevision')->table($offer));

        $service->cancelRevision($shown, $this->chro, 'Wrong date');
        $unseen = $service->requestRevision($offer, ['expected_joining_date' => MetricPeriod::now()->addDays(50)->toDateString()], 'Unseen', $this->chro);
        $page->callMountedAction()->assertNotified('Revision could not be released');

        expect($unseen->fresh()->status)->toBe(OfferRevisionStatus::Pending);
    });
});

describe('the candidate signs', function (): void {
    test('the letter opens in the browser, and the offer cannot be signed before it is opened', function (): void {
        $offer = releasedForSigning();
        $page = app(OfferResponseService::class)->link($offer);

        $this->get($page)->assertOk()->assertSee('Sign and accept the offer')->assertSee(OfferResponseService::CONSENT)->assertSee('data-read="no"', false);
        signTheOffer($offer)->assertSessionHasErrors(['answer' => 'Please open the offer letter and read it before you sign.']);
        expect($offer->fresh()->status)->toBe(OfferStatus::Released);

        $this->get(app(OfferResponseService::class)->signed('portal.offers.letter', $offer, false))
            ->assertOk()
            ->assertHeader('Content-Disposition', "inline; filename=\"offer-letter-{$offer->offer_code}.pdf\"");
        $this->get($page)->assertSee('data-read="yes"', false);
    });

    test('accepting needs a signature, and an empty box is no signature', function (array $with, string $field, string $message): void {
        $offer = releasedForSigning();
        openLetterToSign($offer);

        signTheOffer($offer, $with)->assertSessionHasErrors([$field => $message]);

        expect($offer->fresh()->status)->toBe(OfferStatus::Released)
            ->and(OfferAcceptance::query()->exists())->toBeFalse()
            ->and(Storage::disk('local')->allFiles(TenantStorage::path(OfferAcceptance::DIRECTORY)))->toBe([]);
    })->with([
        'nothing drawn' => [['signature' => ''], 'signature', 'Please sign in the box.'],
        'not a picture' => [['signature' => 'hello'], 'signature', 'Please sign in the box.'],
        'a white box' => [['signature' => whiteSignatureBox()], 'answer', 'Please sign in the box, then send it again.'],
    ]);

    test('the acceptance keeps the letter they read, the consent they ticked, their signature and how it was them', function (): void {
        $offer = releasedForSigning();
        $letter = app(OfferResponseService::class)->letter($offer);
        openLetterToSign($offer);

        signTheOffer($offer)->assertSessionHasNoErrors()->assertSessionHas('status', 'Thank you. You have accepted and signed the offer.');

        $acceptance = OfferAcceptance::query()->sole();
        expect($offer->fresh()->status)->toBe(OfferStatus::Accepted)
            ->and($offer->statusHistory()->where('to_status', OfferStatus::Accepted->value)->sole()->remarks)->toBe('Accepted and signed by the candidate through the offer link')
            ->and($acceptance->only(['offer_letter_id', 'revision', 'consent', 'proved_by', 'ip_address']))->toBe([
                'offer_letter_id' => $letter->id,
                'revision' => 1,
                'consent' => OfferResponseService::CONSENT,
                'proved_by' => 'emailed link',
                'ip_address' => '127.0.0.1',
            ])
            ->and($acceptance->signature_path)->toStartWith(TenantStorage::path(OfferAcceptance::DIRECTORY).'/')
            ->and(hash('sha256', (string) Storage::disk('local')->get($acceptance->signature_path)))->toBe($acceptance->signature_sha256)
            ->and(AuditLog::query()->where('action', 'offer_accepted_by_candidate')->sole()->getAttribute('changes')['signature_sha256'])->toBe($acceptance->signature_sha256);
    });

    test('the signed copy is the letter they read with their signature, name and date in their place, and the issued letter stays as it was', function (?string $body): void {
        $offer = releasedForSigning($body !== null
            ? OfferLetterTemplate::factory()->create(['body' => $body, ...(str_contains($body, 'signatures') ? signedForTheCompany() : [])])
            : null);
        $issued = app(OfferResponseService::class)->letter($offer);
        $issuedPdf = (string) $issued->contents();
        openLetterToSign($offer);

        signTheOffer($offer)->assertSessionHasNoErrors();

        $acceptance = OfferAcceptance::query()->sole();
        $signed = (string) $acceptance->signedLetter();
        $date = $acceptance->signOff()->date();

        expect($acceptance->signed_letter_status)->toBe(OfferAcceptance::READY)
            ->and(picturesInPdf($signed))->toBe(picturesInPdf($issuedPdf) + 1)
            ->and(wordsOfPdf($signed))->toContain('Acceptance by the candidate')->toContain('Asha Verma')->toContain($date)->toContain('Online')
            ->and(wordsOfPdf($issuedPdf))->not->toContain($date)
            ->and($issued->fresh()->contents())->toBe($issuedPdf)
            ->and(AuditLog::query()->where('action', 'offer_letter_signed_by_candidate')->sole()->getAttribute('changes')['sha256'])->toBe(hash('sha256', $signed));

        $this->get(app(OfferResponseService::class)->link($offer))->assertSee('You signed it on '.$date)->assertSee('Download your signed offer letter (PDF)');
    })->with([
        'a letter with the signatures table' => '<p>Dear <span data-type="mergeTag" data-id="candidate_name"></span>,</p><p><span data-type="mergeTag" data-id="signatures"></span></p>',
        'a letter with no place to sign, which gets one at its end' => '<p>Dear <span data-type="mergeTag" data-id="candidate_name"></span>,</p>',
        'the built-in letter' => null,
    ]);

    test('the candidate downloads the signed copy from the offer page', function (): void {
        $offer = releasedForSigning();
        openLetterToSign($offer);
        signTheOffer($offer);

        $this->get(app(OfferResponseService::class)->signed('portal.offers.signed-letter', $offer, false))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', "attachment; filename=\"signed-offer-letter-{$offer->offer_code}.pdf\"");

        expect(AuditLog::query()->where('action', 'offer_letter_downloaded')->latest('id')->first()->getAttribute('changes')['signed_by_candidate'])->toBeTrue();
    });

    test('a letter sent before letters could be signed is still accepted and signed, without a signed copy', function (): void {
        $offer = releasedForSigning();
        DB::table('offer_letters')->where('offer_id', $offer->id)->update(['signable_path' => null]);
        openLetterToSign($offer);

        signTheOffer($offer)->assertSessionHasNoErrors();

        expect($offer->fresh()->status)->toBe(OfferStatus::Accepted)
            ->and(OfferAcceptance::query()->sole()->signed_letter_status)->toBe(OfferAcceptance::UNAVAILABLE);
        $this->get(app(OfferResponseService::class)->link($offer))->assertSee('You signed it on')->assertDontSee('Download your signed offer letter');
    });
});

describe('a Word letter', function (): void {
    test('is signed on the documents queue, with the signature put in the candidate\'s place', function (array $paragraphs): void {
        Queue::fake([ConvertOfferLetterJob::class, MakeSignedOfferLetterJob::class]);
        $converter = convertingWordLetters();
        $offer = releasedForSigning(wordLetterToSign($paragraphs));
        app()->call([new ConvertOfferLetterJob(OfferLetterConversion::query()->sole()->id), 'handle']);
        openLetterToSign($offer);

        signTheOffer($offer)->assertSessionHasNoErrors();

        $acceptance = OfferAcceptance::query()->sole();
        Queue::assertPushedOn('documents', MakeSignedOfferLetterJob::class);
        expect($acceptance->signed_letter_status)->toBe(OfferAcceptance::PENDING);
        $this->get(app(OfferResponseService::class)->link($offer))->assertSee('Your signed copy of the letter is being made.');

        app()->call([new MakeSignedOfferLetterJob($acceptance->id), 'handle']);

        [$issued, $signed] = $converter->letters;
        expect($issued['words'])->toContain('Asha Verma')->not->toContain('${')->not->toContain('Online')
            ->and($signed['words'])->toContain('Acceptance by the candidate')->toContain($acceptance->signOff()->date())->toContain('Online')
            ->and($signed['pictures'])->toBe($issued['pictures'] + 1)
            ->and($acceptance->fresh()->signed_letter_status)->toBe(OfferAcceptance::READY)
            ->and($acceptance->fresh()->signedLetter())->toBe('%PDF-letter-2');
    })->with([
        'with the signatures table' => [['Dear ${candidate_name},', '${signatures}']],
        'with no place to sign' => [['Dear ${candidate_name},']],
    ]);

    // Owner, 2026-12-25: the live server has no queue worker.
    test('without a queue worker is signed right after the candidate\'s page is sent', function (): void {
        config(['queue.default' => 'database']);
        Queue::fake([ConvertOfferLetterJob::class, MakeSignedOfferLetterJob::class]);
        convertingWordLetters();
        $offer = releasedForSigning(wordLetterToSign(['Dear ${candidate_name},']));
        app(DeferredCallbackCollection::class)->invoke();
        openLetterToSign($offer);

        signTheOffer($offer)->assertSessionHasNoErrors();

        Queue::assertNothingPushed();
        expect(OfferAcceptance::query()->sole()->signed_letter_status)->toBe(OfferAcceptance::READY);
        $this->get(app(OfferResponseService::class)->link($offer))->assertSee('Download your signed offer letter');
    });

    test('left to a queue worker that is no longer heard of, is made once the candidate opens the offer', function (): void {
        config(['queue.default' => 'database']);
        Queue::fake([ConvertOfferLetterJob::class]);
        app(WorkerHeartbeat::class)->beat(collect(config('queue.workers'))->first(fn (string $queues): bool => str_contains($queues, 'documents')));
        convertingWordLetters();
        $offer = releasedForSigning(wordLetterToSign(['Dear ${candidate_name},']));
        $this->travel(10)->minutes();

        $this->get(app(OfferResponseService::class)->link($offer))->assertSee('Your offer letter is not ready to download yet.');

        expect(OfferLetterConversion::query()->sole()->status)->toBe(OfferLetterConversion::ISSUED);
        $this->get(app(OfferResponseService::class)->link($offer))->assertDontSee('not ready to download yet');
    });

    test('that could not be signed is signed again by staff', function (): void {
        Queue::fake([ConvertOfferLetterJob::class, MakeSignedOfferLetterJob::class]);
        convertingWordLetters();
        $offer = releasedForSigning(wordLetterToSign(['Dear ${candidate_name},']));
        app()->call([new ConvertOfferLetterJob(OfferLetterConversion::query()->sole()->id), 'handle']);
        openLetterToSign($offer);
        signTheOffer($offer);
        $acceptance = OfferAcceptance::query()->sole();
        (new MakeSignedOfferLetterJob($acceptance->id))->failed(new RuntimeException('soffice crashed'));
        config(['queue.default' => 'database']);
        actingAs($this->chro, 'web');

        Livewire::test(ViewOffer::class, ['record' => $offer->getRouteKey()])
            ->assertActionHidden('downloadSignedLetter')
            ->callAction('makeSignedLetter');
        app(DeferredCallbackCollection::class)->invoke();

        expect($acceptance->fresh()->signed_letter_status)->toBe(OfferAcceptance::READY);
        Livewire::test(ViewOffer::class, ['record' => $offer->getRouteKey()])->assertActionHidden('makeSignedLetter')->assertActionVisible('downloadSignedLetter');
    });

    test('that could not be signed keeps the acceptance and the signature', function (): void {
        Queue::fake([ConvertOfferLetterJob::class, MakeSignedOfferLetterJob::class]);
        convertingWordLetters();
        $offer = releasedForSigning(wordLetterToSign(['Dear ${candidate_name},']));
        app()->call([new ConvertOfferLetterJob(OfferLetterConversion::query()->sole()->id), 'handle']);
        openLetterToSign($offer);
        signTheOffer($offer);
        $acceptance = OfferAcceptance::query()->sole();

        (new MakeSignedOfferLetterJob($acceptance->id))->failed(new RuntimeException('soffice crashed for asha@example.test'));

        expect($acceptance->fresh()->signed_letter_status)->toBe(OfferAcceptance::FAILED)
            ->and($acceptance->fresh()->error)->not->toContain('asha@example.test')
            ->and($offer->fresh()->status)->toBe(OfferStatus::Accepted)
            ->and(Storage::disk('local')->exists($acceptance->signature_path))->toBeTrue();
    });
});

describe('staff', function (): void {
    test('see how the candidate signed and download the signed letter, which states the salary', function (): void {
        $offer = releasedForSigning();
        openLetterToSign($offer);
        signTheOffer($offer);
        // The candidate's pages are on the candidate's own guard.
        actingAs($this->chro, 'web');

        Livewire::test(ViewOffer::class, ['record' => $offer->getRouteKey()])
            ->assertSee('Accepted by the candidate')
            ->assertSee('through the link emailed to them')
            ->assertSee(OfferResponseService::CONSENT)
            ->callAction('downloadSignedLetter')
            ->assertFileDownloaded("signed-offer-letter-{$offer->offer_code}.pdf");

        expect(AuditLog::query()->where('action', 'offer_letter_downloaded')->where('user_id', $this->chro->id)->sole()->getAttribute('changes')['signed_by_candidate'])->toBeTrue();

        $this->chro->roles->each(fn ($role) => $role->revokePermissionTo('compensation.view'));
        actingAs($this->chro->fresh(), 'web');
        Livewire::test(ViewOffer::class, ['record' => $offer->getRouteKey()])->assertActionHidden('downloadSignedLetter');
    });
});
