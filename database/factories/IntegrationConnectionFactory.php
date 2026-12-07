<?php

namespace Database\Factories;

use App\Enums\ConnectionStatus;
use App\Enums\WebhookEventType;
use App\Models\IntegrationConnection;
use App\Services\Integrations\Connections\HumiqConnection;
use App\Services\Integrations\Connections\InboundWebhookConnection;
use App\Services\Integrations\Connections\OutboundWebhookConnection;
use App\Services\Integrations\Handlers\ApplicationsSubmitHandler;
use App\Services\Integrations\Humiq\HumiqLifecycleHandler;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * SaaS-6 fixture: an outbound webhook endpoint (default) or an inbound source (inbound()), with
 * secret self::SECRET; or the HumIQ HRMS connection (humiq()) with the HUMIQ_* credentials. Real
 * connections are created by IntegrationConnectionService / HumiqConnectionService.
 *
 * @extends Factory<IntegrationConnection>
 */
class IntegrationConnectionFactory extends Factory
{
    public const string SECRET = 'whsec_TestSecret0123456789TestSecret0123456789';

    public const string HUMIQ_API_KEY = 'hq_live_TestApiKey0123456789abcdef';

    public const string HUMIQ_SIGNING_SECRET = 'hq_sign_TestSigningSecret0123456789';

    public const string HUMIQ_WEBHOOK_SECRET = 'hq_hook_TestWebhookSecret0123456789';

    public function definition(): array
    {
        return [
            'type' => OutboundWebhookConnection::KEY,
            'name' => 'Endpoint '.Str::random(8),
            'status' => ConnectionStatus::Active,
            'config' => ['url' => 'https://hooks.example.com/recruitment', 'events' => array_map(fn (WebhookEventType $type): string => $type->value, WebhookEventType::cases())],
            'secrets' => ['current' => self::SECRET],
        ];
    }

    public function inbound(): static
    {
        return $this->state(fn (): array => [
            'type' => InboundWebhookConnection::KEY,
            'public_key' => 'in_'.Str::lower(Str::random(32)),
            'config' => ['handler' => ApplicationsSubmitHandler::KEY],
        ]);
    }

    /**
     * The tenant's HumIQ connection to https://humiq.example.com, integration code "rms".
     */
    public function humiq(): static
    {
        return $this->state(fn (): array => [
            'type' => HumiqConnection::KEY,
            'name' => 'HumIQ HRMS',
            'public_key' => 'hq_'.Str::lower(Str::random(32)),
            'config' => ['base_url' => 'https://humiq.example.com', 'system_code' => 'rms', 'not_joined_reason_id' => null, 'handler' => HumiqLifecycleHandler::KEY],
            'secrets' => ['api_key' => self::HUMIQ_API_KEY, 'signing_secret' => self::HUMIQ_SIGNING_SECRET, 'webhook_secret' => self::HUMIQ_WEBHOOK_SECRET],
        ]);
    }
}
