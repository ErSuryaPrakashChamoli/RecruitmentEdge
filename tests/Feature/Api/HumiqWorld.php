<?php

namespace Tests\Feature\Api;

use App\Enums\CandidateStage;
use App\Enums\ConnectionStatus;
use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\EmploymentType;
use App\Enums\JoiningStatus;
use App\Enums\OfferStatus;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\CandidateDocument;
use App\Models\CandidateJoining;
use App\Models\CandidateOnboardingDetail;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\HumiqHandover;
use App\Models\IntegrationConnection;
use App\Models\Location;
use App\Models\Offer;
use App\Models\RecruitmentRequisition;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Integrations\Humiq\HumiqHandovers;
use App\Services\Integrations\Humiq\HumiqSignature;
use App\Services\Lifecycle\LifecycleGuard;
use App\Services\OfferService;
use App\Services\Tenancy\TenantContext;
use Closure;
use Database\Factories\CandidateOnboardingDetailFactory;
use Database\Factories\IntegrationConnectionFactory;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;

/**
 * HumIQ integration fixtures: the tenant's HumIQ connection (https://humiq.example.com, integration
 * code "rms", resolving to a public address), its administrator (CHRO, integrations.manage), a
 * manager who may release offers, and offers ready to move. HumIQ itself is an Http fake: nothing
 * leaves the process (stray requests are refused from build()).
 */
final class HumiqWorld
{
    public const string EVENTS_URL = 'https://humiq.example.com/api/v1/integrations/rms/events';

    /**
     * HumIQ's status endpoint for the fixture hand-over's application (contract 1.1 §7).
     */
    public const string HANDOVER_STATUS_URL = 'https://humiq.example.com/api/v1/integrations/rms/handovers/APP-2026-000101';

    /**
     * The event id of the fixture hand-over's candidate.handed_over (tests/Fixtures/humiq).
     */
    public const string FIXTURE_EVENT_ID = '0193c4a2-7e10-7d3a-9b1e-4f2a6c8d0e11';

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
     * A later call in the same test replaces the answers (Http::fake keeps the first matching stub).
     *
     * @param  Closure(Request): mixed  ...$answers
     */
    public static function fakeHumiq(Closure ...$answers): void
    {
        $key = self::class.'.answers';
        $registered = app()->bound($key);
        app()->instance($key, $answers !== [] ? $answers : [self::accepted()]);

        if ($registered) {
            return;
        }

        Http::fake([self::EVENTS_URL => function (Request $request) use ($key): mixed {
            $queue = app($key);
            $answer = count($queue) > 1 ? array_shift($queue) : $queue[0];
            app()->instance($key, $queue);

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
        return HumiqSignature::verify([IntegrationConnectionFactory::HUMIQ_SIGNING_SECRET], $request->header(HumiqSignature::TIMESTAMP_HEADER)[0] ?? null, $request->body(), [$request->header(HumiqSignature::SIGNATURE_HEADER)[0] ?? null], 300, now()->getTimestamp());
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
     * The hand-over the contract fixtures describe (tests/Fixtures/humiq): Asha Verma's accepted offer
     * OFR-2026-000101 for APP-2026-000101 / REQ-2026-000101, joining confirmed on 13 Dec 2026 and
     * joined on 4 Jan 2027 (the fixtures' date; $hasJoined false: due then), documents and details verified — everything RMS's hand-over checks need, made through factories with fixed values so the payload is the same on every run.
     */
    public static function readyForHandover(bool $hasJoined = true): CandidateJoining
    {
        $manager = Employee::factory()->create(['employee_code' => 'EMP00012', 'email' => 'manager@acme.example.com']);
        $requisition = RecruitmentRequisition::factory()->create([
            'code' => 'REQ-2026-000101',
            'department_id' => Department::factory()->create(['name' => 'Engineering'])->id,
            'designation_id' => Designation::factory()->create(['name' => 'Software Engineer'])->id,
            'location_id' => Location::factory()->create(['name' => 'Bengaluru'])->id,
            'employment_type' => EmploymentType::Permanent,
            'reporting_manager_id' => $manager->id,
        ]);
        $candidate = Candidate::factory()->create(['candidate_code' => 'CAND-2026-000101', 'full_name' => 'Asha Verma', 'email' => 'asha.verma@example.com', 'mobile' => '9810000001']);
        $application = CandidateApplication::factory()->create([
            'application_code' => 'APP-2026-000101', 'candidate_id' => $candidate->id, 'requisition_id' => $requisition->id,
            'current_stage' => $hasJoined ? CandidateStage::Joined : CandidateStage::JoiningConfirmed,
        ]);
        $offer = Offer::factory()->create([
            'offer_code' => 'OFR-2026-000101', 'candidate_application_id' => $application->id, 'status' => OfferStatus::Accepted,
            'offered_ctc' => 1200000, 'accepted_at' => Carbon::parse('2026-12-12 08:00:00'), 'expected_joining_date' => '2027-01-04',
            'offer_date' => '2026-12-07', 'offer_expiry' => '2026-12-21',
        ]);
        $joining = CandidateJoining::factory()->create([
            'candidate_application_id' => $application->id, 'offer_id' => $offer->id, 'expected_doj' => '2027-01-04',
            'status' => $hasJoined ? JoiningStatus::Joined : JoiningStatus::Confirmed, 'actual_doj' => $hasJoined ? '2027-01-04' : null, 'confirmed_at' => Carbon::parse('2026-12-13 17:00:00'), 'documents_status' => DocumentStatus::Verified,
        ]);

        Storage::disk('local')->put('humiq-fixture/id-proof.pdf', "%PDF-1.4 fixture ID proof\n");
        CandidateDocument::factory()->create([
            'candidate_id' => $candidate->id, 'candidate_joining_id' => $joining->id, 'document_type' => DocumentType::IdProof,
            'file_path' => 'humiq-fixture/id-proof.pdf', 'status' => DocumentStatus::Verified, 'verified_at' => Carbon::parse('2026-12-13 16:00:00'),
        ]);
        self::fillOnboarding($joining);

        return $joining->fresh();
    }

    /**
     * Everything HR needs to onboard the person (contract 1.3): the candidate's details, a shift, and proof of address,
     * studies and the last job, all of it verified by the recruiter. The files of those proofs are not on the disk, so a hand-over carries only the ID proof.
     */
    public static function fillOnboarding(CandidateJoining $joining): void
    {
        $candidateId = $joining->candidateApplication->candidate_id;
        // An offer accepted for real has asked the candidate already.
        CandidateOnboardingDetail::query()->firstOrNew(['candidate_id' => $candidateId])
            ->fill(['details_encrypted' => CandidateOnboardingDetailFactory::complete(), 'details_verified_at' => Carbon::parse('2026-12-13 15:30:00')])->save();
        $joining->update(['shift_id' => Shift::factory()->create(['name' => 'General', 'code' => 'GEN'])->id, 'humiq_position' => ['employee_category' => 'STAFF']]);

        foreach ([DocumentType::AddressProof, DocumentType::EducationCertificate, DocumentType::ExperienceLetter] as $type) {
            CandidateDocument::factory()->create(['candidate_id' => $candidateId, 'candidate_joining_id' => $joining->id, 'document_type' => $type,
                'file_path' => "humiq-fixture/not-stored-{$type->value}.pdf", 'status' => DocumentStatus::Verified]);
        }
    }

    /**
     * Hands the fixture hand-over over as $actor (HumiqHandovers::handOver, the real path), with the
     * fixture's event id and predictable document references, so what RMS sends is the same on every run.
     *
     * @param  array<string, mixed>  $choices  what the approver chose from HumIQ's lists
     */
    public static function handOverAsFixture(User $actor, array $choices = []): HumiqHandover
    {
        $joining = self::readyForHandover();
        $count = 0;

        Str::createUuidsUsing(fn (): UuidInterface => Uuid::fromString(self::FIXTURE_EVENT_ID));
        Str::createRandomStringsUsing(function (int $length) use (&$count): string {
            $count++;

            return substr(str_repeat(sprintf('%02dfixture', $count), (int) ceil($length / 9) + 1), 0, $length);
        });

        try {
            return app(HumiqHandovers::class)->handOver($joining, $actor, $choices);
        } finally {
            Str::createUuidsNormally();
            Str::createRandomStringsNormally();
        }
    }

    /**
     * A login for the application's recruiter, who reports to $manager.
     */
    public static function recruiterOf(CandidateApplication $application, ?User $manager = null): User
    {
        LifecycleGuard::allow(fn () => $application->recruiter->update(['reports_to_id' => $manager?->employee_id]));

        return User::factory()->create(['employee_id' => $application->recruiter_id])->assignRole('recruiter');
    }

    /**
     * A further ID proof for the handed-over person, as anybody adds one in RMS, verified unless said otherwise.
     */
    public static function uploadIdProof(HumiqHandover $handover, string $content, DocumentStatus $status = DocumentStatus::Verified): CandidateDocument
    {
        $path = 'humiq-fixture/id-proof-'.Str::lower(Str::random(8)).'.pdf';
        Storage::disk('local')->put($path, $content);

        return CandidateDocument::factory()->create([
            'candidate_id' => $handover->candidate_id, 'candidate_joining_id' => $handover->candidate_joining_id,
            'document_type' => DocumentType::IdProof, 'file_path' => $path, 'status' => $status,
        ]);
    }

    /**
     * HumIQ's status endpoint answers with $answer (called per request, so a test may change what it returns).
     *
     * @param  Closure(Request): mixed  $answer
     */
    public static function fakeHandoverStatus(Closure $answer): void
    {
        Http::fake(['https://humiq.example.com/api/v1/integrations/rms/handovers/*' => $answer]);
    }

    /**
     * HumIQ's status of the fixture hand-over (contract 1.1 §7), with $change applied (dot paths).
     *
     * @param  array<string, mixed>  $change
     * @return array<string, mixed>
     */
    public static function handoverStatus(array $change = []): array
    {
        $status = [
            'application_id' => 'APP-2026-000101', 'candidate_id' => 'CAND-2026-000101', 'offer_id' => 'OFR-2026-000101', 'requisition_id' => 'REQ-2026-000101',
            'handover_reference' => 'HO-2026-000001', 'status' => 'upcoming', 'returning' => false, 'not_joined_reason' => null,
            'offer_accepted_at' => '2026-12-12T08:00:00+00:00', 'handed_over_at' => '2026-12-14T09:00:00+00:00', 'expected_joining_date' => '2027-01-04',
            'employee' => ['employee_code' => 'ACM00421', 'lifecycle_state' => 'preboarding', 'joining_date' => null],
            'readiness' => ['ready' => false, 'requirements' => [['key' => 'verified', 'met' => false], ['key' => 'approval', 'met' => true]]],
            'documents' => [],
            'last_event' => ['type' => 'candidate.handed_over', 'at' => '2026-12-14T09:00:01+00:00'],
        ];

        foreach ($change as $path => $value) {
            Arr::set($status, $path, $value);
        }

        return $status;
    }

    /**
     * A contract fixture (tests/Fixtures/humiq/<name>.json), decoded.
     *
     * @return array<string, mixed>
     */
    public static function fixture(string $name): array
    {
        return json_decode((string) file_get_contents(self::fixturePath($name)), true, 64, JSON_THROW_ON_ERROR);
    }

    public static function fixturePath(string $name): string
    {
        return base_path('tests/Fixtures/humiq/'.$name.'.json');
    }

    /**
     * Posts an acknowledgement fixture exactly as HumIQ sends it — its envelope, its `id` as the
     * X-HumIQ-Delivery header, signed now with the test webhook secret — after $change (dot paths).
     *
     * @param  array<string, mixed>  $change
     */
    public static function postFixture(IntegrationConnection $connection, string $name, array $change = []): TestResponse
    {
        $envelope = self::fixture($name);

        foreach ($change as $path => $value) {
            Arr::set($envelope, $path, $value);
        }

        return self::signedPost($connection, $envelope, (string) $envelope['id']);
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
