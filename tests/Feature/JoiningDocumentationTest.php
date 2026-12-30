<?php

use App\Enums\DocumentationStatus;
use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\HumiqHandoverStatus;
use App\Enums\JoiningStatus;
use App\Enums\JoiningStep;
use App\Enums\OfferStatus;
use App\Events\OfferAccepted;
use App\Filament\Resources\CandidateJoinings\Pages\ListCandidateJoinings;
use App\Filament\Resources\CandidateJoinings\Pages\OnboardingDetails;
use App\Filament\Resources\CandidateJoinings\Pages\ViewCandidateJoining;
use App\Filament\Resources\CandidateJoinings\RelationManagers\DocumentsRelationManager;
use App\Filament\Resources\Candidates\RelationManagers\DocumentsRelationManager as CandidateDocumentsRelationManager;
use App\Mail\CandidatePreboardingLink;
use App\Models\AuditLog;
use App\Models\CandidateApplication;
use App\Models\CandidateDocument;
use App\Models\CandidateJoining;
use App\Models\CandidateOnboardingDetail;
use App\Models\CandidatePortalAccount;
use App\Models\HumiqHandover;
use App\Models\Offer;
use App\Services\CandidateJoiningService;
use App\Services\CandidateOnboardingService;
use App\Services\CandidatePortalService;
use App\Services\Integrations\Humiq\HumiqHandovers;
use App\Services\JoiningVerificationService;
use App\Services\OfferService;
use App\Services\RecruitmentActionCenterService;
use Database\Factories\CandidateOnboardingDetailFactory;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Feature\Api\HumiqWorld;

use function Pest\Laravel\actingAs;

/*
 * From the accepted offer to the hand-over (owner, 2026-12-21): the candidate is asked for their details by themselves and
 * reminded, the recruiter verifies every document and the details or sends a document back, and nobody is handed over to
 * HumIQ before that.
 */
beforeEach(function (): void {
    // Half past two in the afternoon in India.
    $this->travelTo(Carbon::parse('2026-12-14T09:00:00Z'));
    $this->humiq = HumiqWorld::build($this->tenant);
    HumiqWorld::fakeHumiq(HumiqWorld::accepted());
    Mail::fake();
});

/**
 * The fixture hire with everything filled in and uploaded, and nothing verified yet.
 */
function submittedJoining(): CandidateJoining
{
    $joining = HumiqWorld::readyForHandover(hasJoined: false);
    $joining->candidateApplication->candidate->onboardingDetail->update(['requested_at' => now()->subDays(2), 'submitted_at' => now()->subDay(), 'details_verified_at' => null]);
    CandidateDocument::query()->get()->each->update(['status' => DocumentStatus::Submitted, 'verified_at' => null]);

    return $joining->fresh();
}

/**
 * A joining whose candidate was asked for their details today and gave nothing yet.
 */
function askedJoining(string $joinsOn): CandidateJoining
{
    $joining = CandidateJoining::factory()->create(['expected_doj' => $joinsOn]);
    $candidateId = $joining->candidateApplication->candidate_id;
    CandidatePortalAccount::factory()->create(['candidate_id' => $candidateId]);
    CandidateOnboardingDetail::factory()->blank()->requested()->create(['candidate_id' => $candidateId]);

    return $joining;
}

describe('the form goes out by itself', function (): void {
    test('as soon as the offer is accepted, and only once', function (): void {
        $offer = HumiqWorld::offer(OfferStatus::Released);
        $candidate = $offer->candidateApplication->candidate;

        app(OfferService::class)->moveTo($offer, OfferStatus::Accepted, $this->humiq->releaser);
        OfferAccepted::dispatch($offer->fresh());

        expect(Mail::queued(CandidatePreboardingLink::class)->sole()->hasTo($candidate->email))->toBeTrue()
            ->and($candidate->onboardingDetail()->sole())->requested_at->not->toBeNull()->requested_by->toBeNull()
            ->and($offer->candidateApplication->joining()->sole()->documentationStatus())->toBe(DocumentationStatus::Waiting);
    });

    test('the recruiter is told when the candidate has no email address', function (): void {
        $offer = HumiqWorld::offer(OfferStatus::Released);
        $offer->candidateApplication->candidate->update(['email' => null]);
        $recruiter = HumiqWorld::recruiterOf($offer->candidateApplication);

        app(OfferService::class)->moveTo($offer, OfferStatus::Accepted, $this->humiq->releaser);

        Mail::assertNotQueued(CandidatePreboardingLink::class);
        expect(bellOf($recruiter)['Joining details not asked for yet'] ?? null)->toContain('needs a valid email address')
            ->and($offer->candidateApplication->joining()->sole()->documentationStatus())->toBe(DocumentationStatus::NotAsked);
    });

    test('a person who once dropped out is asked again: what they gave stays, but has to be verified anew', function (): void {
        $before = HumiqWorld::readyForHandover();
        $candidate = $before->candidateApplication->candidate;
        lifecycleFixture(fn () => $before->forceFill(['status' => JoiningStatus::Dropout])->save());
        $application = CandidateApplication::factory()->create(['candidate_id' => $candidate->id]);
        $offer = Offer::factory()->create(['candidate_application_id' => $application->id, 'status' => OfferStatus::Released, 'offer_expiry' => now()->addWeek(), 'expected_joining_date' => now()->addMonth()]);

        app(OfferService::class)->moveTo($offer, OfferStatus::Accepted, $this->humiq->releaser);

        Mail::assertQueued(CandidatePreboardingLink::class, 1);
        expect($candidate->onboardingDetail()->sole())->details_verified_at->toBeNull()->submitted_at->toBeNull()
            ->details()->toEqual(CandidateOnboardingDetailFactory::complete());
    });
});

describe('reminders', function (): void {
    test('come every week, and every three days once the joining is near', function (string $joinsOn, int $days, int $reminders): void {
        askedJoining($joinsOn);

        foreach (range(1, $days) as $day) {
            // The task runs every hour; ten in the morning and noon in India are both in its window.
            $this->travelTo(Carbon::parse('2026-12-14T04:30:00Z')->addDays($day));
            $this->artisan('joinings:remind-details')->assertSuccessful();
            $this->travel(2)->hours();
            $this->artisan('joinings:remind-details')->assertSuccessful();
        }

        expect(Mail::queued(CandidatePreboardingLink::class))->toHaveCount($reminders)
            ->each(fn ($mail) => $mail->isReminder->toBeTrue());
    })->with([
        'far away: not on the sixth day' => ['2027-03-01', 6, 0],
        'far away: on the seventh and fourteenth' => ['2027-03-01', 15, 2],
        'near: not on the second day' => ['2026-12-24', 2, 0],
        'near: on the third, sixth and ninth, and no more once the joining date has passed' => ['2026-12-24', 20, 3],
    ]);

    test('are not sent when there is nothing to wait for', function (Closure $change): void {
        $joining = askedJoining('2026-12-24');
        lifecycleFixture(fn () => $change($joining));
        $this->travelTo(Carbon::parse('2026-12-18T05:00:00Z'));

        $this->artisan('joinings:remind-details')->assertSuccessful();

        Mail::assertNothingQueued();
    })->with([
        'submitted' => [fn (CandidateJoining $joining) => CandidateOnboardingDetail::query()->sole()->update(['submitted_at' => now()])],
        'dropped out' => [fn (CandidateJoining $joining) => $joining->forceFill(['status' => JoiningStatus::Dropout])->save()],
        'portal access taken away' => [fn (CandidateJoining $joining) => CandidatePortalAccount::query()->sole()->forceFill(['is_active' => false])->save()],
        'everything filled in and verified by the recruiter' => [function (CandidateJoining $joining): void {
            CandidateOnboardingDetail::query()->sole()->update(['details_verified_at' => now()]);
            $joining->update(['documents_status' => DocumentStatus::Verified]);
        }],
    ]);

    test('wait for the morning', function (): void {
        askedJoining('2026-12-24');
        $this->travelTo(Carbon::parse('2026-12-18T14:00:00Z'));

        $this->artisan('joinings:remind-details')->assertSuccessful();

        Mail::assertNothingQueued();
    });
});

describe('the recruiter\'s check', function (): void {
    test('a hand-over waits until every document and the details are verified', function (): void {
        $joining = submittedJoining();
        $recruiter = HumiqWorld::recruiterOf($joining->candidateApplication);
        actingAs($recruiter);

        expect($joining->documentationStatus())->toBe(DocumentationStatus::ToVerify)
            ->and(fn () => app(HumiqHandovers::class)->handOver($joining, $this->humiq->admin))->toThrow(DomainException::class, 'Not verified yet: ID Proof, Address Proof, Education Certificate, Experience Letter.');

        foreach (CandidateDocument::query()->get() as $document) {
            Livewire::test(DocumentsRelationManager::class, ['ownerRecord' => $joining, 'pageClass' => OnboardingDetails::class])
                ->callAction(TestAction::make('verify')->table($document))->assertNotified('Document verified');
        }

        expect($joining->fresh()->documents_status)->toBe(DocumentStatus::Verified)
            ->and(fn () => app(HumiqHandovers::class)->handOver($joining->fresh(), $this->humiq->admin))->toThrow(DomainException::class, "The candidate's details are not verified yet.");

        Livewire::test(OnboardingDetails::class, ['record' => $joining->getRouteKey()])
            ->callAction('verifyJoiningDetails')->assertNotified('Joining details verified')
            ->assertSee("by {$recruiter->employee->fullName()}")
            ->assertActionHidden('verifyJoiningDetails');

        expect($joining->fresh()->documentationStatus())->toBe(DocumentationStatus::Verified)
            ->and(AuditLog::query()->where('action', 'onboarding_details_verified')->sole()->user_id)->toBe($recruiter->id);

        assetsReadyFor($joining);

        expect(app(CandidateJoiningService::class)->markJoined($joining->fresh(), now())->status)->toBe(JoiningStatus::Joined)
            ->and(app(HumiqHandovers::class)->handOver($joining->fresh(), $this->humiq->admin))->toBeInstanceOf(HumiqHandover::class)
            ->and($joining->fresh()->documentationStatus())->toBe(DocumentationStatus::HandedOver);
    });

    test('the onboarding page names what is not verified yet, up to the moment that everything is', function (): void {
        $joining = submittedJoining();
        actingAs($this->humiq->admin);
        $page = Livewire::test(OnboardingDetails::class, ['record' => $joining->getRouteKey()])
            ->assertSee('Not verified yet: ID Proof, Address Proof, Education Certificate, Experience Letter.')
            ->assertSee("The candidate's details are not verified yet.")
            ->assertDontSee('this person can be handed over');

        foreach (CandidateDocument::query()->get() as $document) {
            Livewire::test(DocumentsRelationManager::class, ['ownerRecord' => $joining, 'pageClass' => OnboardingDetails::class])
                ->callAction(TestAction::make('verify')->table($document))->assertDispatched(CandidateDocumentsRelationManager::DOCUMENTS_CHECKED);
        }

        $page->dispatch(CandidateDocumentsRelationManager::DOCUMENTS_CHECKED)->assertDontSee('Not verified yet')
            ->callAction('verifyJoiningDetails')
            ->assertSee('Nothing is missing: this person can be handed over.');
    });

    test('a paper given before the joining is in the same list and has to be verified too', function (): void {
        $joining = HumiqWorld::readyForHandover();
        $early = CandidateDocument::factory()->forCandidate($joining->candidateApplication->candidate)->create(['document_type' => DocumentType::PhotoId, 'status' => DocumentStatus::Submitted]);
        actingAs($this->humiq->admin);

        expect(app(HumiqHandovers::class)->problems($joining->fresh()))->toBe(['Not verified yet: Photo ID.'])
            ->and($joining->fresh()->documentationStatus())->not->toBe(DocumentationStatus::Verified);
        Livewire::test(DocumentsRelationManager::class, ['ownerRecord' => $joining, 'pageClass' => OnboardingDetails::class])
            ->assertCanSeeTableRecords([$early])
            ->callAction(TestAction::make('verify')->table($early));

        expect(app(HumiqHandovers::class)->problems($joining->fresh()))->toBe([]);
    });

    test('details are not verified while something is missing, and have to be verified again once they change', function (): void {
        $joining = submittedJoining();
        $candidate = $joining->candidateApplication->candidate;
        $verification = app(JoiningVerificationService::class);
        $onboarding = app(CandidateOnboardingService::class);

        $onboarding->save($candidate, ['family' => []]);
        expect(fn () => $verification->verifyDetails($joining, $this->humiq->admin))->toThrow(DomainException::class, 'Family: at least one family member.');

        $onboarding->save($candidate, ['family' => CandidateOnboardingDetailFactory::complete()['family']]);
        $verification->verifyDetails($joining, $this->humiq->admin);
        expect($candidate->onboardingDetail()->sole()->details_verified_at)->not->toBeNull();

        $onboarding->save($candidate, ['personal' => [...CandidateOnboardingDetailFactory::complete()['personal'], 'nationality' => 'Other']]);
        expect($candidate->onboardingDetail()->sole()->details_verified_at)->toBeNull();
    });

    test('a recruiter of another team verifies and rejects nothing', function (): void {
        $joining = submittedJoining();
        $document = CandidateDocument::query()->firstOrFail();
        $stranger = staffMember('recruiter');
        $verification = app(JoiningVerificationService::class);

        expect(fn () => $verification->verifyDocument($document, $stranger))->toThrow(DomainException::class, 'You cannot')
            ->and(fn () => $verification->keepToSendBack($document, $stranger, 'Blurred'))->toThrow(DomainException::class, 'You cannot')
            ->and(fn () => $verification->verifyDetails($joining, $stranger))->toThrow(DomainException::class, 'You cannot')
            ->and($document->fresh()->status)->toBe(DocumentStatus::Submitted);
    });
});

describe('something to correct', function (): void {
    test('a rejected document goes back to the candidate with the reason, who uploads a new one and submits again', function (): void {
        $joining = submittedJoining();
        $candidate = $joining->candidateApplication->candidate;
        $account = CandidatePortalAccount::factory()->create(['candidate_id' => $candidate->id]);
        $refused = CandidateDocument::query()->where('document_type', DocumentType::AddressProof)->sole();
        actingAs(HumiqWorld::recruiterOf($joining->candidateApplication));

        Livewire::test(DocumentsRelationManager::class, ['ownerRecord' => $joining, 'pageClass' => ViewCandidateJoining::class])
            ->mountAction(TestAction::make('notCorrect')->table($refused))->callMountedAction()->assertHasFormErrors(['reason' => 'required'])
            ->fillForm(['reason' => 'The photo is blurred'])->callMountedAction()->assertNotified('Kept to send back')
            ->callAction(TestAction::make('sendBack')->table())->assertNotified('Document sent back')
            ->assertActionHidden(TestAction::make('notCorrect')->table($refused))
            ->assertActionHidden(TestAction::make('sendBack')->table());

        expect($refused->fresh())->status->toBe(DocumentStatus::Rejected)->rejection_reason->toBe('The photo is blurred')
            ->and($joining->fresh()->documentationStatus())->toBe(DocumentationStatus::Waiting);
        Mail::queued(CandidatePreboardingLink::class)->sole()->assertSeeInHtml('Address Proof: The photo is blurred');

        auth()->logout();
        actingAs($account, 'candidate');
        $this->get(route('portal.preboarding.show'))->assertOk()->assertSee('Address Proof: The photo is blurred')->assertSee('Still needed: Address proof');
        $this->post(route('portal.preboarding.submit'))->assertSessionHasErrors('preboarding');

        app(CandidatePortalService::class)->uploadDocument($account, UploadedFile::fake()->create('address.pdf', 20, 'application/pdf'), DocumentType::AddressProof);
        $this->get(route('portal.preboarding.show'))->assertDontSee('The photo is blurred');
        $this->post(route('portal.preboarding.submit'))->assertSessionHasNoErrors();

        expect($joining->fresh()->documentationStatus())->toBe(DocumentationStatus::ToVerify);
    });

    test('a document that HumIQ sent back is asked of the candidate with the recruiter\'s own words', function (): void {
        $handover = HumiqWorld::handOverAsFixture($this->humiq->admin);
        HumiqWorld::postFixture($this->humiq->connection, 'document.correction_requested')->assertStatus(202);
        $document = CandidateDocument::query()->where('document_type', DocumentType::IdProof)->sole();
        actingAs(HumiqWorld::recruiterOf($handover->candidateApplication));

        Livewire::test(DocumentsRelationManager::class, ['ownerRecord' => $handover->joining, 'pageClass' => ViewCandidateJoining::class])
            ->callAction(TestAction::make('notCorrect')->table($document), ['reason' => 'Please scan both sides'])
            ->callAction(TestAction::make('sendBack')->table());

        $mail = Mail::queued(CandidatePreboardingLink::class)->sole();
        $mail->assertSeeInHtml('ID Proof: Please scan both sides')->assertDontSeeInHtml('get ready for you to join');
        expect($handover->joining->fresh()->status)->toBe(JoiningStatus::Joined);

        // They have joined already, and can still put it right and submit again.
        auth()->logout();
        $account = CandidatePortalAccount::query()->sole();
        actingAs($account, 'candidate');
        $this->get(route('portal.preboarding.show'))->assertOk()->assertSee('ID Proof: Please scan both sides')->assertDontSee('before you join');
        app(CandidatePortalService::class)->uploadDocument($account, UploadedFile::fake()->create('id.pdf', 20, 'application/pdf'), DocumentType::IdProof);
        $this->post(route('portal.preboarding.submit'))->assertSessionHasNoErrors();
        expect(app(HumiqHandovers::class)->problems($handover->joining->fresh()))->toBe(['Not verified yet: ID Proof.']);
    });

    test('a document is rejected all the same when the candidate cannot be emailed, and the recruiter is told so', function (): void {
        $joining = submittedJoining();
        $joining->candidateApplication->candidate->update(['email' => null]);
        $document = CandidateDocument::query()->firstOrFail();

        app(JoiningVerificationService::class)->keepToSendBack($document, $this->humiq->admin, 'Expired');

        expect(app(JoiningVerificationService::class)->sendBack($joining->candidateApplication->candidate, $this->humiq->admin)['problem'])->toContain('needs a valid email address')
            ->and($document->fresh()->status)->toBe(DocumentStatus::Rejected);
        Mail::assertNothingQueued();
    });

    test('a note on the details reaches the candidate and stands until they submit again', function (): void {
        $joining = submittedJoining();
        $account = CandidatePortalAccount::factory()->create(['candidate_id' => $joining->candidateApplication->candidate_id]);
        actingAs($this->humiq->admin);

        Livewire::test(OnboardingDetails::class, ['record' => $joining->getRouteKey()])
            ->callAction('requestPreboarding', ['note' => 'The PAN does not match your PAN card'])->assertNotified('Preboarding link sent');

        Mail::queued(CandidatePreboardingLink::class)->sole()->assertSeeInHtml('The PAN does not match your PAN card');
        auth()->logout();
        actingAs($account, 'candidate');
        $this->get(route('portal.preboarding.show'))->assertSee('The PAN does not match your PAN card');
        $this->post(route('portal.preboarding.submit'))->assertSessionHasNoErrors();

        expect(CandidateOnboardingDetail::query()->sole()->correction_note)->toBeNull();
    });
});

test('somebody marked as joined is handed over to HumIQ from the list, which names it as the next step', function (): void {
    $joining = HumiqWorld::readyForHandover();
    actingAs($this->humiq->admin);
    $handOver = TestAction::make('handOverToHumiq')->table($joining);

    Livewire::test(ListCandidateJoinings::class)
        ->assertTableColumnStateSet('next_step', JoiningStep::HandOver->heading(), $joining)
        ->assertActionHidden(TestAction::make('markJoined')->table($joining))
        ->assertActionHidden(TestAction::make('confirmJoining')->table($joining))
        ->assertActionHasLabel($handOver, 'Hand over to HumIQ')
        ->callAction($handOver)
        // Owner, 2026-12-28: HumIQ has the person now, so nothing is left to press here.
        ->assertActionHidden($handOver)
        ->assertActionHidden(TestAction::make('markDocumentsCompleted')->table($joining))
        ->assertActionHidden(TestAction::make('markOnboardingCompleted')->table($joining))
        ->assertActionHidden(TestAction::make('convertToEmployee')->table($joining))
        ->assertTableColumnStateSet('next_step', 'All done', $joining);

    expect(HumiqHandover::query()->where('candidate_joining_id', $joining->id)->exists())->toBeTrue();
});

describe('the documentation status', function (): void {
    test('is the same on the joining and in the list', function (?DocumentationStatus $status, Closure $change): void {
        $joining = submittedJoining();
        lifecycleFixture(fn () => $change($joining));
        $found = collect(DocumentationStatus::cases())->filter(fn (DocumentationStatus $case): bool => CandidateJoining::query()->whereDocumentation($case)->exists());

        expect($joining->fresh()->documentationStatus())->toBe($status)
            ->and($found->values()->all())->toBe($status !== null ? [$status] : []);
    })->with([
        'nobody asked' => [DocumentationStatus::NotAsked, fn () => CandidateOnboardingDetail::query()->sole()->update(['requested_at' => null, 'submitted_at' => null, 'all_in_at' => null])],
        'no details at all' => [DocumentationStatus::NotAsked, fn () => CandidateOnboardingDetail::query()->delete()],
        'asked' => [DocumentationStatus::Waiting, fn () => CandidateOnboardingDetail::query()->sole()->update(['submitted_at' => null, 'all_in_at' => null])],
        'everything in, but Submit not pressed' => [DocumentationStatus::ToVerify, fn () => CandidateOnboardingDetail::query()->sole()->update(['submitted_at' => null])],
        'submitted' => [DocumentationStatus::ToVerify, fn () => null],
        'only the details verified' => [DocumentationStatus::ToVerify, fn () => CandidateOnboardingDetail::query()->sole()->update(['details_verified_at' => now()])],
        'all verified' => [DocumentationStatus::Verified, function (CandidateJoining $joining): void {
            CandidateOnboardingDetail::query()->sole()->update(['details_verified_at' => now()]);
            $joining->update(['documents_status' => DocumentStatus::Verified]);
        }],
        'handed over' => [DocumentationStatus::HandedOver, fn (CandidateJoining $joining) => handedOver($joining, [])],
        'handed over and joined' => [DocumentationStatus::HandedOver, function (CandidateJoining $joining): void {
            handedOver($joining, []);
            $joining->forceFill(['status' => JoiningStatus::Joined])->save();
        }],
        'sent back by HumIQ' => [DocumentationStatus::ToVerify, fn (CandidateJoining $joining) => handedOver($joining, ['action_by' => 'sender'])],
        'dropped out' => [null, fn (CandidateJoining $joining) => $joining->forceFill(['status' => JoiningStatus::Dropout])->save()],
    ]);

    test('shows in the joinings list, which can be narrowed to what waits for the recruiter', function (): void {
        $joining = submittedJoining();
        $other = askedJoining('2027-01-20');
        $recruiter = HumiqWorld::recruiterOf($joining->candidateApplication, staffMember('manager'));
        $toVerify = fn ($user): ?int => app(RecruitmentActionCenterService::class)->pendingWork($user)->firstWhere('key', 'joining_details_to_verify')['count'] ?? null;
        actingAs($this->humiq->admin);

        Livewire::test(ListCandidateJoinings::class)
            ->assertTableColumnFormattedStateSet('documentation', 'To verify', $joining)
            ->assertTableColumnFormattedStateSet('documentation', 'Waiting for candidate', $other)
            ->filterTable('documentation', DocumentationStatus::ToVerify->value)
            ->assertCanSeeTableRecords([$joining])->assertCanNotSeeTableRecords([$other]);

        // Whoever leads the recruiter sees it in the list, but it does not wait for them.
        expect($toVerify($recruiter))->toBe(1)
            ->and($toVerify($recruiter->employee->reportsTo->user))->toBeNull();
    });
});

/**
 * @param  array<string, mixed>  $change
 */
function handedOver(CandidateJoining $joining, array $change): void
{
    HumiqHandover::query()->create([
        'integration_connection_id' => test()->humiq->connection->id, 'reference' => 'HO-2026-000009', 'status' => HumiqHandoverStatus::Sent, 'handed_over_at' => now(),
        'candidate_application_id' => $joining->candidate_application_id, 'candidate_joining_id' => $joining->id,
        'candidate_id' => $joining->candidateApplication->candidate_id, 'offer_id' => $joining->offer_id, ...$change,
    ]);
}
