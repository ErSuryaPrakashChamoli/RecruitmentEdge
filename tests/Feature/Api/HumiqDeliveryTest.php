<?php

use App\Enums\ConnectionStatus;
use App\Enums\IntegrationOutboxStatus;
use App\Enums\OfferStatus;
use App\Jobs\DeliverHumiqEvent;
use App\Models\AuditLog;
use App\Models\CandidateJoining;
use App\Models\IntegrationOutboxAttempt;
use App\Models\IntegrationOutboxEvent;
use App\Services\Integrations\Humiq\HumiqConnectionService;
use App\Services\Integrations\Humiq\HumiqDelivery;
use App\Services\Metrics\MetricPeriod;
use App\Services\OfferService;
use Database\Factories\IntegrationConnectionFactory;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\HumiqWorld;

/*
 * HumIQ delivery: each outbox event is POSTed to HumIQ's events endpoint, signed, with its event id
 * as the idempotency key on every attempt; network errors, 429 and 5xx back off 1, 2, 4 … 60
 * minutes for ten attempts; HumIQ's "paused" answer is retried for as long as the pause lasts;
 * any other refusal stops at once; one candidate's events keep their order.
 */
beforeEach(function (): void {
    $this->humiq = HumiqWorld::build($this->tenant);
});

test('an event is posted to HumIQ\'s events endpoint with the API key, idempotency key and signature, and kept as delivered', function (): void {
    HumiqWorld::fakeHumiq(HumiqWorld::accepted('hq_evt_77'));

    $this->humiq->release(HumiqWorld::offer());

    $event = IntegrationOutboxEvent::query()->sole();
    Http::assertSent(fn (Request $request): bool => $request->url() === HumiqWorld::EVENTS_URL
        && $request->method() === 'POST'
        && $request->header('X-Api-Key') === [IntegrationConnectionFactory::HUMIQ_API_KEY]
        && $request->header('Idempotency-Key') === [$event->event_id]
        && $request->header('Content-Type') === ['application/json']
        && HumiqWorld::signedForHumiq($request)
        && $request['event_id'] === $event->event_id
        && $request['event_type'] === 'offer.released'
        && array_keys($request['data']) === ['candidate', 'application_id', 'requisition_id', 'offer', 'position', 'manager', 'documents']);
    expect($event->fresh())->status->toBe(IntegrationOutboxStatus::Delivered)->humiq_event_id->toBe('hq_evt_77')->attempts->toBe(1)
        ->and($event->attemptHistory()->sole())->response_status->toBe(202)->error_code->toBeNull()
        ->and($this->humiq->connection->fresh()->last_delivered_at)->not->toBeNull();
});

test('events go to the endpoint set in humiq.events_path, with the tenant\'s integration code filled in', function (): void {
    config(['humiq.events_path' => '/hub/v2/{system_code}/inbox']);
    Http::fake(['https://humiq.example.com/hub/v2/rms/inbox' => HumiqWorld::accepted('hq_evt_moved')]);

    $this->humiq->release(HumiqWorld::offer());

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://humiq.example.com/hub/v2/rms/inbox');
    expect(IntegrationOutboxEvent::query()->sole())->status->toBe(IntegrationOutboxStatus::Delivered)->humiq_event_id->toBe('hq_evt_moved');
});

test('HumIQ\'s answer decides whether the event is retried or failed at once', function (Closure $answer, IntegrationOutboxStatus $expected, ?string $code): void {
    HumiqWorld::fakeHumiq($answer);

    $this->humiq->release(HumiqWorld::offer());

    expect(IntegrationOutboxEvent::query()->sole())->status->toBe($expected)->attempts->toBe(1)->last_error_code->toBe($code);
})->with([
    'too many requests' => [HumiqWorld::refused(429, 'rate_limited'), IntegrationOutboxStatus::Retrying, 'rate_limited'],
    'server error' => [HumiqWorld::refused(500, 'server_error'), IntegrationOutboxStatus::Retrying, 'server_error'],
    'unavailable' => [HumiqWorld::refused(503, 'maintenance'), IntegrationOutboxStatus::Retrying, 'maintenance'],
    'no answer' => [Factory::failedConnection(), IntegrationOutboxStatus::Retrying, 'network_error'],
    'bad API key' => [HumiqWorld::refused(401, 'invalid_api_key'), IntegrationOutboxStatus::Failed, 'invalid_api_key'],
    'forbidden' => [HumiqWorld::refused(403, 'integration_disabled'), IntegrationOutboxStatus::Failed, 'integration_disabled'],
    'conflict' => [HumiqWorld::refused(409, 'idempotency_conflict'), IntegrationOutboxStatus::Failed, 'idempotency_conflict'],
    'invalid data' => [HumiqWorld::refused(422, 'validation_failed', 'The joining date is required.'), IntegrationOutboxStatus::Failed, 'validation_failed'],
]);

test('retries back off 1, 2, 4 … 60 minutes with the same event id, and the event fails after ten attempts', function (): void {
    HumiqWorld::fakeHumiq(HumiqWorld::refused(503, 'maintenance'));
    $this->humiq->release(HumiqWorld::offer());
    $event = IntegrationOutboxEvent::query()->sole();
    $waits = [];

    while ($event->refresh()->status === IntegrationOutboxStatus::Retrying) {
        $waits[] = (int) round(now()->diffInMinutes($event->next_retry_at));
        $this->travelTo($event->next_retry_at);
        app(HumiqDelivery::class)->deliver($event->id);
    }

    $sent = HumiqWorld::sentEvents();
    expect($waits)->toBe([1, 2, 4, 8, 16, 32, 60, 60, 60])
        ->and($event)->status->toBe(IntegrationOutboxStatus::Failed)->attempts->toBe(10)
        ->and($event->attemptHistory()->count())->toBe(10)
        ->and(collect($sent)->pluck('event_id')->unique()->all())->toBe([$event->event_id])
        ->and(Http::recorded()->map(fn (array $pair) => $pair[0]->header('Idempotency-Key')[0])->unique()->values()->all())->toBe([$event->event_id])
        ->and(AuditLog::query()->where('action', 'humiq_event_failed')->count())->toBe(1);
});

test('while HumIQ has the connection paused the event keeps retrying, backing off to hourly, without spending its attempts, and goes through once HumIQ resumes', function (): void {
    HumiqWorld::fakeHumiq(...[...array_fill(0, 12, HumiqWorld::refused(409, 'integration_inactive', 'This integration is not active.')), HumiqWorld::accepted()]);
    $this->humiq->release(HumiqWorld::offer());
    $event = IntegrationOutboxEvent::query()->sole();
    $waits = [];

    while ($event->refresh()->status === IntegrationOutboxStatus::Retrying) {
        $waits[] = (int) round(now()->diffInMinutes($event->next_retry_at));
        $this->travelTo($event->next_retry_at);
        app(HumiqDelivery::class)->deliver($event->id);
    }

    expect($waits)->toBe([1, 2, 4, 8, 16, 32, 60, 60, 60, 60, 60, 60])
        ->and($event)->status->toBe(IntegrationOutboxStatus::Delivered)->attempts->toBe(1)
        ->and($event->attemptHistory()->pluck('error_code')->all())->toBe([...array_fill(0, 12, 'integration_inactive'), null])
        ->and(collect(HumiqWorld::sentEvents())->pluck('event_id')->unique()->all())->toBe([$event->event_id])
        ->and(AuditLog::query()->where('action', 'humiq_event_failed')->exists())->toBeFalse();
});

test('a pause in HumIQ never fails an event, even one that has used all but its last attempt', function (): void {
    HumiqWorld::fakeHumiq(...[...array_fill(0, 9, HumiqWorld::refused(503, 'maintenance')), HumiqWorld::refused(409, 'integration_inactive'), HumiqWorld::accepted()]);
    $this->humiq->release(HumiqWorld::offer());
    $event = IntegrationOutboxEvent::query()->sole();

    while ($event->refresh()->status === IntegrationOutboxStatus::Retrying) {
        $this->travelTo($event->next_retry_at);
        app(HumiqDelivery::class)->deliver($event->id);
    }

    expect($event)->status->toBe(IntegrationOutboxStatus::Delivered)->attempts->toBe(10)
        ->and(Http::recorded())->toHaveCount(11);
});

test('a pause in HumIQ that outlives the document links sends fresh links when HumIQ resumes', function (): void {
    HumiqWorld::fakeHumiq(HumiqWorld::refused(409, 'integration_inactive'), HumiqWorld::accepted());
    $this->humiq->release(HumiqWorld::offer());
    $event = IntegrationOutboxEvent::query()->sole();
    $this->travel(2)->days();

    app(HumiqDelivery::class)->deliver($event->id);

    expect($event->fresh()->status)->toBe(IntegrationOutboxStatus::Delivered);
    $this->get(HumiqWorld::sentEvents()[1]['data']['documents'][0]['url'])->assertOk();
});

test('a pause in HumIQ after an attempt HumIQ may have stored resends the event byte for byte', function (): void {
    HumiqWorld::fakeHumiq(HumiqWorld::refused(503, 'maintenance'), HumiqWorld::refused(409, 'integration_inactive'), HumiqWorld::accepted());
    $this->humiq->release(HumiqWorld::offer());
    $event = IntegrationOutboxEvent::query()->sole();
    $this->travelTo($event->next_retry_at);
    app(HumiqDelivery::class)->deliver($event->id);
    $this->travel(2)->days();

    app(HumiqDelivery::class)->deliver($event->id);

    $bodies = Http::recorded()->map(fn (array $pair): string => $pair[0]->body())->values()->all();
    expect($event->fresh()->status)->toBe(IntegrationOutboxStatus::Delivered)
        ->and($bodies)->toHaveCount(3)
        ->and($bodies[2])->toBe($bodies[0]);
});

test('a pause in HumIQ after a send whose worker stopped resends the event byte for byte', function (): void {
    HumiqWorld::fakeHumiq(HumiqWorld::accepted(), HumiqWorld::refused(409, 'integration_inactive'), HumiqWorld::accepted());
    Queue::fake([DeliverHumiqEvent::class]);
    $this->humiq->release(HumiqWorld::offer());
    $event = IntegrationOutboxEvent::query()->sole();
    $workerStops = true;
    IntegrationOutboxAttempt::creating(function () use (&$workerStops): void {
        if ($workerStops) {
            $workerStops = false;

            throw new RuntimeException('The worker stopped after HumIQ stored the event.');
        }
    });

    expect(fn () => app(HumiqDelivery::class)->deliver($event->id))->toThrow(RuntimeException::class);
    $this->travel((int) config('humiq.delivery.claim_seconds') + 60)->seconds();
    $this->artisan('integrations:sweep')->assertSuccessful();
    app(HumiqDelivery::class)->deliver($event->id);
    $this->travel(2)->days();
    app(HumiqDelivery::class)->deliver($event->id);

    $bodies = Http::recorded()->map(fn (array $pair): string => $pair[0]->body())->values()->all();
    expect($event->fresh())->status->toBe(IntegrationOutboxStatus::Delivered)->attempts->toBe(2)
        ->and($event->attemptHistory()->pluck('error_code')->all())->toBe(['worker_lost', 'integration_inactive', null])
        ->and($bodies)->toHaveCount(3)
        ->and($bodies[2])->toBe($bodies[0]);
});

test('an event is not sent before it is due, and a second job for the same attempt sends nothing', function (): void {
    HumiqWorld::fakeHumiq(HumiqWorld::refused(503, 'maintenance'), HumiqWorld::accepted());
    $this->humiq->release(HumiqWorld::offer());
    $event = IntegrationOutboxEvent::query()->sole();

    expect(app(HumiqDelivery::class)->deliver($event->id))->toBe('not due');

    $this->travelTo($event->next_retry_at);
    app(HumiqDelivery::class)->deliver($event->id);

    expect(app(HumiqDelivery::class)->deliver($event->id))->toBe('not due')
        ->and(Http::recorded())->toHaveCount(2);
});

test('HumIQ being down never stops an offer from being released', function (): void {
    HumiqWorld::fakeHumiq(Http::failedConnection());
    $offer = HumiqWorld::offer();

    $this->humiq->release($offer);

    expect($offer->fresh()->status)->toBe(OfferStatus::Released)
        ->and(IntegrationOutboxEvent::query()->sole()->status)->toBe(IntegrationOutboxStatus::Retrying);
});

test('a failed event holds back the candidate\'s later events; a manual retry sends it again with the same event id, then the rest follow', function (): void {
    HumiqWorld::fakeHumiq(HumiqWorld::refused(422, 'validation_failed'), HumiqWorld::accepted('hq_evt_1'), HumiqWorld::accepted('hq_evt_2'));
    $offer = $this->humiq->release(HumiqWorld::offer());
    app(OfferService::class)->moveTo($offer->fresh(), OfferStatus::Accepted, $this->humiq->releaser);
    [$released, $accepted] = IntegrationOutboxEvent::query()->orderBy('id')->get()->all();

    expect($released->status)->toBe(IntegrationOutboxStatus::Failed)
        ->and($accepted->status)->toBe(IntegrationOutboxStatus::Pending)
        ->and(Http::recorded())->toHaveCount(1);

    app(HumiqConnectionService::class)->retry($released, $this->humiq->admin);

    expect(collect(HumiqWorld::sentEvents())->pluck('event_id')->all())->toBe([$released->event_id, $released->event_id, $accepted->event_id])
        ->and($released->fresh())->status->toBe(IntegrationOutboxStatus::Delivered)->manual_retries->toBe(1)
        ->and($accepted->fresh()->status)->toBe(IntegrationOutboxStatus::Delivered)
        ->and(AuditLog::query()->where('action', 'humiq_event_retried')->sole()->changes)->toMatchArray(['event_id' => $released->event_id]);
});

test('a dismissed failed event is never sent, and the candidate\'s later events go ahead', function (): void {
    HumiqWorld::fakeHumiq(HumiqWorld::refused(422, 'validation_failed'), HumiqWorld::accepted());
    $offer = $this->humiq->release(HumiqWorld::offer());
    app(OfferService::class)->moveTo($offer->fresh(), OfferStatus::Accepted, $this->humiq->releaser);
    [$released, $accepted] = IntegrationOutboxEvent::query()->orderBy('id')->get()->all();

    expect(fn () => app(HumiqConnectionService::class)->dismiss($accepted, $this->humiq->admin, 'Not failed'))->toThrow(DomainException::class);

    app(HumiqConnectionService::class)->dismiss($released, $this->humiq->admin, 'Sent to HumIQ by hand');

    expect($released->fresh()->status)->toBe(IntegrationOutboxStatus::Dismissed)
        ->and($accepted->fresh()->status)->toBe(IntegrationOutboxStatus::Delivered)
        ->and(collect(HumiqWorld::sentEvents())->pluck('event_id')->all())->toBe([$released->event_id, $accepted->event_id]);
});

test('a switched-off connection holds events; switching it on sends them', function (): void {
    HumiqWorld::fakeHumiq(HumiqWorld::refused(503, 'maintenance'), HumiqWorld::accepted());
    $this->humiq->release(HumiqWorld::offer());
    $event = IntegrationOutboxEvent::query()->sole();
    app(HumiqConnectionService::class)->disable($this->humiq->admin, 'HumIQ maintenance');
    $this->travelTo($event->fresh()->next_retry_at);

    expect(app(HumiqDelivery::class)->deliver($event->id))->toBe('paused');

    app(HumiqConnectionService::class)->enable($this->humiq->admin);

    expect($event->fresh()->status)->toBe(IntegrationOutboxStatus::Delivered)
        ->and(Http::recorded())->toHaveCount(2);
});

test('changes made while switched off are kept and sent nowhere; switched on, each goes once, in order, with its own id and time', function (): void {
    HumiqWorld::fakeHumiq(HumiqWorld::accepted());
    $connections = app(HumiqConnectionService::class);
    $connections->disable($this->humiq->admin, 'HumIQ cut-over weekend');
    $offer = $this->humiq->release(HumiqWorld::offer());
    app(OfferService::class)->moveTo($offer->fresh(), OfferStatus::Accepted, $this->humiq->releaser);
    CandidateJoining::query()->sole()->update(['expected_doj' => MetricPeriod::now()->addWeeks(8)->toDateString()]);
    $held = IntegrationOutboxEvent::query()->orderBy('id')->get();

    $this->travel(3)->days();
    $this->artisan('integrations:sweep')->assertSuccessful();

    expect(Http::recorded())->toHaveCount(0)
        ->and(IntegrationOutboxEvent::query()->get())->each(fn ($event) => $event->status->toBe(IntegrationOutboxStatus::Pending)->attempts->toBe(0));

    $connections->enable($this->humiq->admin);
    $this->artisan('integrations:sweep')->assertSuccessful();
    $connections->disable($this->humiq->admin, 'Second pause');
    $connections->enable($this->humiq->admin);

    $sent = collect(HumiqWorld::sentEvents());
    expect($sent->pluck('event_type')->all())->toBe(['offer.released', 'offer.accepted', 'joining.date_changed'])
        ->and($sent->pluck('event_id')->all())->toBe($held->pluck('event_id')->all())
        ->and($sent->pluck('occurred_at')->all())->toBe($held->map(fn (IntegrationOutboxEvent $event): string => $event->occurred_at->toIso8601String())->all())
        ->and(IntegrationOutboxEvent::query()->count())->toBe(3)
        ->and(IntegrationOutboxEvent::query()->get())->each(fn ($event) => $event->status->toBe(IntegrationOutboxStatus::Delivered)->attempts->toBe(1));
});

test('the sweep leaves events held by a switched-off connection alone; switching it on queues them', function (): void {
    $this->humiq->connection->forceFill(['status' => ConnectionStatus::Disabled])->save();
    $held = IntegrationOutboxEvent::factory()->for($this->humiq->connection, 'connection')->create();
    Queue::fake([DeliverHumiqEvent::class]);

    $this->artisan('integrations:sweep')->assertSuccessful();

    Queue::assertNotPushed(DeliverHumiqEvent::class);

    app(HumiqConnectionService::class)->enable($this->humiq->admin);

    Queue::assertPushed(DeliverHumiqEvent::class, fn (DeliverHumiqEvent $job): bool => $job->outboxEventId === $held->id);
});

test('the sweep recovers a send whose worker stopped, and purges the data of events finished longer ago than the retention', function (): void {
    HumiqWorld::fakeHumiq(HumiqWorld::accepted());
    $this->humiq->release(HumiqWorld::offer());
    $delivered = IntegrationOutboxEvent::query()->sole();
    $stalled = IntegrationOutboxEvent::factory()->for($this->humiq->connection, 'connection')->create();
    $stalled->forceFill(['status' => IntegrationOutboxStatus::Processing, 'attempts' => 1, 'claimed_until' => now()->subMinute()])->save();

    $this->travel((int) config('humiq.payload_retention_days') + 1)->days();
    $this->artisan('integrations:sweep')->assertSuccessful();

    expect($stalled->fresh())->status->toBe(IntegrationOutboxStatus::Delivered)->attempts->toBe(2)
        ->and($delivered->fresh())->payload->toBeNull()->payload_purged_at->not->toBeNull()->event_id->toBe($delivered->event_id);
});
