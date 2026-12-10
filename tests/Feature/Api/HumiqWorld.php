<?php

namespace Tests\Feature\Api;

use App\Enums\CandidateStage;
use App\Enums\ConnectionStatus;
use App\Enums\OfferStatus;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\IntegrationConnection;
use App\Models\Offer;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Integrations\Humiq\HumiqSignature;
use App\Services\OfferService;
use App\Services\Tenancy\TenantContext;
use Closure;
use Database\Factories\IntegrationConnectionFactory;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/**
 * HumIQ integration fixtures: the tenant's HumIQ connection (https://humiq.example.com, integration
 * code "rms", resolving to a public address), its administrator (CHRO, integrations.manage), a
 * manager who may release offers, and offers ready to move. HumIQ itself is an Http fake: nothing
 * leaves the process (stray requests are refused from build()).
 */
final class HumiqWorld
{
    public const string EVENTS_URL = 'https://humiq.example.com/api/v1/integrations/rms/events';

    public IntegrationConnection $connection;

    public User $admin;

    public Employee $releaser;

    public static function build(Tenant $tenant, ConnectionStatus $status = ConnectionStatus::Active): self
    {
        $world = new self;

        TenantContext::current()->run($tenant, fn () => (new RolePermissionSeeder)->run());
        FakeHostResolver::install(['humiq.example.com' => [FakeHostResolver::PUBLIC_ADDRESS]]);
        // A test that forgets to fake HumIQ gets "no answer", never a real request.
        Http::preventStrayRequests();

        $world->admin = User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('chro');
        $world->releaser = Employee::factory()->create();
        User::factory()->create(['employee_id' => $world->releaser->id])->assignRole('manager');
        $world->connection = IntegrationConnection::factory()->humiq()->create(['status' => $status]);

        return $world;
    }

    /**
     * HumIQ answers events with $answers in turn, then keeps giving the last one. Each answer is a
     * closure (accepted(), refused(), Http::failedConnection()), so every request gets a fresh response.
     *
     * @param  Closure(Request): mixed  ...$answers
     */
    public static function fakeHumiq(Closure ...$answers): void
    {
        $queue = $answers !== [] ? $answers : [self::accepted()];

        Http::fake([self::EVENTS_URL => function (Request $request) use (&$queue): mixed {
            $answer = count($queue) > 1 ? array_shift($queue) : $queue[0];

            return $answer($request);
        }]);
    }

    /**
     * @return Closure(): mixed
     */
    public static function accepted(string $humiqEventId = 'hq_evt_1'): Closure
    {
        return fn (): mixed => Http::response(['data' => ['id' => $humiqEventId, 'status' => 'queued', 'duplicate' => false]], 202);
    }

    /**
     * @return Closure(): mixed
     */
    public static function refused(int $status, string $code, string $message = 'Refused.'): Closure
    {
        return fn (): mixed => Http::response(['message' => $message, 'code' => $code], $status);
    }

    /**
     * An offer in $status on an application at the matching stage, joining expected in three weeks.
     */
    public static function offer(OfferStatus $status = OfferStatus::Initiated): Offer
    {
        $application = CandidateApplication::factory()->create(['current_stage' => $status === OfferStatus::Initiated ? CandidateStage::OfferInitiated : CandidateStage::OfferReleased]);

        return Offer::factory()->create(['candidate_application_id' => $application->id, 'status' => $status, 'offer_expiry' => now()->addWeeks(2), 'expected_joining_date' => now()->addWeeks(3)]);
    }

    public function release(Offer $offer): Offer
    {
        return app(OfferService::class)->moveTo($offer, OfferStatus::Released, $this->releaser);
    }

    /**
     * The events RMS sent to HumIQ, decoded, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function sentEvents(): array
    {
        return Http::recorded()->map(fn (array $pair): array => json_decode($pair[0]->body(), true))->values()->all();
    }

    /**
     * Whether $request carries HumIQ's signature of its own body with the test signing secret.
     */
    public static function signedForHumiq(Request $request): bool
    {
        return HumiqSignature::verify([IntegrationConnectionFactory::HUMIQ_SIGNING_SECRET], $request->header(HumiqSignature::TIMESTAMP_HEADER)[0] ?? null, $request->body(), [$request->header(HumiqSignature::SIGNATURE_HEADER)[0] ?? null], 300);
    }

    /**
     * Posts a HumIQ webhook the way HumIQ sends it: signed with $secret at $at.
     *
     * @param  array<string, mixed>  $data
     */
    public static function webhook(IntegrationConnection $connection, string $event, array $data, string $delivery = 'dlv_1', ?string $secret = IntegrationConnectionFactory::HUMIQ_WEBHOOK_SECRET, ?int $at = null, ?string $occurredAt = null): TestResponse
    {
        $body = (string) json_encode(['id' => $delivery, 'event' => $event, 'occurred_at' => $occurredAt ?? now()->toIso8601String(), 'tenant' => 'humiq-tenant', 'subject' => ['type' => 'employee'], 'data' => $data]);
        $timestamp = (string) ($at ?? now()->getTimestamp());
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_HUMIQ_DELIVERY' => $delivery, 'HTTP_X_HUMIQ_EVENT' => $event, 'HTTP_X_HUMIQ_TIMESTAMP' => $timestamp];

        if ($secret !== null) {
            $server['HTTP_X_HUMIQ_SIGNATURE'] = HumiqSignature::sign($secret, $timestamp, $body);
        }

        return test()->call('POST', route('api.v1.hooks.humiq', $connection->public_key, absolute: false), [], [], [], $server, $body);
    }

    /**
     * Posts $envelope exactly as given — signed with the test webhook secret, as HumIQ signs — under
     * the X-HumIQ-Delivery header $delivery (which HumIQ itself always sets to the envelope's id).
     *
     * @param  array<string, mixed>  $envelope
     */
    public static function signedPost(IntegrationConnection $connection, array $envelope, string $delivery): TestResponse
    {
        $body = (string) json_encode($envelope);
        $timestamp = (string) now()->getTimestamp();

        return test()->call('POST', route('api.v1.hooks.humiq', $connection->public_key, absolute: false), [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_HUMIQ_DELIVERY' => $delivery, 'HTTP_X_HUMIQ_TIMESTAMP' => $timestamp,
            'HTTP_X_HUMIQ_SIGNATURE' => HumiqSignature::sign(IntegrationConnectionFactory::HUMIQ_WEBHOOK_SECRET, $timestamp, $body),
        ], $body);
    }

    /**
     * HumIQ's employee.created for the candidate behind $offer.
     *
     * @return array<string, mixed>
     */
    public static function employeeCreated(Offer $offer, string $code = 'EMP-0042', string $employeeId = 'hq_emp_42'): array
    {
        $application = $offer->candidateApplication()->with('candidate')->firstOrFail();

        return [
            'employee_id' => $employeeId,
            'employee_code' => $code,
            'status' => 'upcoming',
            'source' => 'rms',
            'joining_date' => $offer->expected_joining_date?->toDateString(),
            'external_references' => ['candidate' => $application->candidate->candidate_code, 'application' => $application->application_code, 'offer' => $offer->offer_code],
        ];
    }
}
