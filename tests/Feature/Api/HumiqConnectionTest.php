<?php

use App\Enums\ConnectionStatus;
use App\Enums\InboundWebhookStatus;
use App\Enums\IntegrationOutboxStatus;
use App\Filament\Pages\HumiqIntegration;
use App\Filament\Pages\HumiqWebhooks;
use App\Filament\Pages\IntegrationConnections;
use App\Models\AuditLog;
use App\Models\CandidateDocument;
use App\Models\CandidateInformationSheet;
use App\Models\Employee;
use App\Models\HumiqEmployeeLink;
use App\Models\InboundWebhookEvent;
use App\Models\IntegrationConnection;
use App\Models\IntegrationDocumentTransfer;
use App\Models\IntegrationOutboxEvent;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Integrations\Http\HostResolver;
use App\Services\Integrations\Humiq\HumiqConnectionService;
use App\Services\Integrations\Humiq\HumiqDelivery;
use App\Services\Integrations\Humiq\HumiqDocuments;
use App\Services\Tenancy\TenantContext;
use Database\Factories\IntegrationConnectionFactory;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;
use Tests\Feature\Api\HumiqWorld;

/*
 * The HumIQ connection: per-tenant settings with encrypted credentials, a connection test, document
 * hand-over through signed expiring links, tenant isolation, no secrets or personal data in logs,
 * and the administrators' page.
 */
beforeEach(function (): void {
    $this->humiq = HumiqWorld::build($this->tenant);
    $this->settings = app(HumiqConnectionService::class);
});

test('the connection test passes when HumIQ accepts the key, code and signature, and records it', function (): void {
    HumiqWorld::fakeHumiq(HumiqWorld::refused(422, 'unsupported_event_type'));

    $result = $this->settings->test($this->humiq->admin);

    Http::assertSent(fn (Request $request): bool => $request['event_type'] === 'connection.test' && HumiqWorld::signedForHumiq($request));
    expect($result['ok'])->toBeTrue()
        ->and($this->humiq->connection->fresh())->last_test_ok->toBeTrue()->last_connected_at->not->toBeNull()
        ->and(IntegrationOutboxEvent::query()->exists())->toBeFalse()
        ->and(AuditLog::query()->where('action', 'humiq_connection_tested')->sole()->changes['ok'])->toBeTrue();
});

test('the connection test fails with HumIQ\'s answer when the credentials are wrong or HumIQ is unreachable', function (Closure $answer, string $expected): void {
    HumiqWorld::fakeHumiq($answer);

    $result = $this->settings->test($this->humiq->admin);

    expect($result['ok'])->toBeFalse()
        ->and($result['message'])->toContain($expected)
        ->and($this->humiq->connection->fresh())->last_test_ok->toBeFalse()->last_connected_at->toBeNull();
})->with([
    'wrong API key' => [HumiqWorld::refused(401, 'invalid_api_key', 'The API key is not valid.'), 'HumIQ answered 401 (invalid_api_key)'],
    'wrong signing secret' => [HumiqWorld::refused(401, 'invalid_signature'), 'invalid_signature'],
    'unreachable' => [Factory::failedConnection(), 'no answer'],
]);

test('settings keep credentials encrypted and out of the audit trail; a blank credential keeps the saved one', function (): void {
    $this->settings->configure($this->humiq->admin, ['base_url' => 'https://humiq.example.com/', 'system_code' => 'RMS', 'api_key' => 'hq_live_RotatedApiKey987654321', 'signing_secret' => '', 'webhook_secret' => null]);

    $connection = $this->humiq->connection->fresh();
    $raw = (string) DB::table('integration_connections')->where('tenant_id', $this->tenant->id)->where('id', $connection->id)->value('secrets');
    $audit = AuditLog::query()->where('action', 'humiq_connection_updated')->sole();

    expect($connection->secrets)->toMatchArray(['api_key' => 'hq_live_RotatedApiKey987654321', 'signing_secret' => IntegrationConnectionFactory::HUMIQ_SIGNING_SECRET, 'webhook_secret' => IntegrationConnectionFactory::HUMIQ_WEBHOOK_SECRET])
        ->and($connection->config)->toMatchArray(['base_url' => 'https://humiq.example.com', 'system_code' => 'rms'])
        ->and($connection->secret_rotated_at)->not->toBeNull()
        ->and($raw)->not->toContain('hq_live_RotatedApiKey987654321')
        ->and($audit->changes['credentials_changed'])->toBe(['api_key'])
        ->and(json_encode([$audit->old_values, $audit->changes]))->not->toContain('hq_live_RotatedApiKey987654321');
});

test('a new connection needs all three credentials and a safe HumIQ URL, and starts switched off', function (): void {
    $this->humiq->connection->delete();
    $settings = ['base_url' => 'https://humiq.example.com', 'system_code' => 'rms', 'api_key' => 'hq_live_FirstApiKey0123456789'];

    expect(fn () => $this->settings->configure($this->humiq->admin, $settings))->toThrow(DomainException::class, 'API key, the signing secret and the webhook secret')
        ->and(fn () => $this->settings->configure($this->humiq->admin, [...$settings, 'base_url' => 'http://10.0.0.8', 'signing_secret' => str_repeat('s', 20), 'webhook_secret' => str_repeat('w', 20)]))->toThrow(DomainException::class, 'HumIQ URL');

    $connection = $this->settings->configure($this->humiq->admin, [...$settings, 'signing_secret' => str_repeat('s', 20), 'webhook_secret' => str_repeat('w', 20)]);

    expect($connection)->status->toBe(ConnectionStatus::Disabled)->public_key->toMatch('/^hq_[a-z0-9]{32}$/');
});

test('HumIQ on the private network connects in production only once the operator names its host', function (): void {
    app(HostResolver::class)->answers['humiq.example.com'] = ['192.168.10.20'];
    HumiqWorld::fakeHumiq(HumiqWorld::refused(422, 'unsupported_event_type'));
    app()->detectEnvironment(fn (): string => 'production');
    $settings = ['base_url' => 'https://humiq.example.com', 'system_code' => 'rms'];

    expect(fn () => $this->settings->configure($this->humiq->admin, $settings))->toThrow(DomainException::class, 'private or reserved network address')
        ->and($this->settings->test($this->humiq->admin)['ok'])->toBeFalse();
    Http::assertNothingSent();

    config(['humiq.private_hosts' => ['humiq.example.com']]);

    expect($this->settings->configure($this->humiq->admin, $settings)->config['base_url'])->toBe('https://humiq.example.com')
        ->and($this->settings->test($this->humiq->admin)['ok'])->toBeTrue();
});

test('only members holding integrations.manage change the connection', function (): void {
    $recruiter = User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('recruiter');

    expect(fn () => $this->settings->disable($recruiter, 'Not mine'))->toThrow(DomainException::class)
        ->and($this->humiq->connection->fresh()->status)->toBe(ConnectionStatus::Active);
});

test('documents are handed over as signed, read-only links with their SHA-256, served until the link expires', function (): void {
    HumiqWorld::fakeHumiq(HumiqWorld::accepted());
    $this->humiq->release(HumiqWorld::offer());
    $transfer = IntegrationDocumentTransfer::query()->sole();
    $document = HumiqWorld::sentEvents()[0]['data']['documents'][0];

    expect($document)->toMatchArray(['type' => $transfer->document_type, 'file_name' => $transfer->file_name, 'sha256' => $transfer->sha256])
        ->and($document['url'])->toContain('signature=')
        ->and($transfer->expires_at->lte(now()->addHours(24)))->toBeTrue()
        ->and(json_encode(IntegrationOutboxEvent::query()->sole()->payload))->not->toContain('signature=');

    $download = $this->get($document['url'])->assertOk()->assertHeader('Cache-Control', 'no-store, private');

    expect(hash('sha256', $download->streamedContent()))->toBe($transfer->sha256)
        ->and($transfer->fresh())->fetch_count->toBe(1)->first_fetched_at->not->toBeNull();

    $this->get(str_replace('signature=', 'signature=0', $document['url']))->assertForbidden();
    $this->travelTo($transfer->expires_at->addMinute());
    $this->get($document['url'])->assertForbidden();
});

test('a document changed after it was handed over is not served', function (): void {
    HumiqWorld::fakeHumiq(HumiqWorld::accepted());
    $this->humiq->release(HumiqWorld::offer());
    $transfer = IntegrationDocumentTransfer::query()->sole();
    $url = HumiqWorld::sentEvents()[0]['data']['documents'][0]['url'];
    $path = app(HumiqDocuments::class)->file($transfer)['path'];

    Storage::disk('local')->put($path, 'tampered');

    $this->get($url)->assertStatus(410);
    expect($transfer->fresh()->fetch_count)->toBe(0);
});

test('salary slips, bank details and unclassified uploads are never handed over, even when the configuration lists them', function (): void {
    config(['humiq.documents.types' => [...config('humiq.documents.types'), 'salary_slip', 'bank_details']]);
    HumiqWorld::fakeHumiq(HumiqWorld::accepted());
    $offer = HumiqWorld::offer();

    foreach (['id_proof', 'salary_slip', 'bank_details', 'other'] as $type) {
        Storage::disk('local')->put("humiq-test/{$type}.pdf", "%PDF {$type}");
        CandidateDocument::factory()->forCandidate($offer->candidateApplication->candidate)->create(['document_type' => $type, 'file_path' => "humiq-test/{$type}.pdf"]);
    }

    $this->humiq->release($offer);

    $handedOver = IntegrationDocumentTransfer::query()->orderBy('id')->pluck('document_type')->all();
    $sent = collect(HumiqWorld::sentEvents()[0]['data']['documents'])->pluck('type')->all();
    expect($handedOver)->toContain('id_proof')
        ->and($sent)->toBe($handedOver)
        ->and(array_values(array_intersect($handedOver, ['salary_slip', 'bank_details', 'other'])))->toBe([]);
});

test('the photo on the candidate\'s latest information form is handed over as their photo, served like every document', function (): void {
    HumiqWorld::fakeHumiq(HumiqWorld::accepted());
    $offer = HumiqWorld::offer();
    $candidateId = $offer->candidateApplication->candidate_id;
    Storage::disk('local')->put('information-sheets/first.jpg', 'first photo');
    Storage::disk('local')->put('information-sheets/again.jpg', 'photo sent again');
    CandidateInformationSheet::factory()->received()->create(['candidate_id' => $candidateId, 'photo_path' => 'information-sheets/first.jpg', 'submitted_at' => now()->subDays(3)]);
    CandidateInformationSheet::factory()->received()->create(['candidate_id' => $candidateId, 'photo_path' => 'information-sheets/again.jpg', 'submitted_at' => now()->subDay()]);
    CandidateInformationSheet::factory()->create(['candidate_id' => $candidateId]);

    $this->humiq->release($offer);

    $photos = collect(HumiqWorld::sentEvents()[0]['data']['documents'])->where('type', 'photo')->values();
    expect($photos)->toHaveCount(1)
        ->and($photos[0])->toMatchArray(['file_name' => 'photo.jpg', 'sha256' => hash('sha256', 'photo sent again')]);
    expect($this->get($photos[0]['url'])->assertOk()->streamedContent())->toBe('photo sent again');
});

test('every fetch of a document is counted and audited; an unsigned, altered or unknown link, or one while the connection is off, serves nothing', function (): void {
    HumiqWorld::fakeHumiq(HumiqWorld::accepted());
    $this->humiq->release(HumiqWorld::offer());
    $transfer = IntegrationDocumentTransfer::query()->sole();
    $url = HumiqWorld::sentEvents()[0]['data']['documents'][0]['url'];

    $this->get($url)->assertOk();
    $this->get($url)->assertOk();

    expect($transfer->fresh()->fetch_count)->toBe(2)
        ->and(AuditLog::query()->where('action', 'humiq_document_fetched')->pluck('actor_kind')->all())->toBe(['integration', 'integration']);

    $this->get(strtok($url, '?'))->assertForbidden();
    $this->get(str_replace($transfer->reference, 'doc_'.str_repeat('a', 40), $url))->assertForbidden();
    $this->get(URL::temporarySignedRoute('api.v1.humiq.documents.show', now()->addHour(), ['reference' => 'doc_'.str_repeat('b', 40)]))->assertNotFound();
    $this->humiq->connection->forceFill(['status' => ConnectionStatus::Disabled])->save();
    $this->get($url)->assertForbidden();

    expect($transfer->fresh()->fetch_count)->toBe(2);
});

test('each tenant\'s HumIQ connection sees only its own events, candidates and webhooks', function (): void {
    HumiqWorld::fakeHumiq(HumiqWorld::accepted());
    $beta = Tenant::factory()->create(['slug' => 'beta', 'name' => 'Beta Staffing']);
    $betaConnection = TenantContext::current()->run($beta, fn () => IntegrationConnection::factory()->humiq()->create(['secrets' => ['api_key' => 'hq_live_BetaApiKey0123456789', 'signing_secret' => 'hq_sign_BetaSigningSecret012345', 'webhook_secret' => 'hq_hook_BetaWebhookSecret012345']]));
    $offer = $this->humiq->release(HumiqWorld::offer());

    Http::assertSent(fn (Request $request): bool => $request->header('X-Api-Key') === [IntegrationConnectionFactory::HUMIQ_API_KEY]);
    expect(TenantContext::current()->run($beta, fn (): int => IntegrationOutboxEvent::query()->count()))->toBe(0);

    HumiqWorld::webhook($betaConnection, 'employee.created', HumiqWorld::employeeCreated($offer))->assertStatus(401);
    HumiqWorld::webhook($betaConnection, 'employee.created', HumiqWorld::employeeCreated($offer), 'dlv_beta', 'hq_hook_BetaWebhookSecret012345')->assertStatus(202);

    $stored = TenantContext::current()->run($beta, fn () => InboundWebhookEvent::query()->sole());
    expect($stored->status)->toBe(InboundWebhookStatus::Ignored)
        ->and($stored->last_error)->toContain('No RMS candidate')
        ->and(HumiqEmployeeLink::query()->withoutTenancy()->exists())->toBeFalse();
});

test('neither credentials, personal data nor document links reach the logs', function (): void {
    $lines = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$lines): void {
        $lines[] = $log->message.' '.json_encode($log->context);
    });
    HumiqWorld::fakeHumiq(HumiqWorld::refused(503, 'maintenance'), HumiqWorld::accepted());
    $offer = $this->humiq->release(HumiqWorld::offer());
    $candidate = $offer->candidateApplication->candidate;
    $event = IntegrationOutboxEvent::query()->sole();
    $this->travelTo($event->next_retry_at);
    app(HumiqDelivery::class)->deliver($event->id);
    HumiqWorld::webhook($this->humiq->connection, 'employee.created', HumiqWorld::employeeCreated($offer), secret: 'wrong-secret-0123456789abcdef');

    $logged = implode("\n", $lines);
    expect($lines)->not->toBeEmpty();

    foreach ([IntegrationConnectionFactory::HUMIQ_API_KEY, IntegrationConnectionFactory::HUMIQ_SIGNING_SECRET, IntegrationConnectionFactory::HUMIQ_WEBHOOK_SECRET, (string) $candidate->email, (string) $candidate->mobile, (string) $candidate->full_name, 'signature='] as $secret) {
        expect($logged)->not->toContain($secret);
    }
});

test('administrators see the connection, its events and webhooks, and retry a failed event from the page', function (): void {
    HumiqWorld::fakeHumiq(HumiqWorld::refused(422, 'validation_failed'), HumiqWorld::accepted());
    $this->humiq->release(HumiqWorld::offer());
    $failed = IntegrationOutboxEvent::query()->sole();
    $this->actingAs($this->humiq->admin);

    Livewire::test(HumiqIntegration::class)
        ->assertSee(route('api.v1.hooks.humiq', $this->humiq->connection->public_key))
        ->assertSee('Failed events need attention')
        ->assertCanSeeTableRecords([$failed])
        ->callTableAction('retry', $failed)
        ->assertNotified('Event queued again');
    Livewire::test(HumiqWebhooks::class)->assertOk();
    Livewire::test(IntegrationConnections::class)->assertCanNotSeeTableRecords([$this->humiq->connection]);

    expect($failed->fresh()->status)->toBe(IntegrationOutboxStatus::Delivered);
});

test('settings are saved from the page without showing the saved credentials', function (): void {
    $this->actingAs($this->humiq->admin);

    Livewire::test(HumiqIntegration::class)
        ->mountAction('configure')
        ->assertActionDataSet(['base_url' => 'https://humiq.example.com', 'system_code' => 'rms', 'api_key' => null])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($this->humiq->connection->fresh()->secrets['api_key'])->toBe(IntegrationConnectionFactory::HUMIQ_API_KEY);
});

test('the first setup starts with the recommended hand-over checks, and saves them', function (): void {
    $this->humiq->connection->delete();
    $this->actingAs($this->humiq->admin);
    $details = ['personal', 'address', 'family', 'emergency_contact', 'education', 'previous_employment', 'statutory', 'documents', 'reporting_manager', 'shift', 'grade', 'employee_category'];

    Livewire::test(HumiqIntegration::class)
        ->mountAction('configure')
        ->assertActionDataSet(['handover_requires_confirmed_joining' => true, 'handover_documents' => 'verified', 'handover_details' => $details, 'enabled' => false])
        ->setActionData(['base_url' => 'https://humiq.example.com', 'system_code' => 'rms', 'api_key' => 'hq_live_FirstApiKey0123456789', 'signing_secret' => str_repeat('s', 20), 'webhook_secret' => str_repeat('w', 20)])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect(HumiqConnectionService::current())->status->toBe(ConnectionStatus::Disabled)
        ->config->toMatchArray(['handover_requires_confirmed_joining' => true, 'handover_documents' => 'verified', 'handover_details' => $details]);
});

test('members without integrations.manage reach neither HumIQ page', function (string $page): void {
    $recruiter = User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('recruiter');

    $this->actingAs($recruiter)->get($page::getUrl())->assertForbidden();
})->with([HumiqIntegration::class, HumiqWebhooks::class]);
