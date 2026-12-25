<?php

use App\Enums\ApplicationStatus;
use App\Enums\CandidateStage;
use App\Enums\OfferStatus;
use App\Enums\RejectionCategory;
use App\Filament\Resources\Offers\Pages\EditOffer;
use App\Filament\Resources\Offers\Pages\ListOffers;
use App\Filament\Resources\Offers\Pages\ViewOffer;
use App\Mail\CandidateOfferLink;
use App\Mail\CandidateStepUpCode;
use App\Models\AuditLog;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\Offer;
use App\Models\RecruitmentRejectionReason;
use App\Models\User;
use App\Services\Metrics\MetricPeriod;
use App\Services\OfferResponseService;
use App\Services\OfferService;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    $this->withoutVite();
    Mail::fake();
    // Email is set up: the code goes out by email.
    config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.example.test', 'mail.mailers.smtp.port' => 587]);

    $this->manager = Employee::factory()->create();
    $this->user = User::factory()->create(['employee_id' => $this->manager->id])->assignRole('chro');
    $this->candidate = Candidate::factory()->create(['full_name' => 'Rahul Verma', 'email' => 'rahul@example.test']);
    $this->application = CandidateApplication::factory()->create([
        'candidate_id' => $this->candidate->id,
        'current_stage' => CandidateStage::OfferInitiated,
    ]);
    $this->reason = RecruitmentRejectionReason::factory()->create(['category' => RejectionCategory::Offer]);
    $this->offer = Offer::factory()->create([
        'candidate_application_id' => $this->application->id,
        'status' => OfferStatus::Initiated,
        'offer_expiry' => MetricPeriod::now()->addDays(7)->toDateString(),
    ]);
});

function offerResponses(): OfferResponseService
{
    return app(OfferResponseService::class);
}

function releasedOffer(): Offer
{
    return app(OfferService::class)->moveTo(test()->offer, OfferStatus::Released, test()->manager);
}

/**
 * The address the form on the candidate's page posts to.
 */
function offerAnswerUrl(Offer $offer): string
{
    preg_match('/<form method="POST" action="([^"]+)"/', (string) test()->get(offerResponses()->link($offer))->assertOk()->getContent(), $form);

    return html_entity_decode($form[1]);
}

/**
 * The candidate opens the letter in this browser, as they must before they sign it.
 */
function readOfferLetter(Offer $offer, bool $isCopied = false): void
{
    test()->get(offerResponses()->signed('portal.offers.letter', $offer, $isCopied))->assertOk();
}

/**
 * What the page sends when the candidate ticks the consent and signs.
 *
 * @return array<string, string>
 */
function signedAcceptance(): array
{
    return ['answer' => 'accept', 'agree' => '1', 'signature' => drawnSignature()];
}

test('releasing an offer emails the candidate a link that shows it', function (): void {
    $offer = releasedOffer();

    Mail::assertQueued(CandidateOfferLink::class, function (CandidateOfferLink $mail) use ($offer): bool {
        $this->get($mail->url)->assertOk()->assertSee($offer->offer_code)->assertSee('Sign and accept the offer');

        return $mail->hasTo('rahul@example.test');
    });

    expect($offer->fresh()->status)->toBe(OfferStatus::Released);
});

test('an offer can be released for a candidate without an email address', function (): void {
    $this->candidate->update(['email' => null]);

    expect(releasedOffer()->status)->toBe(OfferStatus::Released);
    Mail::assertNotQueued(CandidateOfferLink::class);
});

test('accepting moves the candidate to Offer Accepted and records who answered', function (): void {
    $offer = releasedOffer();
    readOfferLetter($offer);

    $this->post(offerAnswerUrl($offer), signedAcceptance())->assertSessionHas('status');

    $audit = AuditLog::query()->where('action', 'offer_accepted_by_candidate')->sole();

    expect($offer->fresh()->status)->toBe(OfferStatus::Accepted)
        ->and($this->application->fresh()->current_stage)->toBe(CandidateStage::OfferAccepted)
        ->and($this->application->joining()->exists())->toBeTrue()
        ->and($audit->actor_kind)->toBe('candidate')
        ->and($audit->actor->is($this->candidate))->toBeTrue()
        ->and($audit->user_id)->toBeNull()
        ->and($audit->getAttribute('changes')['letter_sha256'])->toBe(offerResponses()->letter($offer)->sha256);

    $this->get(offerResponses()->link($offer->fresh()))->assertOk()->assertSee('You have already accepted this offer.')->assertDontSee('Sign and accept the offer');
});

test('accepting needs the box to be ticked', function (): void {
    $offer = releasedOffer();

    readOfferLetter($offer);

    $this->post(offerAnswerUrl($offer), ['answer' => 'accept', 'signature' => drawnSignature()])->assertSessionHasErrors('agree');

    expect($offer->fresh()->status)->toBe(OfferStatus::Released);
});

test('declining closes the application under the offer reason and keeps what the candidate wrote', function (): void {
    $offer = releasedOffer();

    $this->post(offerAnswerUrl($offer), ['answer' => 'decline', 'comment' => 'I found a role nearer home'])->assertSessionHas('status');

    expect($offer->fresh()->status)->toBe(OfferStatus::Rejected)
        ->and($offer->statusHistory()->where('to_status', OfferStatus::Rejected->value)->sole()->remarks)->toContain('I found a role nearer home')
        ->and($this->application->fresh())
        ->status->toBe(ApplicationStatus::Rejected)
        ->rejection_reason_id->toBe($this->reason->id);
});

test('an answer to terms that were revised meanwhile is refused', function (): void {
    $offer = releasedOffer();
    $oldPage = offerAnswerUrl($offer);

    $revision = app(OfferService::class)->requestRevision($offer, ['expected_joining_date' => MetricPeriod::now()->addDays(40)->toDateString()], 'Later start', $this->user);
    app(OfferService::class)->releaseRevision($revision, $this->user);
    readOfferLetter($offer->fresh());

    // The release in the body must not stand in for the signed one.
    $this->post($oldPage, [...signedAcceptance(), 'release' => 2])->assertSessionHasErrors(['answer' => 'This offer was changed after you opened it. Please read it again before you answer.']);
    expect($offer->fresh()->status)->toBe(OfferStatus::Released);

    Mail::assertQueued(CandidateOfferLink::class, 2);

    $this->post(offerAnswerUrl($offer->fresh()), signedAcceptance());
    expect($offer->fresh()->status)->toBe(OfferStatus::Accepted);
});

test('an offer that was withdrawn shows no terms and takes no answer', function (): void {
    $offer = releasedOffer();
    $page = offerAnswerUrl($offer);
    readOfferLetter($offer);
    app(OfferService::class)->moveTo($offer, OfferStatus::Withdrawn, $this->manager);

    $this->get(offerResponses()->link($offer))->assertOk()->assertSee('no longer open')->assertDontSee('Salary per year');
    $this->post($page, signedAcceptance())->assertSessionHasErrors('answer');

    expect($offer->fresh()->status)->toBe(OfferStatus::Withdrawn);
});

test('the link stops working after the last date of the offer', function (): void {
    $offer = releasedOffer();
    $link = offerResponses()->link($offer);
    $page = offerAnswerUrl($offer);

    $this->travelTo(MetricPeriod::now()->addDays(8));

    $this->get($link)->assertStatus(410)->assertDontSee('Rahul Verma')->assertDontSee('Salary per year');
    $this->post($page, signedAcceptance())->assertNotFound();
    expect(fn () => offerResponses()->accept($offer, 1, drawnSignatureFile()))->toThrow(DomainException::class, 'no longer open')
        ->and(fn () => offerResponses()->sendLink($offer))->toThrow(DomainException::class, 'last date');
});

test('nothing opens without the signature, and a link opens its own offer only', function (): void {
    $offer = releasedOffer();
    $other = Offer::factory()->create(['status' => OfferStatus::Released]);

    $this->get(route('portal.offers.show', ['offer' => $offer->offer_code]))->assertNotFound();
    $this->get(route('portal.offers.letter', ['offer' => $offer->offer_code]))->assertNotFound();
    $this->post(route('portal.offers.answer', ['offer' => $offer->offer_code, 'release' => 1]), signedAcceptance())->assertNotFound();
    $this->get(str_replace($offer->offer_code, $other->offer_code, offerResponses()->link($offer)))->assertNotFound();

    expect($offer->fresh()->status)->toBe(OfferStatus::Released);
});

test('the candidate downloads the letter as it was issued', function (): void {
    $offer = releasedOffer();
    $url = URL::temporarySignedRoute('portal.offers.letter', now()->addHour(), ['offer' => $offer->offer_code]);

    expect($this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent())->toBe(offerResponses()->letter($offer)->contents());
});

test('staff can send the emailed link again but never see it', function (): void {
    $offer = releasedOffer();
    actingAs($this->user);

    Livewire::test(ListOffers::class)
        ->mountAction(TestAction::make('sendOfferLink')->table($offer))
        ->assertMountedActionModalDontSee('signature=')
        ->callMountedAction()
        ->assertNotified('Offer link sent');

    Mail::assertQueued(CandidateOfferLink::class, 2);
});

test('a link that staff copied shows the offer, but takes no answer without the emailed code', function (): void {
    $offer = releasedOffer();

    $this->get(offerResponses()->linkForStaff($offer))->assertOk()->assertSee($offer->offer_code)->assertSee('Email me the code')
        ->assertDontSee('rahul@example.test')->assertDontSee('Sign and accept the offer');

    $this->post(offerResponses()->signed('portal.offers.answer', $offer, isCopied: true, parameters: ['release' => 1]), signedAcceptance())
        ->assertSessionHasErrors('code');

    expect($offer->fresh()->status)->toBe(OfferStatus::Released);
});

test('with the emailed code the candidate answers through a copied link', function (): void {
    $offer = releasedOffer();
    $link = offerResponses()->linkForStaff($offer);
    $check = offerResponses()->signed('portal.offers.code.check', $offer, isCopied: true);

    $this->post(offerResponses()->signed('portal.offers.code', $offer, isCopied: true))->assertSessionHas('status');
    $code = Mail::queued(CandidateStepUpCode::class, fn (CandidateStepUpCode $mail): bool => $mail->hasTo('rahul@example.test'))->sole()->code;

    $this->post($check, ['code' => $code === '000000' ? '111111' : '000000'])->assertSessionHasErrors('code');
    $this->get($link)->assertDontSee('Sign and accept the offer');

    $this->post($check, ['code' => $code])->assertSessionHasNoErrors();
    readOfferLetter($offer, isCopied: true);
    preg_match('/<form method="POST" action="([^"]+)"/', (string) $this->get($link)->assertSee('Sign and accept the offer')->getContent(), $form);
    $this->post(html_entity_decode($form[1]), signedAcceptance())->assertSessionHasNoErrors();

    expect($offer->fresh()->status)->toBe(OfferStatus::Accepted)
        ->and(AuditLog::query()->where('action', 'offer_accepted_by_candidate')->sole()->getAttribute('changes')['proved_by'])->toBe('emailed code');
});

test('while email is not set up the page shows the code, and the answer is not kept as proved by email', function (array $settings): void {
    config($settings);
    $offer = releasedOffer();
    $link = offerResponses()->linkForStaff($offer);

    $this->get($link)->assertSee('Get the code')->assertDontSee('we email a code')->assertDontSee('Sign and accept the offer');
    $this->post(offerResponses()->signed('portal.offers.code', $offer, isCopied: true))->assertSessionHasNoErrors();
    $code = session('codeOnPage');

    expect($code)->toMatch('/^\d{6}$/');
    Mail::assertNotQueued(CandidateStepUpCode::class);
    $this->get($link)->assertSee($code);

    $this->post(offerResponses()->signed('portal.offers.code.check', $offer, isCopied: true), ['code' => $code])->assertSessionHasNoErrors();
    readOfferLetter($offer, isCopied: true);
    $this->post(offerResponses()->signed('portal.offers.answer', $offer, isCopied: true, parameters: ['release' => 1]), signedAcceptance())->assertSessionHasNoErrors();

    expect($offer->fresh()->status)->toBe(OfferStatus::Accepted)
        ->and(offerResponses()->acceptanceOf($offer)->proved_by)->toBe('code on the page')
        ->and(AuditLog::query()->where('action', 'offer_accepted_by_candidate')->sole()->getAttribute('changes')['proved_by'])->toBe('code on the page')
        ->and(AuditLog::query()->where('action', 'portal_step_up_issued')->sole()->getAttribute('changes')['channel'])->toBe('page');
})->with([
    'email goes to the log file' => [['mail.default' => 'log']],
    'the mail server is the placeholder' => [['mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 2525]],
    'the outbound guard stops the email' => [['communications.outbound_guard.enabled' => true, 'communications.outbound_guard.allow_emails' => []]],
]);

test('a dummy code set until email works is the code of every offer page, whatever the mail settings say', function (): void {
    config(['portal.step_up.offer_dummy_code' => '123456']);
    $offer = releasedOffer();
    $link = offerResponses()->linkForStaff($offer);

    $this->get($link)->assertSee('Get the code')->assertDontSee('we email a code');
    $this->post(offerResponses()->signed('portal.offers.code', $offer, isCopied: true))->assertSessionHas('codeOnPage', '123456');
    Mail::assertNotQueued(CandidateStepUpCode::class);
    $this->post(offerResponses()->signed('portal.offers.code.check', $offer, isCopied: true), ['code' => '123456'])->assertSessionHasNoErrors();
    readOfferLetter($offer, isCopied: true);
    $this->post(offerResponses()->signed('portal.offers.answer', $offer, isCopied: true, parameters: ['release' => 1]), signedAcceptance())->assertSessionHasNoErrors();

    expect(offerResponses()->acceptanceOf($offer)->proved_by)->toBe('code on the page');
});

test('a dummy code that is not six digits counts as none', function (string $code): void {
    config(['portal.step_up.offer_dummy_code' => $code]);
    $offer = releasedOffer();

    $this->post(offerResponses()->signed('portal.offers.code', $offer, isCopied: true))->assertSessionMissing('codeOnPage');

    expect(Mail::queued(CandidateStepUpCode::class)->sole()->code)->toMatch('/^\d{6}$/');
})->with(['', '1234', 'abcdef']);

test('once email is set up the code is never shown on the page', function (): void {
    $offer = releasedOffer();

    $this->post(offerResponses()->signed('portal.offers.code', $offer, isCopied: true))->assertSessionMissing('codeOnPage');
    $code = Mail::queued(CandidateStepUpCode::class)->sole()->code;

    $this->get(offerResponses()->linkForStaff($offer))->assertSee('6-digit code from the email')->assertDontSee($code);
});

test('the code of one candidate does not open the answer of another offer', function (): void {
    $offer = releasedOffer();
    $other = Offer::factory()->create(['status' => OfferStatus::Released, 'offer_expiry' => null]);

    $this->post(offerResponses()->signed('portal.offers.code', $offer, isCopied: true));
    $code = Mail::queued(CandidateStepUpCode::class)->sole()->code;
    $this->post(offerResponses()->signed('portal.offers.code.check', $offer, isCopied: true), ['code' => $code])->assertSessionHasNoErrors();

    $this->post(offerResponses()->signed('portal.offers.answer', $other, isCopied: true, parameters: ['release' => 0]), signedAcceptance())
        ->assertSessionHasErrors('code');

    expect($other->fresh()->status)->toBe(OfferStatus::Released);
});

test('a copied link cannot be passed off as the emailed one', function (): void {
    $offer = releasedOffer();
    $answer = offerResponses()->signed('portal.offers.answer', $offer, isCopied: true, parameters: ['release' => 1]);

    expect($answer)->toContain('copied=1&');
    $this->post(str_replace('copied=1&', '', $answer), signedAcceptance())->assertNotFound();

    expect($offer->fresh()->status)->toBe(OfferStatus::Released);
});

test('the link can be sent again and copied from the offer\'s own pages, while it waits for an answer', function (string $page): void {
    $offer = releasedOffer();
    actingAs($this->user);

    Livewire::test($page, ['record' => $offer->getRouteKey()])->assertActionVisible('sendOfferLink')->assertActionVisible('copyOfferLink');

    lifecycleFixture(fn () => $offer->forceFill(['status' => OfferStatus::Accepted])->save());
    Livewire::test($page, ['record' => $offer->getRouteKey()])->assertActionHidden('sendOfferLink')->assertActionHidden('copyOfferLink');
})->with([ViewOffer::class, EditOffer::class]);

test('staff copy a link of their own to send on, and every copy is on record', function (): void {
    $offer = releasedOffer();
    actingAs($this->user);

    $page = Livewire::test(ListOffers::class)
        ->mountAction(TestAction::make('copyOfferLink')->table($offer))
        ->assertMountedActionModalSee(['Share on WhatsApp', 'we email a code to rahul@example.test']);

    expect($page->instance()->mountedActions[0]['data']['link'])->toContain('copied=1')
        ->and(AuditLog::query()->where('action', 'offer_link_copied')->sole()->user_id)->toBe($this->user->id);
});

test('there is no link to copy for a candidate without an email address, as the code could not reach them', function (): void {
    $offer = releasedOffer();
    $this->candidate->update(['email' => null]);
    actingAs($this->user);

    Livewire::test(ListOffers::class)
        ->mountAction(TestAction::make('copyOfferLink')->table($offer))
        ->assertActionNotMounted()
        ->assertNotified('No link for this offer');
});
