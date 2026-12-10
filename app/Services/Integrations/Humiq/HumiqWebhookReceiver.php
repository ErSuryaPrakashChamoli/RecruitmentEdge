<?php

namespace App\Services\Integrations\Humiq;

use App\Enums\ConnectionStatus;
use App\Enums\InboundWebhookStatus;
use App\Jobs\ProcessInboundWebhook;
use App\Models\InboundWebhookEvent;
use App\Models\IntegrationConnection;
use App\Models\Tenant;
use App\Services\Api\ApiException;
use App\Services\Integrations\Connections\HumiqConnection;
use App\Services\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Receives HumIQ's signed lifecycle webhooks for one tenant — verify → store once → acknowledge →
 * queue, the same pattern as the SaaS-6 inbound webhooks, in HumIQ's own wire format:
 *
 * - The connection is found by its opaque public key in the URL (the one lookup made before a tenant
 *   is known); the tenant is the connection's. Nothing in the request names a tenant.
 * - Refused unless the tenant is usable and the connection switched on.
 * - X-HumIQ-Signature (or, during a HumIQ secret rotation, X-HumIQ-Signature-Previous) must be
 *   `sha256=` HMAC of "X-HumIQ-Timestamp.body" with the webhook secret (or the previous one during
 *   RMS's own overlap), the timestamp within humiq.webhooks.tolerance_seconds; constant-time.
 * - X-HumIQ-Delivery must equal the signed body's `id` (HumIQ's `ping` test alone has no id) and is
 *   stored once per connection: a retry or a replay is acknowledged as a duplicate and processed
 *   nowhere. HumIQ's `ping` test is acknowledged and not stored.
 * - The body is kept encrypted (inbound_webhook_events); HumiqLifecycleHandler applies it on the queue.
 */
class HumiqWebhookReceiver
{
    public const string DELIVERY_HEADER = 'X-HumIQ-Delivery';

    public function receive(Request $request, string $publicKey): JsonResponse
    {
        // An opaque, unguessable key; the tenant is not known yet (reviewed crossing).
        /** @var IntegrationConnection|null $connection */
        $connection = preg_match('/^hq_[a-z0-9]{32}$/', $publicKey) === 1
            ? IntegrationConnection::query()->withoutTenancy()->where('public_key', $publicKey)->where('type', HumiqConnection::KEY)->first()
            : null;

        if ($connection === null) {
            throw new ApiException('not_found', 'No such webhook endpoint.', 404);
        }

        $tenant = Tenant::query()->find($connection->tenant_id);

        if ($tenant === null || ! $tenant->isUsable()) {
            throw ApiException::forbidden('unavailable', 'This webhook endpoint is not accepting events.');
        }

        TenantContext::current()->setTenant($tenant);

        if ($connection->status !== ConnectionStatus::Active) {
            throw ApiException::forbidden('unavailable', 'This webhook endpoint is not accepting events.');
        }

        $body = $request->getContent();
        $signatures = [$request->headers->get(HumiqSignature::SIGNATURE_HEADER), $request->headers->get(HumiqSignature::PREVIOUS_SIGNATURE_HEADER)];

        if (! HumiqSignature::verify(self::webhookSecrets($connection), $request->headers->get(HumiqSignature::TIMESTAMP_HEADER), $body, $signatures, (int) config('humiq.webhooks.tolerance_seconds', 300), now()->getTimestamp())) {
            Log::warning('humiq.webhook_signature_invalid', ['connection_id' => $connection->getKey(), 'tenant_id' => $connection->tenant_id, 'ip' => $request->ip()]);
            IntegrationConnection::query()->whereKey($connection->getKey())->update(['last_failure_at' => now(), 'last_error' => 'Rejected a HumIQ webhook with an invalid signature or timestamp.', 'updated_at' => now()]);

            throw new ApiException('invalid_signature', 'The signature is missing, invalid or too old.', 401);
        }

        $payload = json_decode($body, true, 32);
        $delivery = (string) $request->headers->get(self::DELIVERY_HEADER, '');
        $type = is_array($payload) ? ($payload['event'] ?? $request->headers->get('X-HumIQ-Event')) : null;
        $bodyId = is_array($payload) && is_scalar($payload['id'] ?? null) ? (string) $payload['id'] : null;

        // The delivery header is not signed; the body's id is. Every HumIQ event carries id = delivery id
        // (only its `ping` test has none), so a captured event cannot be replayed under a new delivery id.
        if (preg_match('/^[\x21-\x7E]{1,191}$/', $delivery) !== 1 || ! is_array($payload) || ! is_string($type) || $type === '' || mb_strlen($type) > 100
            || ($bodyId === null ? ($type !== 'ping' || isset($payload['id'])) : $bodyId !== $delivery)) {
            throw new ApiException('invalid_payload', 'Send X-HumIQ-Delivery and a JSON body with "event" and "id" equal to the delivery id.', 422);
        }

        IntegrationConnection::query()->whereKey($connection->getKey())->update(['last_received_at' => now(), 'updated_at' => now()]);

        if ($type === 'ping') {
            return response()->json(['status' => 'ok']);
        }

        try {
            $event = InboundWebhookEvent::query()->create([
                'integration_connection_id' => $connection->getKey(),
                'external_id' => $delivery,
                'type' => $type,
                'payload_encrypted' => $payload,
                'payload_hash' => hash('sha256', $body),
                'status' => InboundWebhookStatus::Received,
                'received_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return response()->json(['status' => 'duplicate', 'id' => $delivery]);
        }

        ProcessInboundWebhook::dispatch((int) $event->getKey());

        return response()->json(['status' => 'accepted', 'id' => $delivery], 202);
    }

    /**
     * The webhook secret, and the previous one while RMS's own rotation overlap lasts.
     *
     * @return list<string>
     */
    public static function webhookSecrets(IntegrationConnection $connection): array
    {
        $secrets = (array) $connection->secrets;
        $valid = array_filter([(string) ($secrets['webhook_secret'] ?? '')]);

        if (filled($secrets['previous_webhook_secret'] ?? null) && (int) ($secrets['previous_webhook_secret_expires_at'] ?? 0) > now()->getTimestamp()) {
            $valid[] = (string) $secrets['previous_webhook_secret'];
        }

        return array_values($valid);
    }
}
