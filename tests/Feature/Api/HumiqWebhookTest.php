<?php

use App\Enums\CandidateStage;
use App\Enums\HumiqEventType;
use App\Enums\HumiqJoiningStatus;
use App\Enums\InboundWebhookStatus;
use App\Enums\JoiningStatus;
use App\Enums\OfferStatus;
use App\Enums\RejectionCategory;
use App\Filament\Resources\Candidates\Pages\ViewCandidate;
use App\Models\AuditLog;
use App\Models\CandidateApplication;
use App\Models\CandidateJoining;
use App\Models\HumiqEmployeeLink;
use App\Models\InboundWebhookEvent;
use App\Models\IntegrationOutboxEvent;
use App\Models\JoiningAssetRequest;
use App\Models\Offer;
use App\Models\RecruitmentRejectionReason;
use App\Services\Integrations\Humiq\HumiqConnectionService;
use App\Services\Metrics\MetricPeriod;
use App\Services\OfferService;
use Database\Factories\IntegrationConnectionFactory;
use Illuminate\Support\Arr;
use Livewire\Livewire;
use Tests\Feature\Api\HumiqWorld;

/*
 * HumIQ webhooks: verified by HumIQ's signature and timestamp, stored once per delivery id, then
 * applied on the queue — the employee code HumIQ generated is linked to the candidate, and HumIQ's
 * joined / not joined / new joining date reach the RMS joining, without being echoed back.
 */
beforeEach(function (): void {
    $this->humiq = HumiqWorld::build($this->tenant);
    HumiqWorld::fakeHumiq(HumiqWorld::accepted());
});

/**
 * A released and accepted offer: HumIQ has an upcoming joiner, RMS a pending joining.
 */
function humiqAcceptedOffer(HumiqWorld $humiq): Offer
{
    $offer = $humiq->release(HumiqWorld::offer());

    return app(OfferService::class)->moveTo($offer->fresh(), OfferStatus::Accepted, $humiq->releaser);
}

test('employee.created links the employee code HumIQ generated to the candidate, and the profile shows it only after the joining', function (): void {
    $offer = humiqAcceptedOffer($this->humiq);
    $candidate = $offer->candidateApplication->candidate;

    HumiqWorld::webhook($this->humiq->connection, 'employee.created', HumiqWorld::employeeCreated($offer, 'EMP-0042'))
        ->assertStatus(202)->assertExactJson(['status' => 'accepted', 'id' => 'dlv_1']);

    expect(HumiqEmployeeLink::query()->sole())
        ->candidate_id->toBe($candidate->id)->offer_id->toBe($offer->id)
        ->humiq_employee_code->toBe('EMP-0042')->humiq_employee_id->toBe('hq_emp_42')
        ->joining_status->toBe(HumiqJoiningStatus::Upcoming)
        ->and(InboundWebhookEvent::query()->sole()->status)->toBe(InboundWebhookStatus::Processed)
        ->and(AuditLog::query()->where('action', 'humiq_employee_linked')->sole())->actor_kind->toBe('integration');

    $this->actingAs($this->humiq->admin);
    Livewire::test(ViewCandidate::class, ['record' => $candidate->getRouteKey()])->assertDontSee('EMP-0042')->assertSee('Given by HumIQ when its HR marks the person as joined')->assertSee('Upcoming');
});

test('a webhook without a valid, fresh HumIQ signature is refused and stored nowhere', function (?string $secret, int $age): void {
    $offer = humiqAcceptedOffer($this->humiq);

    HumiqWorld::webhook($this->humiq->connection, 'employee.created', HumiqWorld::employeeCreated($offer), secret: $secret, at: now()->getTimestamp() - $age)
        ->assertUnauthorized()->assertJsonPath('error.code', 'invalid_signature');

    expect(InboundWebhookEvent::query()->exists())->toBeFalse()
        ->and(HumiqEmployeeLink::query()->exists())->toBeFalse();
})->with([
    'unsigned' => [null, 0],
    'signed with another secret' => ['some-other-webhook-secret-123456', 0],
    'older than five minutes' => [IntegrationConnectionFactory::HUMIQ_WEBHOOK_SECRET, 301],
    'from the future' => [IntegrationConnectionFactory::HUMIQ_WEBHOOK_SECRET, -301],
]);

test('a delivery HumIQ sends again is acknowledged as a duplicate and applied once', function (): void {
    $offer = humiqAcceptedOffer($this->humiq);
    $data = HumiqWorld::employeeCreated($offer);

    HumiqWorld::webhook($this->humiq->connection, 'employee.created', $data, 'dlv_same')->assertStatus(202);
    HumiqWorld::webhook($this->humiq->connection, 'employee.created', $data, 'dlv_same')->assertOk()->assertExactJson(['status' => 'duplicate', 'id' => 'dlv_same']);

    expect(InboundWebhookEvent::query()->count())->toBe(1)
        ->and(HumiqEmployeeLink::query()->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'humiq_employee_linked')->count())->toBe(1);
});

test('an unknown endpoint is not found and a switched-off connection accepts nothing', function (): void {
    $offer = humiqAcceptedOffer($this->humiq);
    $unknown = $this->humiq->connection->replicate()->forceFill(['public_key' => 'hq_'.str_repeat('a', 32)]);

    HumiqWorld::webhook($unknown, 'employee.created', HumiqWorld::employeeCreated($offer))->assertNotFound();

    app(HumiqConnectionService::class)->disable($this->humiq->admin, 'Paused');
    HumiqWorld::webhook($this->humiq->connection, 'employee.created', HumiqWorld::employeeCreated($offer))->assertForbidden();

    expect(InboundWebhookEvent::query()->exists())->toBeFalse();
});

test('an employee code already linked to one candidate is never linked to another', function (): void {
    $first = humiqAcceptedOffer($this->humiq);
    $second = humiqAcceptedOffer($this->humiq);
    HumiqWorld::webhook($this->humiq->connection, 'employee.created', HumiqWorld::employeeCreated($first, 'EMP-0042', 'hq_emp_42'), 'dlv_1');

    HumiqWorld::webhook($this->humiq->connection, 'employee.created', HumiqWorld::employeeCreated($second, 'EMP-0042', 'hq_emp_99'), 'dlv_2')->assertStatus(202);

    expect(HumiqEmployeeLink::query()->sole()->candidate_id)->toBe($first->candidateApplication->candidate_id)
        ->and(InboundWebhookEvent::query()->where('external_id', 'dlv_2')->sole())
        ->status->toBe(InboundWebhookStatus::Failed)
        ->last_error->toContain('already linked to another candidate');
});

test('employee.joined marks the RMS joining joined on HumIQ\'s date, without telling HumIQ again', function (): void {
    $offer = humiqAcceptedOffer($this->humiq);
    HumiqWorld::webhook($this->humiq->connection, 'employee.created', HumiqWorld::employeeCreated($offer), 'dlv_1');
    $sentBefore = IntegrationOutboxEvent::query()->count();
    $joinedOn = MetricPeriod::now()->toDateString();

    HumiqWorld::webhook($this->humiq->connection, 'employee.joined', ['employee_id' => 'hq_emp_42', 'employee_code' => 'EMP-0042', 'effective_date' => $joinedOn], 'dlv_2')->assertStatus(202);

    expect(CandidateJoining::query()->sole())->status->toBe(JoiningStatus::Joined)
        ->and(CandidateJoining::query()->sole()->actual_doj->toDateString())->toBe($joinedOn)
        ->and(HumiqEmployeeLink::query()->sole())->joining_status->toBe(HumiqJoiningStatus::Joined)
        ->and(IntegrationOutboxEvent::query()->count())->toBe($sentBefore);
});

test('employee.joined is recorded even while the asset team has not said the assets are ready', function (): void {
    $offer = humiqAcceptedOffer($this->humiq);
    HumiqWorld::webhook($this->humiq->connection, 'employee.created', HumiqWorld::employeeCreated($offer), 'dlv_1');
    JoiningAssetRequest::factory()->create(['candidate_joining_id' => CandidateJoining::query()->sole()->id]);

    HumiqWorld::webhook($this->humiq->connection, 'employee.joined', ['employee_id' => 'hq_emp_42', 'employee_code' => 'EMP-0042', 'effective_date' => MetricPeriod::now()->toDateString()], 'dlv_2')->assertStatus(202);

    expect(CandidateJoining::query()->sole())->status->toBe(JoiningStatus::Joined);
});

test('employee.not_joined closes the joining with the chosen reason; without one the webhook waits for an administrator', function (): void {
    $offer = humiqAcceptedOffer($this->humiq);
    HumiqWorld::webhook($this->humiq->connection, 'employee.created', HumiqWorld::employeeCreated($offer), 'dlv_1');
    $reason = RecruitmentRejectionReason::factory()->create(['name' => 'Did Not Join', 'category' => RejectionCategory::Joining, 'is_active' => true]);

    HumiqWorld::webhook($this->humiq->connection, 'employee.not_joined', ['employee_id' => 'hq_emp_42', 'employee_code' => 'EMP-0042'], 'dlv_2');

    $waiting = InboundWebhookEvent::query()->where('external_id', 'dlv_2')->sole();
    expect($waiting->status)->toBe(InboundWebhookStatus::Failed)
        ->and($waiting->last_error)->toContain('Choose the RMS reason')
        ->and(HumiqEmployeeLink::query()->sole()->joining_status)->toBe(HumiqJoiningStatus::NotJoined)
        ->and(CandidateJoining::query()->sole()->status)->toBe(JoiningStatus::Expected);

    app(HumiqConnectionService::class)->configure($this->humiq->admin, ['base_url' => 'https://humiq.example.com', 'system_code' => 'rms', 'not_joined_reason_id' => $reason->id]);
    app(HumiqConnectionService::class)->reprocessWebhook($waiting, $this->humiq->admin);

    expect($waiting->fresh()->status)->toBe(InboundWebhookStatus::Processed)
        ->and(CandidateJoining::query()->sole())->status->toBe(JoiningStatus::Dropout)->dropout_reason_id->toBe($reason->id)
        ->and(IntegrationOutboxEvent::query()->where('event_type', HumiqEventType::OfferDeclined->value)->exists())->toBeFalse();
});

test('a joining date changed in HumIQ moves the RMS expected date; an older event arriving late changes nothing', function (): void {
    $offer = humiqAcceptedOffer($this->humiq);
    HumiqWorld::webhook($this->humiq->connection, 'employee.created', HumiqWorld::employeeCreated($offer), 'dlv_1');
    $newDate = MetricPeriod::now()->addWeeks(5)->toDateString();

    HumiqWorld::webhook($this->humiq->connection, 'employee.joining_date_changed', ['employee_id' => 'hq_emp_42', 'employee_code' => 'EMP-0042', 'expected_joining_date' => $newDate], 'dlv_2');
    HumiqWorld::webhook($this->humiq->connection, 'employee.joining_date_changed', ['employee_id' => 'hq_emp_42', 'employee_code' => 'EMP-0042', 'expected_joining_date' => MetricPeriod::now()->addWeeks(9)->toDateString()], 'dlv_3', occurredAt: now()->subHour()->toIso8601String());

    expect(CandidateJoining::query()->sole()->expected_doj->toDateString())->toBe($newDate)
        ->and(HumiqEmployeeLink::query()->sole()->expected_joining_date->toDateString())->toBe($newDate)
        ->and(InboundWebhookEvent::query()->where('external_id', 'dlv_3')->sole()->result['outcome'])->toBe('stale')
        ->and(IntegrationOutboxEvent::query()->where('event_type', HumiqEventType::JoiningDateChanged->value)->exists())->toBeFalse();
});

test('after the webhook secret is replaced, the previous one is accepted for the overlap only', function (): void {
    app(HumiqConnectionService::class)->configure($this->humiq->admin, ['base_url' => 'https://humiq.example.com', 'system_code' => 'rms', 'webhook_secret' => 'hq_hook_TheNewWebhookSecret98765']);

    HumiqWorld::webhook($this->humiq->connection, 'ping', [], 'dlv_old')->assertOk();
    HumiqWorld::webhook($this->humiq->connection, 'ping', [], 'dlv_new', 'hq_hook_TheNewWebhookSecret98765')->assertOk();

    $this->travel((int) config('humiq.webhooks.rotation_overlap_hours') + 1)->hours();

    HumiqWorld::webhook($this->humiq->connection, 'ping', [], 'dlv_late')->assertStatus(401);
});

test('a captured webhook replayed under a new delivery id, or an event without its signed id, is refused and stored nowhere', function (): void {
    $offer = humiqAcceptedOffer($this->humiq);
    $envelope = ['id' => 'dlv_1', 'event' => 'employee.created', 'occurred_at' => now()->toIso8601String(), 'tenant' => 'humiq-tenant', 'data' => HumiqWorld::employeeCreated($offer)];
    HumiqWorld::signedPost($this->humiq->connection, $envelope, 'dlv_1')->assertStatus(202);

    HumiqWorld::signedPost($this->humiq->connection, $envelope, 'dlv_replayed')->assertStatus(422);
    HumiqWorld::signedPost($this->humiq->connection, [...Arr::except($envelope, 'id'), 'event' => 'employee.joined'], 'dlv_2')->assertStatus(422);
    // HumIQ's own webhook test ("ping") carries no id and is still acknowledged.
    HumiqWorld::signedPost($this->humiq->connection, ['event' => 'ping', 'occurred_at' => now()->toIso8601String(), 'data' => ['message' => 'HumIQ webhook test']], 'dlv_ping')->assertOk();

    expect(InboundWebhookEvent::query()->pluck('external_id')->all())->toBe(['dlv_1']);
});

test('employee.created whose RMS references name different candidates links nobody', function (): void {
    $first = humiqAcceptedOffer($this->humiq);
    $second = humiqAcceptedOffer($this->humiq);
    $data = HumiqWorld::employeeCreated($first);
    $data['external_references']['candidate'] = $second->candidateApplication->candidate->candidate_code;

    HumiqWorld::webhook($this->humiq->connection, 'employee.created', $data)->assertStatus(202);

    expect(HumiqEmployeeLink::query()->exists())->toBeFalse()
        ->and(InboundWebhookEvent::query()->sole())
        ->status->toBe(InboundWebhookStatus::Ignored)
        ->last_error->toContain('name different candidates');
});

test('a rejoining candidate is re-linked to the employee HumIQ made for the new hire once the earlier hire is over, never while it is open', function (): void {
    $first = humiqAcceptedOffer($this->humiq);
    $candidate = $first->candidateApplication->candidate;
    HumiqWorld::webhook($this->humiq->connection, 'employee.created', HumiqWorld::employeeCreated($first, 'EMP-0042', 'hq_emp_42'), 'dlv_1');
    $application = CandidateApplication::factory()->create(['candidate_id' => $candidate->id, 'current_stage' => CandidateStage::OfferInitiated]);
    $second = $this->humiq->release(Offer::factory()->create(['candidate_application_id' => $application->id, 'status' => OfferStatus::Initiated, 'offer_expiry' => now()->addWeeks(2), 'expected_joining_date' => now()->addWeeks(3)]));

    HumiqWorld::webhook($this->humiq->connection, 'employee.created', HumiqWorld::employeeCreated($second, 'EMP-0077', 'hq_emp_77'), 'dlv_2');
    $rehire = InboundWebhookEvent::query()->where('external_id', 'dlv_2')->sole();

    expect($rehire)->status->toBe(InboundWebhookStatus::Failed)->last_error->toContain('already linked to HumIQ employee EMP-0042');

    HumiqWorld::webhook($this->humiq->connection, 'employee.joined', ['employee_id' => 'hq_emp_42', 'employee_code' => 'EMP-0042', 'effective_date' => MetricPeriod::now()->toDateString()], 'dlv_3');
    app(HumiqConnectionService::class)->reprocessWebhook($rehire, $this->humiq->admin);

    expect($rehire->fresh())->status->toBe(InboundWebhookStatus::Processed)
        ->and($rehire->fresh()->result['outcome'])->toBe('relinked')
        ->and(HumiqEmployeeLink::query()->sole())
        ->candidate_application_id->toBe($application->id)->offer_id->toBe($second->id)
        ->humiq_employee_code->toBe('EMP-0077')->joining_status->toBe(HumiqJoiningStatus::Upcoming)
        ->and(AuditLog::query()->where('action', 'humiq_employee_relinked')->sole()->old_values['employee_code'] ?? null)->toBe('EMP-0042');

    app(OfferService::class)->moveTo($second->fresh(), OfferStatus::Accepted, $this->humiq->releaser);
    HumiqWorld::webhook($this->humiq->connection, 'employee.joined', ['employee_id' => 'hq_emp_77', 'employee_code' => 'EMP-0077', 'effective_date' => MetricPeriod::now()->toDateString()], 'dlv_4');

    expect(CandidateJoining::query()->where('candidate_application_id', $application->id)->sole()->status)->toBe(JoiningStatus::Joined)
        ->and(CandidateJoining::query()->where('candidate_application_id', $first->candidate_application_id)->sole()->status)->toBe(JoiningStatus::Joined);
});
