<?php

use App\Enums\ConnectionStatus;
use App\Enums\InboundWebhookStatus;
use App\Filament\Pages\HumiqIntegration;
use App\Models\AuditLog;
use App\Models\HumiqEmployeeLink;
use App\Models\InboundWebhookEvent;
use App\Models\IntegrationDocumentTransfer;
use App\Models\IntegrationOutboxEvent;
use App\Models\Tenant;
use App\Services\Integrations\Humiq\HumiqSignature;
use App\Services\Tenancy\TenantContext;
use Database\Factories\IntegrationConnectionFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Feature\Api\FakeHostResolver;
use Tests\Feature\Api\HumiqWorld;

/*
 * Two RMS tenants, each connected to its own HumIQ account (Acme → humiq.example.com "rms", Beta →
 * humiq-two.example.com "rms-two", each with its own API key, signing secret and webhook secret):
 * events, credentials, webhook secrets, employee codes, event history and document links never cross.
 */
beforeEach(function (): void {
    $this->acme = HumiqWorld::build($this->tenant);
    $this->beta = Tenant::factory()->create(['slug' => 'beta', 'name' => 'Beta Staffing']);
    $this->betaWorld = TenantContext::current()->run($this->beta, function (): HumiqWorld {
        $world = HumiqWorld::build($this->beta);
        $world->connection->forceFill([
            'config' => [...$world->connection->config, 'base_url' => 'https://humiq-two.example.com', 'system_code' => 'rms-two'],
            'secrets' => ['api_key' => 'hq_live_BetaApiKey0123456789', 'signing_secret' => 'hq_sign_BetaSigningSecret012345', 'webhook_secret' => 'hq_hook_BetaWebhookSecret012345'],
        ])->save();

        return $world;
    });

    FakeHostResolver::install(['humiq.example.com' => [FakeHostResolver::PUBLIC_ADDRESS], 'humiq-two.example.com' => [FakeHostResolver::PUBLIC_ADDRESS]]);
    Http::fake([
        HumiqWorld::EVENTS_URL => fn (): mixed => Http::response(['data' => ['id' => 'hq_evt_acme', 'status' => 'received', 'duplicate' => false]], 202),
        'https://humiq-two.example.com/api/v1/integrations/rms-two/events' => fn (): mixed => Http::response(['data' => ['id' => 'hq_evt_beta', 'status' => 'received', 'duplicate' => false]], 202),
    ]);
});

/**
 * Whether $request carries HumIQ's signature of its own body made with $secret.
 */
function humiqTenancySignedWith(Request $request, string $secret): bool
{
    return HumiqSignature::verify([$secret], $request->header(HumiqSignature::TIMESTAMP_HEADER)[0] ?? null, $request->body(), [$request->header(HumiqSignature::SIGNATURE_HEADER)[0] ?? null], 300, now()->getTimestamp());
}

test('each tenant\'s events go only to its own HumIQ account, with its own API key and signing secret', function (): void {
    $acmeOffer = $this->acme->release(HumiqWorld::offer());
    $betaOffer = TenantContext::current()->run($this->beta, fn () => $this->betaWorld->release(HumiqWorld::offer()));

    $requests = collect(Http::recorded())->map(fn (array $pair): Request => $pair[0])->values();
    $toAcme = $requests->filter(fn (Request $request): bool => $request->url() === HumiqWorld::EVENTS_URL)->values();
    $toBeta = $requests->filter(fn (Request $request): bool => str_starts_with($request->url(), 'https://humiq-two.example.com/'))->values();

    expect($requests)->toHaveCount(2)
        ->and($toAcme)->toHaveCount(1)
        ->and($toBeta)->toHaveCount(1)
        ->and($toAcme[0]->header('X-Api-Key'))->toBe([IntegrationConnectionFactory::HUMIQ_API_KEY])
        ->and($toBeta[0]->header('X-Api-Key'))->toBe(['hq_live_BetaApiKey0123456789'])
        ->and($toAcme[0]['data']['offer']['id'])->toBe($acmeOffer->offer_code)
        ->and($toBeta[0]['data']['offer']['id'])->toBe($betaOffer->offer_code)
        ->and(humiqTenancySignedWith($toAcme[0], IntegrationConnectionFactory::HUMIQ_SIGNING_SECRET))->toBeTrue()
        ->and(humiqTenancySignedWith($toAcme[0], 'hq_sign_BetaSigningSecret012345'))->toBeFalse()
        ->and(humiqTenancySignedWith($toBeta[0], 'hq_sign_BetaSigningSecret012345'))->toBeTrue()
        ->and(humiqTenancySignedWith($toBeta[0], IntegrationConnectionFactory::HUMIQ_SIGNING_SECRET))->toBeFalse();
});

test('webhook secrets, employee codes and event history stay inside their own tenant', function (): void {
    $acmeOffer = $this->acme->release(HumiqWorld::offer());
    $acmeCandidateId = $acmeOffer->candidateApplication->candidate_id;
    $acmeCreated = HumiqWorld::employeeCreated($acmeOffer, 'EMP-0001', 'hq_emp_1');
    [$betaCandidateId, $betaCreated] = TenantContext::current()->run($this->beta, function (): array {
        $offer = $this->betaWorld->release(HumiqWorld::offer());

        return [$offer->candidateApplication->candidate_id, HumiqWorld::employeeCreated($offer, 'EMP-0001', 'hq_emp_1')];
    });

    // Beta's webhook secret does not sign for Acme's endpoint; Beta's HumIQ cannot reach Acme's candidates.
    HumiqWorld::webhook($this->acme->connection, 'employee.created', $acmeCreated, 'dlv_a0', 'hq_hook_BetaWebhookSecret012345')->assertStatus(401);
    HumiqWorld::webhook($this->betaWorld->connection, 'employee.created', $acmeCreated, 'dlv_b0', 'hq_hook_BetaWebhookSecret012345')->assertStatus(202);

    expect(HumiqEmployeeLink::query()->withoutTenancy()->exists())->toBeFalse();

    // The same HumIQ employee code in the two accounts links each tenant's own candidate.
    HumiqWorld::webhook($this->acme->connection, 'employee.created', $acmeCreated, 'dlv_a1')->assertStatus(202);
    HumiqWorld::webhook($this->betaWorld->connection, 'employee.created', $betaCreated, 'dlv_b1', 'hq_hook_BetaWebhookSecret012345')->assertStatus(202);

    $links = HumiqEmployeeLink::query()->withoutTenancy()->orderBy('id')->get();
    expect($links->map(fn (HumiqEmployeeLink $link): array => [$link->tenant_id, $link->candidate_id, $link->humiq_employee_code])->all())
        ->toBe([[$this->tenant->id, $acmeCandidateId, 'EMP-0001'], [$this->beta->id, $betaCandidateId, 'EMP-0001']])
        ->and(TenantContext::current()->run($this->beta, fn (): InboundWebhookStatus => InboundWebhookEvent::query()->where('external_id', 'dlv_b0')->sole()->status))
        ->toBe(InboundWebhookStatus::Ignored);

    // Each tenant's administrators see only their own HumIQ events.
    $acmeEvents = IntegrationOutboxEvent::query()->get();
    $betaEvents = TenantContext::current()->run($this->beta, fn () => IntegrationOutboxEvent::query()->get());

    $this->actingAs($this->acme->admin);
    Livewire::test(HumiqIntegration::class)->assertCanSeeTableRecords($acmeEvents)->assertCanNotSeeTableRecords($betaEvents);

    $this->actInTenant($this->beta);
    $this->actingAs($this->betaWorld->admin);
    Livewire::test(HumiqIntegration::class)->assertCanSeeTableRecords($betaEvents)->assertCanNotSeeTableRecords($acmeEvents);
});

test('a document link serves only its own tenant\'s file, is audited there, and stops with that tenant\'s connection', function (): void {
    $this->acme->release(HumiqWorld::offer());
    TenantContext::current()->run($this->beta, fn () => $this->betaWorld->release(HumiqWorld::offer()));
    $urls = collect(Http::recorded())->mapWithKeys(fn (array $pair): array => [parse_url($pair[0]->url(), PHP_URL_HOST) => $pair[0]['data']['documents'][0]['url']]);
    $acmeTransfer = IntegrationDocumentTransfer::query()->sole();
    $betaTransfer = TenantContext::current()->run($this->beta, fn () => IntegrationDocumentTransfer::query()->sole());

    $acmeFile = $this->get($urls['humiq.example.com'])->assertOk()->streamedContent();
    $betaFile = $this->get($urls['humiq-two.example.com'])->assertOk()->streamedContent();

    expect(hash('sha256', $acmeFile))->toBe($acmeTransfer->sha256)
        ->and(hash('sha256', $betaFile))->toBe($betaTransfer->sha256)
        ->and($acmeTransfer->reference)->not->toBe($betaTransfer->reference)
        ->and(TenantContext::current()->run($this->tenant, fn (): array => AuditLog::query()->where('action', 'humiq_document_fetched')->pluck('auditable_id')->all()))->toBe([$acmeTransfer->id])
        ->and(TenantContext::current()->run($this->beta, fn (): array => AuditLog::query()->where('action', 'humiq_document_fetched')->pluck('auditable_id')->all()))->toBe([$betaTransfer->id]);

    TenantContext::current()->run($this->beta, fn () => $this->betaWorld->connection->forceFill(['status' => ConnectionStatus::Disabled])->save());

    $this->get($urls['humiq-two.example.com'])->assertForbidden();
    $this->get($urls['humiq.example.com'])->assertOk();
});
