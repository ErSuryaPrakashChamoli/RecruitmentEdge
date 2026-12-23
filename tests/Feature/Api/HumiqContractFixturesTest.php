<?php

use App\Enums\DocumentType;
use App\Enums\SeparationReason;
use App\Models\CandidateDocument;
use App\Models\CandidateJoining;
use App\Models\Employee;
use App\Models\HumiqCatalogue;
use App\Models\IntegrationDocumentTransfer;
use App\Models\User;
use App\Services\HireSeparationService;
use App\Services\Integrations\Humiq\HumiqDocuments;
use App\Services\Integrations\Humiq\HumiqSignature;
use Database\Factories\IntegrationConnectionFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use Tests\Feature\Api\HumiqWorld;

/*
 * Contract fixtures for the cross-repo check (HumIQ hand-over contract 1.3), in tests/Fixtures/humiq:
 *
 * - candidate.handed_over.json is what RMS's own code sends for the fixture hand-over, with HumIQ's lists
 *   read and a grade chosen from them — the request
 *   HumiqClient made (raw body and headers, signed with the test signing secret at a fixed time) —
 *   regenerated here on every run and compared with the committed file, so any drift in what RMS
 *   sends fails. After an intended change, regenerate it: HUMIQ_WRITE_FIXTURES=1 and run this test.
 * - handover.on_hold.json, handover.rejected.json and document.correction_requested.json are HumIQ's
 *   acknowledgements as HumIQ sends them (its envelope and data, contract §6), about that hand-over;
 *   HumiqHandoverTest posts them to RMS's receiver.
 * - separation.raised.json (contract 1.4) is what RMS sends when that person, joined on 4 Jan 2027 as HumIQ employee
 *   ACM00421, is separated in RMS with 8 Jan 2027 as the last working day; made and compared the same way.
 */
beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-12-14T09:00:00Z'));
    $this->humiq = HumiqWorld::build($this->tenant);
    HumiqWorld::fakeHumiq(HumiqWorld::accepted('hq_evt_fixture'));
    // What the document links are built from: fixed here, so the links (and their signatures) are too.
    config(['app.key' => 'base64:'.base64_encode(str_repeat('f', 32))]);
    URL::forceRootUrl('https://rms.example.com');
    URL::forceScheme('https');
});

test('RMS sends candidate.handed_over exactly as the committed contract fixture', function (): void {
    HumiqCatalogue::factory()->create(['integration_connection_id' => $this->humiq->connection->id]);
    HumiqWorld::handOverAsFixture($this->humiq->admin, ['humiq_grade_code' => 'G1']);

    /** @var Request $request */
    $request = Http::recorded()->sole()[0];
    $headers = collect(['Content-Type', 'Idempotency-Key', 'X-Correlation-Id', 'X-HumIQ-Timestamp', 'X-HumIQ-Signature'])
        ->mapWithKeys(fn (string $name): array => [$name => $request->header($name)[0] ?? null])->all();
    // The document's id is made from the tenant's and the document's database ids, which MySQL does not restart for
    // each test: the fixture keeps the id of a new database (both 1), with the body signed again for it.
    $document = json_decode($request->body(), true)['data']['documents'][0];
    $source = CandidateDocument::query()->where('document_type', DocumentType::IdProof)->sole();
    $body = str_replace($document['id'], HumiqDocuments::documentId(1, IntegrationDocumentTransfer::SOURCE_CANDIDATE_DOCUMENT, 1, $document['sha256']), $request->body());
    $fixture = [
        'contract' => 'rms-handover 1.3',
        'generated_by' => 'tests/Feature/Api/HumiqContractFixturesTest.php (RecruitmentEdge); regenerate with HUMIQ_WRITE_FIXTURES=1',
        'signing_secret' => IntegrationConnectionFactory::HUMIQ_SIGNING_SECRET,
        'request' => ['method' => $request->method(), 'url' => $request->url(), 'headers' => [...$headers, 'X-HumIQ-Signature' => HumiqSignature::sign(IntegrationConnectionFactory::HUMIQ_SIGNING_SECRET, $headers['X-HumIQ-Timestamp'], $body)], 'body' => $body],
        'envelope' => json_decode($body, true),
    ];
    $json = json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
    $path = HumiqWorld::fixturePath('candidate.handed_over');

    // The request is what the contract asks for, whatever the committed file says.
    expect(HumiqSignature::verify([IntegrationConnectionFactory::HUMIQ_SIGNING_SECRET], $headers['X-HumIQ-Timestamp'], $request->body(), [$headers['X-HumIQ-Signature']], 0, (int) $headers['X-HumIQ-Timestamp']))->toBeTrue()
        ->and($headers['X-HumIQ-Timestamp'])->toBe((string) Carbon::parse('2026-12-14T09:00:00Z')->getTimestamp())
        ->and($headers['Idempotency-Key'])->toBe(HumiqWorld::FIXTURE_EVENT_ID)
        ->and($document['id'])->toBe(HumiqDocuments::documentId($this->tenant->id, IntegrationDocumentTransfer::SOURCE_CANDIDATE_DOCUMENT, $source->id, $document['sha256']))
        ->and($fixture['envelope']['event_type'])->toBe('candidate.handed_over')
        ->and($fixture['envelope']['data']['handover']['reference'])->toBe('HO-2026-000001')
        ->and($fixture['envelope']['data']['documents'][0]['url'])->toStartWith('https://rms.example.com/api/v1/humiq/documents/doc_');

    if (getenv('HUMIQ_WRITE_FIXTURES') === '1') {
        file_put_contents($path, $json);
    }

    expect(is_file($path))->toBeTrue('The fixture is missing: run this test with HUMIQ_WRITE_FIXTURES=1 and commit tests/Fixtures/humiq/candidate.handed_over.json.')
        ->and(file_get_contents($path))->toBe($json);
});

test('the acknowledgement fixtures are in HumIQ\'s webhook shape and name the fixture hand-over', function (string $name, string $event): void {
    $handedOver = HumiqWorld::fixture('candidate.handed_over')['envelope'];
    $fixture = HumiqWorld::fixture($name);
    $data = $fixture['data'];

    expect(array_keys($fixture))->toBe(['id', 'event', 'occurred_at', 'tenant', 'correlation_id', 'subject', 'data'])
        ->and($fixture['event'])->toBe($event)
        ->and($data)->toMatchArray([
            'application_id' => $handedOver['data']['application_id'],
            'candidate_id' => $handedOver['data']['candidate']['id'],
            'offer_id' => $handedOver['data']['offer']['id'],
            'handover_reference' => $handedOver['data']['handover']['reference'],
        ]);

    if ($event === 'document.correction_requested') {
        expect($data['document'])->toEqual(array_intersect_key($handedOver['data']['documents'][0], array_flip(['id', 'type', 'sha256'])) + ['file_name' => $data['document']['file_name']])
            ->and($data['correction'])->toBeString()->not->toBeEmpty();
    } else {
        expect($data)->toMatchArray(['event_id' => $handedOver['event_id'], 'event_type' => 'candidate.handed_over']);
    }
})->with([
    'on hold' => ['handover.on_hold', 'handover.on_hold'],
    'rejected' => ['handover.rejected', 'handover.rejected'],
    'document correction' => ['document.correction_requested', 'document.correction_requested'],
]);

test('RMS sends separation.raised exactly as the committed contract fixture', function (): void {
    HumiqWorld::handOverAsFixture($this->humiq->admin);
    $offer = CandidateJoining::query()->sole()->offer;
    HumiqWorld::webhook($this->humiq->connection, 'employee.created', HumiqWorld::employeeCreated($offer, 'ACM00421', 'hq_emp_421'), 'dlv_created')->assertStatus(202);
    $this->travelTo(Carbon::parse('2027-01-08T09:00:00Z'));
    HumiqWorld::webhook($this->humiq->connection, 'employee.joined', ['employee_id' => 'hq_emp_421', 'employee_code' => 'ACM00421', 'effective_date' => '2027-01-04'], 'dlv_joined')->assertStatus(202);
    $raiser = User::factory()->create(['name' => 'Ravi Kumar', 'email' => 'ravi.kumar@acme.example.com', 'employee_id' => Employee::factory()->create(['employee_code' => 'EMP00031'])->id])->assignRole('chro');
    $sentBefore = Http::recorded()->count();

    Str::createUuidsUsing(fn (): UuidInterface => Uuid::fromString('0193c4a2-7e10-7d3a-9b1e-4f2a6c8d0e22'));

    try {
        app(HireSeparationService::class)->raise(CandidateJoining::query()->sole(), $raiser, ['last_working_day' => '2027-01-08', 'reason' => SeparationReason::Abandoned->value, 'remarks' => 'Has not come in since Monday; phone switched off.']);
    } finally {
        Str::createUuidsNormally();
    }

    /** @var Request $request */
    $request = Http::recorded()->slice($sentBefore)->sole()[0];
    $headers = collect(['Content-Type', 'Idempotency-Key', 'X-Correlation-Id', 'X-HumIQ-Timestamp', 'X-HumIQ-Signature'])
        ->mapWithKeys(fn (string $name): array => [$name => $request->header($name)[0] ?? null])->all();
    $fixture = [
        'contract' => 'rms-handover 1.4',
        'generated_by' => 'tests/Feature/Api/HumiqContractFixturesTest.php (RecruitmentEdge); regenerate with HUMIQ_WRITE_FIXTURES=1',
        'signing_secret' => IntegrationConnectionFactory::HUMIQ_SIGNING_SECRET,
        'request' => ['method' => $request->method(), 'url' => $request->url(), 'headers' => $headers, 'body' => $request->body()],
        'envelope' => json_decode($request->body(), true),
    ];
    $json = json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
    $path = HumiqWorld::fixturePath('separation.raised');

    expect(HumiqSignature::verify([IntegrationConnectionFactory::HUMIQ_SIGNING_SECRET], $headers['X-HumIQ-Timestamp'], $request->body(), [$headers['X-HumIQ-Signature']], 0, (int) $headers['X-HumIQ-Timestamp']))->toBeTrue()
        ->and($fixture['envelope']['event_type'])->toBe('separation.raised')
        ->and($fixture['envelope']['data']['employee'])->toBe(['employee_id' => 'hq_emp_421', 'employee_code' => 'ACM00421'])
        ->and($fixture['envelope']['data']['separation'])->toMatchArray(['reference' => 'SEP-2027-000001', 'exit_type' => 'absconding', 'days_served' => 4, 'alert' => 'high']);

    if (getenv('HUMIQ_WRITE_FIXTURES') === '1') {
        file_put_contents($path, $json);
    }

    expect(is_file($path))->toBeTrue('The fixture is missing: run this test with HUMIQ_WRITE_FIXTURES=1 and commit tests/Fixtures/humiq/separation.raised.json.')
        ->and(file_get_contents($path))->toBe($json);
});
