<?php

namespace App\Services\Integrations\Connections;

use App\Services\Integrations\Contracts\ConnectionType;

/**
 * The tenant's connection to its HumIQ HRMS (at most one per tenant): RMS sends signed recruitment
 * events to HumIQ's Integration Hub and receives HumIQ's signed lifecycle webhooks at
 * /api/v1/hooks/humiq/{public key}.
 *
 * config: base_url, system_code, not_joined_reason_id (optional). secrets (encrypted): api_key,
 * signing_secret, webhook_secret, and during a webhook-secret change previous_webhook_secret with
 * previous_webhook_secret_expires_at. Managed only by HumiqConnectionService.
 */
final class HumiqConnection implements ConnectionType
{
    public const string KEY = 'humiq';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'HumIQ HRMS';
    }

    /**
     * Outbound first (RMS sends HumIQ its offer events); HumIQ's webhooks come back on the same connection.
     */
    public function direction(): string
    {
        return 'outbound';
    }
}
