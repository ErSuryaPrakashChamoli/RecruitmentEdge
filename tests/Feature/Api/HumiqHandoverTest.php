<?php

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\HumiqEventType;
use App\Enums\HumiqHandoverStatus;
use App\Enums\HumiqJoiningStatus;
use App\Enums\InboundWebhookStatus;
use App\Enums\IntegrationOutboxStatus;
use App\Enums\JoiningStatus;
use App\Enums\OfferStatus;
use App\Filament\Pages\HumiqIntegration;
use App\Filament\Resources\CandidateJoinings\Pages\ViewCandidateJoining;
use App\Filament\Resources\Candidates\CandidateResource;
use App\Filament\Resources\Candidates\Pages\ViewCandidate;
use App\Models\AuditLog;
use App\Models\Candidate;
use App\Models\CandidateDocument;
use App\Models\CandidateJoining;
use App\Models\CandidateOnboardingDetail;
use App\Models\Employee;
use App\Models\HumiqEmployeeLink;
use App\Models\HumiqHandover;
use App\Models\InboundWebhookEvent;
use App\Models\IntegrationDocumentTransfer;
use App\Models\IntegrationOutboxEvent;
use App\Models\Offer;
use App\Models\User;
use App\Services\CandidateJoiningService;
use App\Services\CandidateOnboardingService;
use App\Services\EmployeeConversionService;
use App\Services\Integrations\Humiq\HumiqConnectionService;
use App\Services\Integrations\Humiq\HumiqDelivery;
use App\Services\Integrations\Humiq\HumiqHandovers;
use App\Services\JoiningVerificationService;
use App\Services\Metrics\MetricPeriod;
use App\Services\OfferService;
use Database\Factories\IntegrationConnectionFactory;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Api\HumiqWorld;

/*
 * HumIQ hand-over contract 1.1, RMS side: an authorised user approves the formal hand-over of an
 * accepted offer once RMS's own steps are done, RMS sends candidate.handed_over with its reference,
 * HumIQ's acknowledgements (on hold, refused, document correction) show who must act, and the
 * hand-over is read back from HumIQ's status endpoint daily and after anything RMS could not apply.
 */
beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-12-14T09:00:00Z'));
    $this->humiq = HumiqWorld::build($this->tenant);
    HumiqWorld::fakeHumiq(HumiqWorld::accepted());
});

test('an authorised user hands an accepted offer over: RMS sends candidate.handed_over with its reference and keeps who approved it', function (): void {
    $joining = HumiqWorld::readyForHandover();
    $this->actingAs($this->humiq->admin);

    Livewire::test(ViewCandidateJoining::class, ['record' => $joining->getRouteKey()])
        ->callAction('handOverToHumiq')
        ->assertNotified('Hand-over HO-2026-000001 sent to HumIQ');

    $handover = HumiqHandover::query()->sole();
    $event = IntegrationOutboxEvent::query()->sole();
    $sent = HumiqWorld::sentEvents()[0];
    $audit = AuditLog::query()->where('action', 'humiq_handover_approved')->sole();

    expect($handover)->reference->toBe('HO-2026-000001')->status->toBe(HumiqHandoverStatus::Sent)
        ->approved_by->toBe($this->humiq->admin->id)->outbox_event_id->toBe($event->id)
        ->and($event)->event_type->toBe(HumiqEventType::CandidateHandedOver)->status->toBe(IntegrationOutboxStatus::Delivered)
        ->and($sent)->event_type->toBe('candidate.handed_over')->event_id->toBe($event->event_id)
        ->and(array_keys($sent['data']))->toBe(['candidate', 'application_id', 'requisition_id', 'offer', 'position', 'manager', 'onboarding', 'handover', 'documents'])
        ->and($sent['data']['handover'])->toBe(['reference' => 'HO-2026-000001', 'handed_over_at' => '2026-12-14T09:00:00+00:00', 'preboarding_completed_at' => '2026-12-13T17:00:00+00:00'])
        ->and($sent['data']['offer'])->toMatchArray(['id' => 'OFR-2026-000101', 'status' => 'accepted', 'expected_joining_date' => '2027-01-04', 'ctc' => '1200000.00', 'currency' => 'INR'])
        ->and($sent['data']['documents'])->toHaveCount(1)
        ->and($sent['data']['documents'][0])->toMatchArray(['type' => 'id_proof', 'sha256' => hash('sha256', "%PDF-1.4 fixture ID proof\n"), 'verified' => true, 'mime_type' => 'application/pdf'])
        ->and($sent['data']['documents'][0]['id'])->toMatch('/^DOC-[0-9A-F]{24}$/')
        ->and($audit)->user_id->toBe($this->humiq->admin->id)
        ->and($audit->changes)->toMatchArray(['reference' => 'HO-2026-000001', 'event_id' => $event->event_id, 'approved_by_user_id' => $this->humiq->admin->id])
        // HumIQ hears the reference and the times, never who approved it.
        ->and(str_contains(json_encode($sent), (string) $this->humiq->admin->email))->toBeFalse();
});

test('the approver sees the yearly CTC HumIQ will receive, when they may see pay', function (): void {
    $joining = HumiqWorld::readyForHandover();
    $this->actingAs($this->humiq->admin);

    Livewire::test(ViewCandidateJoining::class, ['record' => $joining->getRouteKey()])
        ->mountAction('handOverToHumiq')
        ->assertMountedActionModalSee(['CTC sent: ₹12,00,000 a year (₹1,00,000 a month)', 'works out the salary breakup']);

    $this->humiq->admin->roles->each(fn ($role) => $role->revokePermissionTo('compensation.view'));
    $this->actingAs($this->humiq->admin->fresh());

    Livewire::test(ViewCandidateJoining::class, ['record' => $joining->getRouteKey()])
        ->mountAction('handOverToHumiq')
        ->assertMountedActionModalSee('creates an upcoming joiner')
        ->assertMountedActionModalDontSee('CTC sent');
});

test('a hand-over after the offer events goes out after them, in order, for the same candidate', function (): void {
    $offer = $this->humiq->release(HumiqWorld::offer());
    $offer->candidateApplication->requisition->update(['reporting_manager_id' => $this->humiq->releaser->id]);
    app(OfferService::class)->moveTo($offer->fresh(), OfferStatus::Accepted, $this->humiq->releaser);
    $joining = CandidateJoining::query()->where('offer_id', $offer->id)->sole();
    app(CandidateJoiningService::class)->confirm($joining);
    HumiqWorld::fillOnboarding($joining->refresh());
    CandidateDocument::factory()->create(['candidate_id' => $joining->candidateApplication->candidate_id, 'document_type' => DocumentType::IdProof, 'status' => DocumentStatus::Verified]);
    assetsReadyFor($joining);
    app(CandidateJoiningService::class)->markJoined($joining->fresh(), now());

    app(HumiqHandovers::class)->handOver($joining->fresh(), $this->humiq->admin);

    expect(array_column(HumiqWorld::sentEvents(), 'event_type'))->toBe(['offer.released', 'offer.accepted', 'candidate.handed_over'])
        ->and(HumiqWorld::sentEvents()[2]['data']['handover']['reference'])->toBe(HumiqHandover::query()->sole()->reference);
});

test('RMS\'s checks hold a hand-over back until its own steps are complete', function (Closure $change, string $problem): void {
    $joining = HumiqWorld::readyForHandover();
    lifecycleFixture(fn () => $change($joining));

    expect(fn () => app(HumiqHandovers::class)->handOver($joining->fresh(), $this->humiq->admin))->toThrow(DomainException::class, $problem)
        ->and(HumiqHandover::query()->exists())->toBeFalse()
        ->and(IntegrationOutboxEvent::query()->exists())->toBeFalse()
        ->and(Http::recorded())->toHaveCount(0);
})->with([
    'not marked as joined' => [fn (CandidateJoining $joining) => $joining->forceFill(['status' => JoiningStatus::Confirmed, 'actual_doj' => null])->save(), 'not marked as joined yet'],
    'a document nobody verified' => [fn () => CandidateDocument::query()->where('document_type', DocumentType::AddressProof)->sole()->update(['status' => DocumentStatus::Submitted]), 'Not verified yet: Address Proof.'],
    'details nobody verified' => [fn () => CandidateOnboardingDetail::query()->sole()->update(['details_verified_at' => null]), 'details are not verified yet'],
    'offer withdrawn' => [fn (CandidateJoining $joining) => Offer::query()->findOrFail($joining->offer_id)->forceFill(['status' => OfferStatus::Withdrawn])->save(), 'offer is not accepted'],
    'offer without a CTC' => [fn (CandidateJoining $joining) => Offer::query()->findOrFail($joining->offer_id)->forceFill(['offered_ctc' => null])->save(), 'The offer has no CTC'],
    'joining closed' => [fn (CandidateJoining $joining) => $joining->forceFill(['status' => JoiningStatus::Dropout])->save(), 'The joining is Dropout'],
]);

test('the hand-over is offered once the person joined, and HumIQ gets the day they did', function (): void {
    $joining = HumiqWorld::readyForHandover(hasJoined: false);
    $this->actingAs($this->humiq->admin);
    Livewire::test(ViewCandidateJoining::class, ['record' => $joining->id])->assertActionHidden('handOverToHumiq');

    lifecycleFixture(fn () => $joining->forceFill(['status' => JoiningStatus::Joined, 'actual_doj' => '2026-12-12'])->save());
    Livewire::test(ViewCandidateJoining::class, ['record' => $joining->id])
        ->mountAction('handOverToHumiq')
        ->assertMountedActionModalDontSee('joining date of today or later');
    app(HumiqHandovers::class)->handOver($joining->fresh(), $this->humiq->admin);

    expect(HumiqWorld::sentEvents()[0]['data']['offer']['expected_joining_date'])->toBe('2026-12-12');
});

test('someone handed over before they joined, as it was done earlier, can be sent again while they are still to join', function (): void {
    $handover = HumiqWorld::handOverAsFixture($this->humiq->admin);
    lifecycleFixture(fn () => $handover->joining->forceFill(['status' => JoiningStatus::Confirmed, 'actual_doj' => null])->save());
    $problems = fn (): array => app(HumiqHandovers::class)->problems($handover->joining->fresh());

    expect($problems())->toBe([]);

    lifecycleFixture(fn () => $handover->joining->fresh()->forceFill(['expected_doj' => '2026-12-13'])->save());
    expect($problems())->toBe([]);
});

test('details corrected after the person joined are verified again, and reach HumIQ while the hand-over is open', function (): void {
    $handover = HumiqWorld::handOverAsFixture($this->humiq->admin);
    $joining = $handover->joining;
    $candidate = $joining->candidateApplication->candidate;
    $details = $candidate->onboardingDetail->details();

    app(CandidateOnboardingService::class)->save($candidate, ['personal' => [...$details['personal'], 'blood_group' => 'A+']]);
    expect(app(HumiqHandovers::class)->problems($joining->fresh()))->toBe(["The candidate's details are not verified yet."])
        ->and(collect(HumiqWorld::sentEvents())->pluck('event_type')->all())->toBe(['candidate.handed_over', 'candidate.updated']);

    app(JoiningVerificationService::class)->verifyDetails($joining->fresh(), $this->humiq->admin);
    expect(app(HumiqHandovers::class)->problems($joining->fresh()))->toBe([]);
});

test('the connection\'s hand-over settings decide which of RMS\'s preboarding steps are required', function (): void {
    $joining = HumiqWorld::readyForHandover();
    CandidateDocument::query()->where('document_type', DocumentType::AddressProof)->sole()->update(['status' => DocumentStatus::Submitted]);
    $handovers = app(HumiqHandovers::class);

    expect(HumiqHandovers::checks($this->humiq->connection))->toBe(['documents' => 'verified',
        'details' => ['personal', 'address', 'family', 'emergency_contact', 'education', 'previous_employment', 'statutory', 'documents', 'reporting_manager', 'shift', 'grade', 'employee_category']])
        ->and($handovers->problems($joining->fresh()))->toHaveCount(1);

    app(HumiqConnectionService::class)->configure($this->humiq->admin, ['base_url' => 'https://humiq.example.com', 'system_code' => 'rms', 'handover_documents' => 'none']);

    expect($handovers->problems($joining->fresh()))->toBe([])
        ->and($handovers->handOver($joining->fresh(), $this->humiq->admin)->preboarding_completed_at->toIso8601String())->toBe('2026-12-13T17:00:00+00:00')
        ->and(AuditLog::query()->where('action', 'humiq_connection_updated')->sole()->changes)->toMatchArray(['handover_documents' => 'none']);
});

test('only a member who may release offers, with the candidate in their team, approves a hand-over', function (): void {
    $joining = HumiqWorld::readyForHandover();
    $recruiter = User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('recruiter');
    $managerElsewhere = User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('manager');

    expect(fn () => app(HumiqHandovers::class)->handOver($joining, $recruiter))->toThrow(DomainException::class, 'offers.release')
        ->and(fn () => app(HumiqHandovers::class)->handOver($joining, $managerElsewhere))->toThrow(DomainException::class, 'in your team')
        ->and(HumiqHandover::query()->exists())->toBeFalse();
});

test('HumIQ\'s 429 and 5xx are retried with the same event id and body, a 429 not before its Retry-After', function (): void {
    HumiqWorld::fakeHumiq(
        fn (): mixed => Http::response(['message' => 'Too many requests.', 'code' => 'rate_limited'], 429, ['Retry-After' => '600']),
        HumiqWorld::refused(503, 'maintenance'),
        HumiqWorld::accepted(),
    );

    $handover = app(HumiqHandovers::class)->handOver(HumiqWorld::readyForHandover(), $this->humiq->admin);
    $event = IntegrationOutboxEvent::query()->sole();

    expect($event->fresh())->status->toBe(IntegrationOutboxStatus::Retrying)
        ->and($event->fresh()->next_retry_at->getTimestamp())->toBe(now()->addSeconds(600)->getTimestamp())
        // While a send is still on its way, the hand-over is not sent again.
        ->and(app(HumiqHandovers::class)->problems($handover->joining))->toContain("The hand-over {$handover->reference} is still being sent to HumIQ.");

    $this->travelTo($event->fresh()->next_retry_at);
    app(HumiqDelivery::class)->deliver($event->id);
    $this->travelTo($event->fresh()->next_retry_at);
    app(HumiqDelivery::class)->deliver($event->id);

    $requests = Http::recorded()->map(fn (array $pair): Request => $pair[0]);
    expect($event->fresh()->status)->toBe(IntegrationOutboxStatus::Delivered)
        ->and($requests)->toHaveCount(3)
        ->and($requests->map(fn (Request $request): string => $request->body())->unique()->count())->toBe(1)
        ->and($requests->map(fn (Request $request): string => $request->header('Idempotency-Key')[0])->unique()->values()->all())->toBe([$event->event_id]);
});

test('a hand-over HumIQ refuses with another 4xx is not retried, and is not sent again until the failure is dealt with', function (): void {
    HumiqWorld::fakeHumiq(HumiqWorld::refused(422, 'invalid_payload', 'handover.reference is required.'));

    $handover = app(HumiqHandovers::class)->handOver(HumiqWorld::readyForHandover(), $this->humiq->admin);
    $this->travel(2)->hours();
    $this->artisan('integrations:sweep')->assertSuccessful();

    expect(IntegrationOutboxEvent::query()->sole()->status)->toBe(IntegrationOutboxStatus::Failed)
        ->and(Http::recorded()->filter(fn (array $pair): bool => $pair[0]->method() === 'POST'))->toHaveCount(1)
        ->and(app(HumiqHandovers::class)->problems($handover->joining))->toContain("The last send of {$handover->reference} did not reach HumIQ: retry or dismiss it on the HumIQ HRMS page first.");
});

test('handover.on_hold shows who must act; sending it again keeps the reference with a new event, and a late answer about the replaced send changes nothing', function (): void {
    $handover = HumiqWorld::handOverAsFixture($this->humiq->admin);

    HumiqWorld::postFixture($this->humiq->connection, 'handover.on_hold')->assertStatus(202);

    expect($handover->fresh())->status->toBe(HumiqHandoverStatus::OnHold)->action_by->toBe('sender')
        ->last_acknowledgement->toBe('handover.on_hold')
        ->and(array_column($handover->fresh()->reasons, 'code'))->toBe(['missing', 'mapping'])
        ->and(IntegrationOutboxEvent::query()->sole())->humiq_outcome->toBe('on_hold')
        ->and(InboundWebhookEvent::query()->sole()->status)->toBe(InboundWebhookStatus::Processed)
        ->and(AuditLog::query()->where('action', 'humiq_handover_on_hold')->sole()->actor_kind)->toBe('integration');

    $this->actingAs($this->humiq->admin);
    Livewire::test(ViewCandidate::class, ['record' => $handover->candidate_id])
        ->assertSee('HO-2026-000001')->assertSee('RMS must act')->assertSee('missing');
    Livewire::test(ViewCandidateJoining::class, ['record' => $handover->candidate_joining_id])
        ->assertSee('On hold in HumIQ — RMS must act')->assertActionVisible('handOverToHumiq');

    $again = app(HumiqHandovers::class)->handOver($handover->joining->fresh(), $this->humiq->admin);

    expect($again)->reference->toBe('HO-2026-000001')->status->toBe(HumiqHandoverStatus::Sent)->times_sent->toBe(2)->reasons->toBeNull()
        ->and(IntegrationOutboxEvent::query()->where('event_type', HumiqEventType::CandidateHandedOver->value)->pluck('event_id')->unique())->toHaveCount(2);

    // HumIQ's refusal of the first send, arriving after the second went out, is kept with that event only.
    HumiqWorld::postFixture($this->humiq->connection, 'handover.rejected')->assertStatus(202);

    expect($again->fresh()->status)->toBe(HumiqHandoverStatus::Sent)
        ->and(IntegrationOutboxEvent::query()->where('event_id', HumiqWorld::FIXTURE_EVENT_ID)->sole()->humiq_outcome)->toBe('rejected');
});

test('a hand-over HR settles in HumIQ waits on HumIQ, not on RMS', function (): void {
    $handover = HumiqWorld::handOverAsFixture($this->humiq->admin);

    HumiqWorld::postFixture($this->humiq->connection, 'handover.on_hold', ['data.reasons' => [['code' => 'possible_duplicate', 'action_by' => 'humiq', 'message' => 'Someone with the same details is already on record: HR is checking.']]])
        ->assertStatus(202);

    expect($handover->fresh())->status->toBe(HumiqHandoverStatus::OnHold)->action_by->toBe('humiq')
        ->and($handover->fresh()->reasonLines())->toBe(['Waiting on HumIQ HR — possible_duplicate: Someone with the same details is already on record: HR is checking.']);
});

test('handover.rejected asks RMS to fix and resend; given up after retries waits on HumIQ\'s team', function (array $change, string $actionBy, string $outcome): void {
    $handover = HumiqWorld::handOverAsFixture($this->humiq->admin);

    HumiqWorld::postFixture($this->humiq->connection, 'handover.rejected', $change)->assertStatus(202);

    expect($handover->fresh())->status->toBe(HumiqHandoverStatus::Rejected)->action_by->toBe($actionBy)
        ->and(IntegrationOutboxEvent::query()->sole()->humiq_outcome)->toBe($outcome);
})->with([
    'refused' => [[], 'sender', 'rejected'],
    'given up' => [['data.status' => 'given_up', 'data.reason' => 'processing_failed', 'data.message' => 'HumIQ could not apply this event after several attempts; its team has been told.'], 'humiq', 'given_up'],
]);

test('an acknowledgement HumIQ sends again is applied once, whether as a repeat delivery or a new one', function (): void {
    $handover = HumiqWorld::handOverAsFixture($this->humiq->admin);
    $id = HumiqWorld::fixture('handover.on_hold')['id'];

    HumiqWorld::postFixture($this->humiq->connection, 'handover.on_hold')->assertStatus(202);
    HumiqWorld::postFixture($this->humiq->connection, 'handover.on_hold')->assertOk()->assertExactJson(['status' => 'duplicate', 'id' => $id]);

    // As MySQL gives stored JSON back: its own key order, not the order RMS wrote.
    $stored = array_map(fn (array $reason): array => array_reverse($reason, true), $handover->fresh()->reasons);
    DB::table('humiq_handovers')->where('id', $handover->id)->update(['reasons' => json_encode($stored)]);
    HumiqWorld::postFixture($this->humiq->connection, 'handover.on_hold', ['id' => $id.'2'])->assertStatus(202);

    expect($handover->fresh()->status)->toBe(HumiqHandoverStatus::OnHold)
        ->and(InboundWebhookEvent::query()->pluck('status')->all())->toBe([InboundWebhookStatus::Processed, InboundWebhookStatus::Processed])
        ->and(AuditLog::query()->where('action', 'humiq_handover_on_hold')->count())->toBe(1);
});

test('an acknowledgement without a valid HumIQ signature is refused and applies nothing', function (): void {
    $handover = HumiqWorld::handOverAsFixture($this->humiq->admin);
    $envelope = HumiqWorld::fixture('handover.on_hold');
    $body = (string) json_encode($envelope);
    $timestamp = (string) now()->getTimestamp();

    $this->call('POST', route('api.v1.hooks.humiq', $this->humiq->connection->public_key, absolute: false), [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_HUMIQ_DELIVERY' => $envelope['id'], 'HTTP_X_HUMIQ_TIMESTAMP' => $timestamp,
        'HTTP_X_HUMIQ_SIGNATURE' => 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, 'not-the-webhook-secret-0123456789'),
    ], $body)->assertUnauthorized();

    expect($handover->fresh()->status)->toBe(HumiqHandoverStatus::Sent)
        ->and(InboundWebhookEvent::query()->exists())->toBeFalse();
});

test('document.correction_requested marks the file for a new upload and keeps it out of the next hand-over', function (): void {
    $handover = HumiqWorld::handOverAsFixture($this->humiq->admin);
    $fixture = HumiqWorld::fixture('document.correction_requested');
    $transfer = IntegrationDocumentTransfer::query()->sole();

    HumiqWorld::postFixture($this->humiq->connection, 'document.correction_requested')->assertStatus(202);

    $document = CandidateDocument::query()->where('document_type', DocumentType::IdProof)->sole();
    expect($transfer->fresh())->humiq_status->toBe('rejected')->correction->toBe($fixture['data']['correction'])
        ->and($document->status)->toBe(DocumentStatus::Rejected)
        ->and($document->remarks)->toContain('HumIQ HR asked for a new copy: '.$fixture['data']['correction'])
        ->and(AuditLog::query()->where('action', 'humiq_document_correction_requested')->sole()->actor_kind)->toBe('integration')
        ->and($handover->fresh()->last_acknowledgement)->toBe('document.correction_requested');

    $this->actingAs($this->humiq->admin);
    Livewire::test(ViewCandidate::class, ['record' => $handover->candidate_id])->assertSee('Documents HumIQ asked to replace')->assertSee($fixture['data']['correction']);

    // The refused file no longer counts as an ID proof, so the hand-over waits for the new copy and carries only that one.
    expect(fn () => app(HumiqHandovers::class)->handOver($handover->joining->fresh(), $this->humiq->admin))->toThrow(DomainException::class, 'Documents:');

    Storage::disk('local')->put('humiq-fixture/id-proof-2.pdf', "%PDF-1.4 clear scan\n");
    CandidateDocument::factory()->create(['candidate_id' => $handover->candidate_id, 'candidate_joining_id' => $handover->candidate_joining_id, 'document_type' => DocumentType::IdProof,
        'file_path' => 'humiq-fixture/id-proof-2.pdf', 'status' => DocumentStatus::Verified]);
    app(HumiqHandovers::class)->handOver($handover->joining->fresh(), $this->humiq->admin);

    expect(array_column(HumiqWorld::sentEvents()[1]['data']['documents'], 'sha256'))->toBe([hash('sha256', "%PDF-1.4 clear scan\n")]);
});

test('webhooks RMS does not act on are still acknowledged, and ignored', function (): void {
    HumiqWorld::handOverAsFixture($this->humiq->admin);

    HumiqWorld::postFixture($this->humiq->connection, 'handover.on_hold', ['event' => 'handover.something_new', 'id' => 'dlv_new_kind'])->assertStatus(202);

    expect(InboundWebhookEvent::query()->sole()->status)->toBe(InboundWebhookStatus::Ignored)
        ->and(HumiqHandover::query()->sole()->status)->toBe(HumiqHandoverStatus::Sent);
});

test('an acknowledgement RMS cannot apply has the hand-over read back from HumIQ at once', function (): void {
    $handover = HumiqWorld::handOverAsFixture($this->humiq->admin);
    HumiqWorld::fakeHandoverStatus(fn (): mixed => Http::response(['data' => HumiqWorld::handoverStatus()]));

    HumiqWorld::postFixture($this->humiq->connection, 'document.correction_requested', ['data.document.id' => 'DOC-UNKNOWN', 'data.document.sha256' => str_repeat('0', 64)])->assertStatus(202);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET' && $request->url() === HumiqWorld::HANDOVER_STATUS_URL
        && $request->header('X-Api-Key') === [IntegrationConnectionFactory::HUMIQ_API_KEY]);
    expect(InboundWebhookEvent::query()->sole())->status->toBe(InboundWebhookStatus::Failed)
        ->and($handover->fresh())->status->toBe(HumiqHandoverStatus::Upcoming)->humiq_employee_code->toBe('ACM00421')->reconciled_at->not->toBeNull();
});

test('HumIQ\'s employee events bring the hand-over up to date at once: upcoming when the employee is made, closed when they join', function (): void {
    // Live rehearsal 2026-12-16: the hand-over stayed "sent" after employee.created and "upcoming" after employee.joined
    // until the next daily read. It is now read back as soon as HumIQ's employee event is applied.
    $handover = HumiqWorld::handOverAsFixture($this->humiq->admin);
    $status = HumiqWorld::handoverStatus();
    HumiqWorld::fakeHandoverStatus(function () use (&$status): mixed {
        return Http::response(['data' => $status]);
    });
    $offer = Offer::query()->where('offer_code', 'OFR-2026-000101')->sole();
    $created = HumiqWorld::employeeCreated($offer, 'ACM00421', 'hq_emp_421');

    HumiqWorld::webhook($this->humiq->connection, 'employee.created', $created, 'dlv_created')->assertStatus(202);

    expect($handover->fresh())->status->toBe(HumiqHandoverStatus::Upcoming)->humiq_employee_code->toBe('ACM00421')->reconciled_at->not->toBeNull();

    $joinedOn = MetricPeriod::now()->toDateString();
    $status = HumiqWorld::handoverStatus(['status' => 'joined', 'employee.lifecycle_state' => 'probation', 'employee.joining_date' => $joinedOn]);
    HumiqWorld::webhook($this->humiq->connection, 'employee.joined', ['employee_id' => 'hq_emp_421', 'employee_code' => 'ACM00421', 'effective_date' => $joinedOn,
        'source' => 'rms', 'external_references' => $created['external_references']], 'dlv_joined')->assertStatus(202);

    expect($handover->fresh())->status->toBe(HumiqHandoverStatus::Joined)->closed_at->not->toBeNull()->next_reconcile_at->not->toBeNull()
        ->and($handover->joining->fresh()->status)->toBe(JoiningStatus::Joined)
        ->and(Http::recorded()->filter(fn (array $pair): bool => $pair[0]->method() === 'GET')->count())->toBe(2);
});

test('a hand-over sent again for a joiner HumIQ already has is read back shortly after it is delivered, not a day later', function (): void {
    // Integration closure live rehearsal 2026-12-16 (D2): HumIQ sends no employee.created for a re-sent hand-over of an
    // existing joiner, so RMS showed "Sent to HumIQ" until the daily read although HumIQ had applied it.
    $handover = HumiqWorld::handOverAsFixture($this->humiq->admin);
    HumiqWorld::fakeHandoverStatus(fn (): mixed => Http::response(['data' => HumiqWorld::handoverStatus()]));
    $offer = Offer::query()->where('offer_code', 'OFR-2026-000101')->sole();
    HumiqWorld::webhook($this->humiq->connection, 'employee.created', HumiqWorld::employeeCreated($offer, 'ACM00421', 'hq_emp_421'), 'dlv_created')->assertStatus(202);
    expect($handover->fresh()->status)->toBe(HumiqHandoverStatus::Upcoming);
    $reads = fn (): int => Http::recorded()->filter(fn (array $pair): bool => $pair[0]->method() === 'GET')->count();
    $before = $reads();

    $again = app(HumiqHandovers::class)->handOver($handover->joining->fresh(), $this->humiq->admin);

    expect($again->times_sent)->toBe(2)
        ->and(IntegrationOutboxEvent::query()->findOrFail($again->outbox_event_id)->status)->toBe(IntegrationOutboxStatus::Delivered)
        ->and($reads())->toBe($before + 1)
        ->and($handover->fresh())->status->toBe(HumiqHandoverStatus::Upcoming)->next_reconcile_at->not->toBeNull();
});

test('a first hand-over waits for HumIQ\'s employee.created instead of an early read-back', function (): void {
    HumiqWorld::fakeHandoverStatus(fn (): mixed => Http::response(['data' => HumiqWorld::handoverStatus()]));
    $handover = HumiqWorld::handOverAsFixture($this->humiq->admin);

    expect($handover->fresh()->status)->toBe(HumiqHandoverStatus::Sent)
        ->and(Http::recorded()->filter(fn (array $pair): bool => $pair[0]->method() === 'GET')->count())->toBe(0);
});

test('every open hand-over is read back from HumIQ once a day until the person joined', function (): void {
    $handover = HumiqWorld::handOverAsFixture($this->humiq->admin);
    $documentId = IntegrationDocumentTransfer::query()->sole()->document_id;
    $status = HumiqWorld::handoverStatus(['documents' => [['id' => $documentId, 'type' => 'id_proof', 'file_name' => 'id-proof.pdf', 'transfer' => 'stored', 'humiq_status' => 'rejected', 'correction' => 'Blurred: upload a clear scan.']]]);
    HumiqWorld::fakeHandoverStatus(function () use (&$status): mixed {
        return Http::response(['data' => $status]);
    });
    $reads = fn (): int => Http::recorded()->filter(fn (array $pair): bool => $pair[0]->method() === 'GET')->count();

    $this->artisan('integrations:sweep')->assertSuccessful();
    expect($reads())->toBe(0);

    $this->travel(25)->hours();
    $this->artisan('integrations:sweep')->assertSuccessful();

    expect($reads())->toBe(1)
        ->and($handover->fresh())->status->toBe(HumiqHandoverStatus::Upcoming)->humiq_status->toBe('upcoming')->humiq_employee_code->toBe('ACM00421')
        ->humiq_readiness->toBe(['ready' => false, 'requirements' => [['key' => 'verified', 'met' => false], ['key' => 'approval', 'met' => true]]])
        ->and($handover->fresh()->next_reconcile_at->getTimestamp())->toBe(now()->addHours(24)->getTimestamp())
        ->and(CandidateDocument::query()->where('document_type', DocumentType::IdProof)->sole()->status)->toBe(DocumentStatus::Rejected)
        ->and(IntegrationDocumentTransfer::query()->sole()->correction)->toBe('Blurred: upload a clear scan.');

    $status = HumiqWorld::handoverStatus(['status' => 'joined', 'employee.lifecycle_state' => 'active', 'employee.joining_date' => '2027-01-04']);
    $this->travel(25)->hours();
    $this->artisan('integrations:sweep')->assertSuccessful();

    expect($reads())->toBe(2)
        ->and($handover->fresh())->status->toBe(HumiqHandoverStatus::Joined)->closed_at->not->toBeNull()
        ->and($handover->joining->fresh()->status)->toBe(JoiningStatus::Joined)
        ->and(AuditLog::query()->where('action', 'humiq_handover_reconciled')->pluck('changes')->pluck('status')->all())->toBe(['upcoming', 'joined']);
});

/**
 * A hand-over whose person joined as ACM00421; HumIQ's status answer then carries whatever $code holds.
 */
function humiqJoinedHandover(object $test, string &$code): HumiqHandover
{
    $handover = HumiqWorld::handOverAsFixture($test->humiq->admin);
    $joinedOn = MetricPeriod::now()->toDateString();
    HumiqWorld::fakeHandoverStatus(function () use (&$code, $joinedOn): mixed {
        return Http::response(['data' => HumiqWorld::handoverStatus(['status' => 'joined', 'employee.employee_code' => $code, 'employee.joining_date' => $joinedOn])]);
    });
    $created = HumiqWorld::employeeCreated(Offer::query()->where('offer_code', 'OFR-2026-000101')->sole(), 'ACM00421', 'hq_emp_421');
    HumiqWorld::webhook($test->humiq->connection, 'employee.created', $created, 'dlv_created')->assertStatus(202);
    HumiqWorld::webhook($test->humiq->connection, 'employee.joined', ['employee_id' => 'hq_emp_421', 'employee_code' => 'ACM00421', 'effective_date' => $joinedOn,
        'source' => 'rms', 'external_references' => $created['external_references']], 'dlv_joined')->assertStatus(202);

    return $handover->fresh();
}

test('an employee code HR changes in HumIQ after the joining reaches RMS with the daily read', function (): void {
    $code = 'ACM00421';
    $handover = humiqJoinedHandover($this, $code);
    // As for someone who joined before RMS followed the code: no next read was planned.
    $handover->forceFill(['next_reconcile_at' => null])->save();
    $code = 'FA0634';

    $this->artisan('integrations:sweep')->assertSuccessful();

    expect(HumiqEmployeeLink::query()->sole())->humiq_employee_code->toBe('FA0634')->humiq_employee_id->toBe('hq_emp_421')
        ->and($handover->joining->fresh()->employeeCode())->toBe('FA0634')
        ->and($handover->fresh())->status->toBe(HumiqHandoverStatus::Joined)->humiq_employee_code->toBe('FA0634')
        ->and($handover->fresh()->next_reconcile_at->getTimestamp())->toBe(now()->addHours(24)->getTimestamp())
        ->and(AuditLog::query()->where('action', 'humiq_employee_code_changed')->sole()->changes['employee_code'])->toBe('FA0634');
});

test('the employee code shows in RMS only once HumIQ\'s HR marked the person as joined, and is the one HumIQ made then', function (): void {
    $handover = HumiqWorld::handOverAsFixture($this->humiq->admin);
    $created = HumiqWorld::employeeCreated(Offer::query()->where('offer_code', 'OFR-2026-000101')->sole(), 'TF0001', 'hq_emp_421');
    HumiqWorld::webhook($this->humiq->connection, 'employee.created', $created, 'dlv_created')->assertStatus(202);
    $this->actingAs($this->humiq->admin);

    expect($handover->joining->fresh()->employeeCode())->toBeNull()
        ->and(fn () => app(EmployeeConversionService::class)->convert($handover->joining->fresh(), $this->humiq->admin))->toThrow(DomainException::class, 'HumIQ has not given the employee code yet');
    Livewire::test(ViewCandidate::class, ['record' => $handover->candidate_id])->assertDontSee('TF0001')->assertSee('Given by HumIQ when its HR marks the person as joined');

    HumiqWorld::webhook($this->humiq->connection, 'employee.joined', ['employee_id' => 'hq_emp_421', 'employee_code' => 'FA0635', 'effective_date' => MetricPeriod::now()->toDateString(),
        'source' => 'rms', 'external_references' => $created['external_references']], 'dlv_joined')->assertStatus(202);

    expect($handover->joining->fresh()->employeeCode())->toBe('FA0635');
    Livewire::test(ViewCandidate::class, ['record' => $handover->candidate_id])->assertSee('FA0635');

    $manager = Employee::factory()->create();
    expect(app(EmployeeConversionService::class)->convert($handover->joining->fresh(), $this->humiq->admin, $manager->id)->employee_code)->toBe('FA0635');
});

test('"Update from HumIQ" on the candidate page brings a changed employee code at once', function (): void {
    $code = 'ACM00421';
    $handover = humiqJoinedHandover($this, $code);
    $code = 'FA0634';
    $this->actingAs($this->humiq->admin);

    Livewire::test(ViewCandidate::class, ['record' => $handover->candidate_id])
        ->callAction(TestAction::make('refreshEmployeeCode')->schemaComponent('humiq', schema: 'infolist'))
        ->assertNotified('Employee code changed from ACM00421 to FA0634')
        ->assertSee('FA0634');

    expect(HumiqEmployeeLink::query()->sole()->humiq_employee_code)->toBe('FA0634');
});

test('a code another candidate still holds in RMS is not taken: the read says so and is tried again', function (): void {
    $code = 'ACM00421';
    $handover = humiqJoinedHandover($this, $code);
    HumiqEmployeeLink::query()->create(['integration_connection_id' => $this->humiq->connection->id, 'candidate_id' => Candidate::factory()->create()->id,
        'humiq_employee_id' => 'hq_emp_9', 'humiq_employee_code' => 'FA0634', 'joining_status' => HumiqJoiningStatus::Joined]);
    $code = 'FA0634';
    $this->travel(25)->hours();

    $this->artisan('integrations:sweep')->assertSuccessful();

    expect(HumiqEmployeeLink::query()->where('candidate_id', $handover->candidate_id)->sole()->humiq_employee_code)->toBe('ACM00421')
        ->and($handover->fresh()->reconcile_error)->toContain('FA0634 still belongs to another candidate')
        ->and($handover->fresh()->next_reconcile_at->getTimestamp())->toBe(now()->addMinutes(60)->getTimestamp());
});

test('a status answer RMS cannot trust or use changes nothing and is tried again later', function (Closure $answer, string $error): void {
    $handover = HumiqWorld::handOverAsFixture($this->humiq->admin);
    HumiqWorld::fakeHandoverStatus($answer);
    $this->travel(25)->hours();

    $this->artisan('integrations:sweep')->assertSuccessful();

    expect($handover->fresh())->status->toBe(HumiqHandoverStatus::Sent)->humiq_status->toBeNull()->reconcile_error->toContain($error)
        ->and($handover->fresh()->next_reconcile_at->getTimestamp())->toBe(now()->addMinutes(60)->getTimestamp());
})->with([
    'about another application' => [fn (): mixed => Http::response(['data' => HumiqWorld::handoverStatus(['application_id' => 'APP-2026-000999'])]), 'another application'],
    'an unknown status' => [fn (): mixed => Http::response(['data' => HumiqWorld::handoverStatus(['status' => 'promoted'])]), 'unknown status'],
    'not found in HumIQ' => [fn (): mixed => Http::response(['message' => 'Not found.'], 404), 'HumIQ answered 404'],
    'HumIQ down' => [fn (): mixed => Http::response(['message' => 'Unavailable.'], 503), 'HumIQ answered 503'],
]);

test('the HumIQ HRMS page counts hand-overs by status and lists the ones someone must deal with', function (): void {
    // Integration closure 2026-12-16: on hold, refused and failing read-backs showed only on each candidate's record.
    $handover = HumiqWorld::handOverAsFixture($this->humiq->admin);
    $this->actingAs($this->humiq->admin);

    Livewire::test(HumiqIntegration::class)->assertSee('Waiting for HumIQ')->assertSee('Nothing needs attention');

    HumiqWorld::postFixture($this->humiq->connection, 'handover.on_hold')->assertStatus(202);

    Livewire::test(HumiqIntegration::class)
        ->assertSee('HO-2026-000001')->assertSee('On hold in HumIQ — RMS must act — missing')
        ->assertSee(CandidateResource::getUrl('view', ['record' => $handover->candidate_id]))
        ->assertDontSee('Nothing needs attention');

    app(HumiqHandovers::class)->handOver($handover->joining->fresh(), $this->humiq->admin);

    Livewire::test(HumiqIntegration::class)->assertSee('Nothing needs attention');

    HumiqWorld::fakeHandoverStatus(fn (): mixed => Http::response(['message' => 'Unavailable.'], 503));
    $this->travel(25)->hours();
    $this->artisan('integrations:sweep')->assertSuccessful();

    Livewire::test(HumiqIntegration::class)
        ->assertSee('HO-2026-000001')->assertSee('Read-back from HumIQ failed: HumIQ answered 503')
        ->assertDontSee('Nothing needs attention');
});
