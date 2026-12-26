<?php

use App\Enums\ConnectionStatus;
use App\Enums\HumiqEventType;
use App\Enums\HumiqJoiningStatus;
use App\Enums\IntegrationOutboxStatus;
use App\Enums\OfferStatus;
use App\Enums\RejectionCategory;
use App\Jobs\DeliverHumiqEvent;
use App\Models\CandidateJoining;
use App\Models\HumiqEmployeeLink;
use App\Models\IntegrationOutboxEvent;
use App\Models\Offer;
use App\Models\RecruitmentRejectionReason;
use App\Models\Tenant;
use App\Services\CandidateJoiningService;
use App\Services\Integrations\Humiq\HumiqDocuments;
use App\Services\Metrics\MetricPeriod;
use App\Services\OfferService;
use App\Services\Tenancy\TenantContext;
use Illuminate\Database\DeadlockException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\HumiqWorld;

/*
 * HumIQ outbox: every committed recruitment change HumIQ must hear about becomes exactly one outbox
 * event, written in the change's own transaction — and recording can never stop the change.
 */
beforeEach(function (): void {
    $this->humiq = HumiqWorld::build($this->tenant);
    $this->offers = app(OfferService::class);
});

/**
 * @return list<string>
 */
function humiqRecordedTypes(): array
{
    return IntegrationOutboxEvent::query()->orderBy('id')->get()->map(fn (IntegrationOutboxEvent $event): string => $event->event_type->value)->all();
}

test('releasing an offer records one offer.released event with the candidate, offer and position, and queues its delivery after commit', function (): void {
    Queue::fake([DeliverHumiqEvent::class]);
    $offer = HumiqWorld::offer();
    $application = $offer->candidateApplication;

    $this->humiq->release($offer);

    $event = IntegrationOutboxEvent::query()->sole();
    expect($event)
        ->event_type->toBe(HumiqEventType::OfferReleased)
        ->status->toBe(IntegrationOutboxStatus::Pending)
        ->offer_id->toBe($offer->id)
        ->candidate_reference->toBe($application->candidate->candidate_code)
        ->application_reference->toBe($application->application_code)
        ->and($event->payload)->toMatchArray(['application_id' => $application->application_code, 'requisition_id' => $application->requisition->code])
        ->and($event->payload['offer'])->toMatchArray(['id' => $offer->offer_code, 'status' => 'released', 'expected_joining_date' => $offer->expected_joining_date->toDateString()])
        ->and($event->payload['candidate'])->toMatchArray(['id' => $application->candidate->candidate_code, 'personal_email' => $application->candidate->email]);
    Queue::assertPushed(DeliverHumiqEvent::class, fn (DeliverHumiqEvent $job): bool => $job->outboxEventId === $event->id);
});

test('a release that rolls back leaves no event and sends nothing', function (): void {
    Queue::fake([DeliverHumiqEvent::class]);
    $offer = HumiqWorld::offer();

    expect(fn () => DB::transaction(function () use ($offer): void {
        $this->humiq->release($offer);

        throw new RuntimeException('The surrounding work failed.');
    }))->toThrow(RuntimeException::class);

    expect(IntegrationOutboxEvent::query()->exists())->toBeFalse()
        ->and($offer->fresh()->status)->toBe(OfferStatus::Initiated);
    Queue::assertNotPushed(DeliverHumiqEvent::class);
});

test('each later decision on a released offer is recorded once, after the release', function (OfferStatus $to, HumiqEventType $expected): void {
    Queue::fake([DeliverHumiqEvent::class]);
    $offer = $this->humiq->release(HumiqWorld::offer());

    $this->offers->moveTo($offer->fresh(), $to, $this->humiq->releaser, rejectionReason: $to === OfferStatus::Rejected ? RecruitmentRejectionReason::factory()->create() : null);

    expect(humiqRecordedTypes())->toBe([HumiqEventType::OfferReleased->value, $expected->value])
        ->and(IntegrationOutboxEvent::query()->latest('id')->first()->payload['offer']['status'])->toBe($to === OfferStatus::Rejected ? 'declined' : $to->value);
})->with([
    'accepted' => [OfferStatus::Accepted, HumiqEventType::OfferAccepted],
    'declined by the candidate' => [OfferStatus::Rejected, HumiqEventType::OfferDeclined],
    'withdrawn' => [OfferStatus::Withdrawn, HumiqEventType::OfferWithdrawn],
    'lapsed' => [OfferStatus::Expired, HumiqEventType::OfferWithdrawn],
]);

test('a released revision is recorded as offer.revised with the new terms', function (): void {
    Queue::fake([DeliverHumiqEvent::class]);
    $offer = $this->humiq->release(HumiqWorld::offer());

    $revision = $this->offers->requestRevision($offer->fresh(), ['offered_ctc' => 1750000], 'Matched a competing offer', $this->humiq->admin);
    $this->offers->releaseRevision($revision, $this->humiq->admin);

    expect(humiqRecordedTypes())->toBe([HumiqEventType::OfferReleased->value, HumiqEventType::OfferRevised->value])
        ->and(IntegrationOutboxEvent::query()->latest('id')->first()->payload['offer']['ctc'])->toBe('1750000.00');
});

test('nothing is recorded for an offer HumIQ never heard of', function (): void {
    Queue::fake([DeliverHumiqEvent::class]);
    $this->offers->moveTo(HumiqWorld::offer(), OfferStatus::Withdrawn, $this->humiq->releaser);

    expect(IntegrationOutboxEvent::query()->exists())->toBeFalse();
    Queue::assertNotPushed(DeliverHumiqEvent::class);
});

test('while the connection is switched off every change is still recorded and held as pending', function (): void {
    Queue::fake([DeliverHumiqEvent::class]);
    $this->humiq->connection->forceFill(['status' => ConnectionStatus::Disabled])->save();

    $offer = $this->humiq->release(HumiqWorld::offer());
    $this->offers->moveTo($offer->fresh(), OfferStatus::Accepted, $this->humiq->releaser);

    expect(humiqRecordedTypes())->toBe([HumiqEventType::OfferReleased->value, HumiqEventType::OfferAccepted->value])
        ->and(IntegrationOutboxEvent::query()->get())->each(fn ($event) => $event->status->toBe(IntegrationOutboxStatus::Pending)->attempts->toBe(0));
});

test('once HumIQ reports the employee joined, RMS sends nothing more that could change that hire', function (): void {
    Queue::fake([DeliverHumiqEvent::class]);
    $offer = $this->humiq->release(HumiqWorld::offer());
    $candidate = $offer->candidateApplication->candidate;
    HumiqWorld::webhook($this->humiq->connection, 'employee.created', HumiqWorld::employeeCreated($offer), 'dlv_1');
    // HR marked the joiner joined in HumIQ before RMS recorded the acceptance.
    HumiqWorld::webhook($this->humiq->connection, 'employee.joined', ['employee_id' => 'hq_emp_42', 'employee_code' => 'EMP-0042', 'effective_date' => MetricPeriod::now()->toDateString()], 'dlv_2');

    $this->offers->moveTo($offer->fresh(), OfferStatus::Withdrawn, $this->humiq->releaser);
    $candidate->update(['email' => 'after.joining@example.com']);

    expect(HumiqEmployeeLink::query()->sole()->joining_status)->toBe(HumiqJoiningStatus::Joined)
        ->and(humiqRecordedTypes())->toBe([HumiqEventType::OfferReleased->value]);
});

test('after HumIQ reports the candidate will not join, RMS sends none of its own closing events back', function (): void {
    Queue::fake([DeliverHumiqEvent::class]);
    $offer = $this->humiq->release(HumiqWorld::offer());
    $this->offers->moveTo($offer->fresh(), OfferStatus::Accepted, $this->humiq->releaser);
    HumiqWorld::webhook($this->humiq->connection, 'employee.created', HumiqWorld::employeeCreated($offer), 'dlv_1');
    // No not-joined reason is chosen, so the RMS joining stays open while HumIQ already says "not joined".
    HumiqWorld::webhook($this->humiq->connection, 'employee.not_joined', ['employee_id' => 'hq_emp_42', 'employee_code' => 'EMP-0042'], 'dlv_2');
    $joining = CandidateJoining::query()->sole();

    $joining->update(['expected_doj' => MetricPeriod::now()->addWeeks(7)->toDateString()]);
    app(CandidateJoiningService::class)->cancel($joining->fresh(), 'The candidate told HumIQ they will not join');
    $offer->candidateApplication->candidate->update(['email' => 'not.joining@example.com']);

    expect(HumiqEmployeeLink::query()->sole()->joining_status)->toBe(HumiqJoiningStatus::NotJoined)
        ->and(humiqRecordedTypes())->toBe([HumiqEventType::OfferReleased->value, HumiqEventType::OfferAccepted->value]);
});

test('candidate details are sent only while the hand-over is open: not after a withdrawal or once the candidate joined', function (): void {
    Queue::fake([DeliverHumiqEvent::class]);
    $hired = $this->humiq->release(HumiqWorld::offer());
    $person = $hired->candidateApplication->candidate;
    $person->update(['email' => 'while.released@example.com']);
    $this->offers->moveTo($hired->fresh(), OfferStatus::Accepted, $this->humiq->releaser);
    $person->update(['email' => 'while.joining@example.com']);
    app(CandidateJoiningService::class)->markJoined(CandidateJoining::query()->sole(), isReported: true);
    $person->update(['email' => 'after.joining@example.com']);

    $withdrawn = $this->humiq->release(HumiqWorld::offer());
    $this->offers->moveTo($withdrawn->fresh(), OfferStatus::Withdrawn, $this->humiq->releaser);
    $withdrawn->candidateApplication->candidate->update(['email' => 'after.withdrawal@example.com']);

    expect(humiqRecordedTypes())->toBe([
        HumiqEventType::OfferReleased->value, HumiqEventType::CandidateUpdated->value, HumiqEventType::OfferAccepted->value, HumiqEventType::CandidateUpdated->value,
        HumiqEventType::OfferReleased->value, HumiqEventType::OfferWithdrawn->value,
    ])->and(IntegrationOutboxEvent::query()->where('event_type', HumiqEventType::CandidateUpdated->value)->orderBy('id')->get()->map(fn (IntegrationOutboxEvent $event): string => $event->payload['candidate']['personal_email'])->all())
        ->toBe(['while.released@example.com', 'while.joining@example.com']);
});

test('a deadlock while recording fails the release as one instead of being swallowed', function (): void {
    Queue::fake([DeliverHumiqEvent::class]);
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged): void {
        $logged[] = $log->message;
    });
    $documents = Mockery::mock(HumiqDocuments::class);
    $documents->shouldReceive('attach')->andThrow(new DeadlockException('Deadlock found when trying to get lock; try restarting transaction'));
    app()->instance(HumiqDocuments::class, $documents);

    expect(fn () => $this->humiq->release(HumiqWorld::offer()))->toThrow(DeadlockException::class)
        ->and($logged)->not->toContain('humiq.outbox_record_failed');
});

test('a queue that cannot take the delivery job never fails the release: the event waits for the sweep', function (): void {
    HumiqWorld::fakeHumiq(HumiqWorld::accepted());
    $queueDown = true;
    Event::listen(JobProcessing::class, function (JobProcessing $processing) use (&$queueDown): void {
        if ($queueDown && $processing->job->resolveName() === DeliverHumiqEvent::class) {
            throw new RuntimeException('Queue unavailable');
        }
    });
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged): void {
        $logged[] = $log;
    });
    $offer = HumiqWorld::offer();

    $this->humiq->release($offer);

    $event = IntegrationOutboxEvent::query()->sole();
    expect($offer->fresh()->status)->toBe(OfferStatus::Released)
        ->and($event->status)->toBe(IntegrationOutboxStatus::Pending)
        ->and(collect($logged)->firstWhere('message', 'humiq.outbox_queue_failed')?->context)->toBe(['outbox_id' => $event->id, 'exception' => RuntimeException::class]);

    $queueDown = false;
    $this->artisan('integrations:sweep')->assertSuccessful();

    expect($event->fresh()->status)->toBe(IntegrationOutboxStatus::Delivered);
});

test('a change committed while another tenant is current still queues its delivery in its own tenant', function (): void {
    HumiqWorld::fakeHumiq(HumiqWorld::accepted());
    $candidate = $this->humiq->release(HumiqWorld::offer())->candidateApplication->candidate;
    $other = Tenant::factory()->create(['slug' => 'beta', 'name' => 'Beta Staffing']);

    TenantContext::current()->run($other, fn () => DB::transaction(fn () => $candidate->update(['email' => 'platform.fix@example.com'])));

    expect(IntegrationOutboxEvent::query()->latest('id')->first())
        ->event_type->toBe(HumiqEventType::CandidateUpdated)
        ->status->toBe(IntegrationOutboxStatus::Delivered)
        ->and(HumiqWorld::sentEvents())->toHaveCount(2);
});

test('a new expected joining date, and a joining closed as a dropout, are recorded for the accepted offer', function (): void {
    Queue::fake([DeliverHumiqEvent::class]);
    $offer = $this->humiq->release(HumiqWorld::offer());
    $this->offers->moveTo($offer->fresh(), OfferStatus::Accepted, $this->humiq->releaser);
    $joining = CandidateJoining::query()->sole();
    $newDate = MetricPeriod::now()->addWeeks(6)->toDateString();

    $joining->update(['expected_doj' => $newDate]);
    app(CandidateJoiningService::class)->markDropout($joining->fresh(), RecruitmentRejectionReason::factory()->create(['category' => RejectionCategory::Joining]));

    expect(humiqRecordedTypes())->toBe([
        HumiqEventType::OfferReleased->value, HumiqEventType::OfferAccepted->value, HumiqEventType::JoiningDateChanged->value, HumiqEventType::OfferDeclined->value,
    ])->and(IntegrationOutboxEvent::query()->where('event_type', HumiqEventType::JoiningDateChanged->value)->sole()->payload['offer']['expected_joining_date'])->toBe($newDate);
});

test('a candidate\'s new contact details are recorded only once HumIQ has an offer for them', function (): void {
    Queue::fake([DeliverHumiqEvent::class]);
    $notYetOffered = HumiqWorld::offer()->candidateApplication->candidate;
    $notYetOffered->update(['email' => 'before.offer@example.com']);
    $offer = $this->humiq->release(HumiqWorld::offer());
    $candidate = $offer->candidateApplication->candidate;

    $candidate->update(['remarks' => 'Prefers mornings']);
    $candidate->update(['email' => 'new.address@example.com']);

    expect(humiqRecordedTypes())->toBe([HumiqEventType::OfferReleased->value, HumiqEventType::CandidateUpdated->value])
        ->and(IntegrationOutboxEvent::query()->latest('id')->first()->payload['candidate']['personal_email'])->toBe('new.address@example.com');
});

test('a failure while recording never stops the release: it is reported with ids only', function (): void {
    Queue::fake([DeliverHumiqEvent::class]);
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged): void {
        $logged[] = $log;
    });
    $documents = Mockery::mock(HumiqDocuments::class);
    $documents->shouldReceive('attach')->andThrow(new RuntimeException('Storage unavailable'));
    app()->instance(HumiqDocuments::class, $documents);
    $offer = HumiqWorld::offer();

    $this->humiq->release($offer);

    $failure = collect($logged)->firstWhere('message', 'humiq.outbox_record_failed');
    expect($offer->fresh()->status)->toBe(OfferStatus::Released)
        ->and(IntegrationOutboxEvent::query()->exists())->toBeFalse()
        ->and($failure?->context)->toBe(['event_type' => 'offer.released', 'offer_id' => $offer->id, 'exception' => RuntimeException::class]);
});

test('an offer released without HumIQ set up behaves exactly as before', function (): void {
    $this->humiq->connection->delete();
    $offer = HumiqWorld::offer();

    $this->humiq->release($offer);

    expect($offer->fresh()->status)->toBe(OfferStatus::Released)
        ->and(IntegrationOutboxEvent::query()->exists())->toBeFalse();
});

test('the outbox keeps the event data encrypted at rest', function (): void {
    Queue::fake([DeliverHumiqEvent::class]);
    $offer = $this->humiq->release(HumiqWorld::offer());

    $raw = DB::table('integration_outbox')->where('tenant_id', $this->tenant->id)->value('payload');

    expect($raw)->not->toContain($offer->offer_code)
        ->and($raw)->not->toContain((string) $offer->candidateApplication->candidate->email)
        ->and(IntegrationOutboxEvent::query()->sole()->toArray())->not->toHaveKey('payload');
});

test('a second release of the same offer is refused and records nothing more', function (): void {
    Queue::fake([DeliverHumiqEvent::class]);
    $offer = $this->humiq->release(HumiqWorld::offer());

    expect(fn () => $this->humiq->release(Offer::query()->findOrFail($offer->id)))->toThrow(DomainException::class);
    expect(IntegrationOutboxEvent::query()->count())->toBe(1);
});
