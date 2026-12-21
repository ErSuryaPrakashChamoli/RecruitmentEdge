<?php

use App\Enums\ApplicationStatus;
use App\Enums\CandidateStage;
use App\Enums\OfferStatus;
use App\Enums\RejectionCategory;
use App\Filament\Resources\Offers\Pages\ListOffers;
use App\Mail\CandidateOfferLink;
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
    Mail::fake();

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

test('releasing an offer emails the candidate a link that shows it', function (): void {
    $offer = releasedOffer();

    Mail::assertQueued(CandidateOfferLink::class, function (CandidateOfferLink $mail) use ($offer): bool {
        $this->get($mail->url)->assertOk()->assertSee($offer->offer_code)->assertSee('Accept the offer');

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

    $this->post(offerAnswerUrl($offer), ['answer' => 'accept', 'agree' => '1'])->assertSessionHas('status');

    $audit = AuditLog::query()->where('action', 'offer_accepted_by_candidate')->sole();

    expect($offer->fresh()->status)->toBe(OfferStatus::Accepted)
        ->and($this->application->fresh()->current_stage)->toBe(CandidateStage::OfferAccepted)
        ->and($this->application->joining()->exists())->toBeTrue()
        ->and($audit->actor_kind)->toBe('candidate')
        ->and($audit->actor->is($this->candidate))->toBeTrue()
        ->and($audit->user_id)->toBeNull()
        ->and($audit->getAttribute('changes')['letter_sha256'])->toBe(offerResponses()->letter($offer)->sha256);

    $this->get(offerResponses()->link($offer->fresh()))->assertOk()->assertSee('You have already accepted this offer.')->assertDontSee('Accept the offer');
});

test('accepting needs the box to be ticked', function (): void {
    $offer = releasedOffer();

    $this->post(offerAnswerUrl($offer), ['answer' => 'accept'])->assertSessionHasErrors('agree');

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

    // The release in the body must not stand in for the signed one.
    $this->post($oldPage, ['answer' => 'accept', 'agree' => '1', 'release' => 2])->assertSessionHasErrors('answer');
    expect($offer->fresh()->status)->toBe(OfferStatus::Released);

    Mail::assertQueued(CandidateOfferLink::class, 2);

    $this->post(offerAnswerUrl($offer->fresh()), ['answer' => 'accept', 'agree' => '1']);
    expect($offer->fresh()->status)->toBe(OfferStatus::Accepted);
});

test('an offer that was withdrawn shows no terms and takes no answer', function (): void {
    $offer = releasedOffer();
    $page = offerAnswerUrl($offer);
    app(OfferService::class)->moveTo($offer, OfferStatus::Withdrawn, $this->manager);

    $this->get(offerResponses()->link($offer))->assertOk()->assertSee('no longer open')->assertDontSee('Salary per year');
    $this->post($page, ['answer' => 'accept', 'agree' => '1'])->assertSessionHasErrors('answer');

    expect($offer->fresh()->status)->toBe(OfferStatus::Withdrawn);
});

test('the link stops working after the last date of the offer', function (): void {
    $offer = releasedOffer();
    $link = offerResponses()->link($offer);
    $page = offerAnswerUrl($offer);

    $this->travelTo(MetricPeriod::now()->addDays(8));

    $this->get($link)->assertStatus(410)->assertDontSee('Rahul Verma')->assertDontSee('Salary per year');
    $this->post($page, ['answer' => 'accept', 'agree' => '1'])->assertNotFound();
    expect(fn () => offerResponses()->accept($offer, 1))->toThrow(DomainException::class, 'no longer open')
        ->and(fn () => offerResponses()->sendLink($offer))->toThrow(DomainException::class, 'last date');
});

test('nothing opens without the signature, and a link opens its own offer only', function (): void {
    $offer = releasedOffer();
    $other = Offer::factory()->create(['status' => OfferStatus::Released]);

    $this->get(route('portal.offers.show', ['offer' => $offer->offer_code]))->assertNotFound();
    $this->get(route('portal.offers.letter', ['offer' => $offer->offer_code]))->assertNotFound();
    $this->post(route('portal.offers.answer', ['offer' => $offer->offer_code, 'release' => 1]), ['answer' => 'accept', 'agree' => '1'])->assertNotFound();
    $this->get(str_replace($offer->offer_code, $other->offer_code, offerResponses()->link($offer)))->assertNotFound();

    expect($offer->fresh()->status)->toBe(OfferStatus::Released);
});

test('the candidate downloads the letter as it was issued', function (): void {
    $offer = releasedOffer();
    $url = URL::temporarySignedRoute('portal.offers.letter', now()->addHour(), ['offer' => $offer->offer_code]);

    expect($this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent())->toBe(offerResponses()->letter($offer)->contents());
});

test('staff can send the link again but never see it', function (): void {
    $offer = releasedOffer();
    actingAs($this->user);

    Livewire::test(ListOffers::class)
        ->mountAction(TestAction::make('sendOfferLink')->table($offer))
        ->assertMountedActionModalDontSee('signature=')
        ->callMountedAction()
        ->assertNotified('Offer link sent');

    Mail::assertQueued(CandidateOfferLink::class, 2);
});
