<?php

namespace App\Services\Integrations\Humiq;

use App\Enums\ConnectionStatus;
use App\Enums\InboundWebhookStatus;
use App\Enums\IntegrationOutboxStatus;
use App\Enums\RejectionCategory;
use App\Jobs\DeliverHumiqEvent;
use App\Jobs\ProcessInboundWebhook;
use App\Models\AuditLog;
use App\Models\InboundWebhookEvent;
use App\Models\IntegrationConnection;
use App\Models\IntegrationOutboxEvent;
use App\Models\RecruitmentRejectionReason;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Integrations\Connections\HumiqConnection;
use App\Services\Integrations\Http\UnsafeDestination;
use App\Services\Tenancy\TenantContext;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The tenant's HumIQ connection: settings, credentials, on/off, the connection test, and the
 * administrator's retry / dismiss of outbox events and reprocessing of HumIQ webhooks.
 *
 * - One connection per tenant, managed by members holding integrations.manage while the tenant is
 *   usable (switching it off is always possible). Every change is audited — never a credential:
 *   the audit says which credentials changed, not their values.
 * - The API key, signing secret and webhook secret are encrypted at rest and never shown again.
 *   A blank credential on an update keeps the stored one (credential rotation = entering a new one).
 *   A changed webhook secret keeps the previous one verifying for humiq.webhooks.rotation_overlap_hours.
 * - The base URL passes the SSRF guard when saved, and again before every call (HumiqClient).
 * - HumIQ's lists (HumiqCatalogues) are read when the connection is switched on or points at another
 *   HumIQ, and on request; which HumIQ record an RMS value stands for is settled here too.
 */
class HumiqConnectionService
{
    public function __construct(private readonly HumiqClient $client, private readonly HumiqCatalogues $catalogues) {}

    /**
     * The current tenant's HumIQ connection, if one was set up.
     */
    public static function current(): ?IntegrationConnection
    {
        return IntegrationConnection::query()->where('type', HumiqConnection::KEY)->first();
    }

    /**
     * Creates or updates the tenant's connection.
     *
     * @param  array{base_url: string, system_code: string, api_key?: string|null, signing_secret?: string|null, webhook_secret?: string|null, not_joined_reason_id?: int|string|null, enabled?: bool, handover_requires_confirmed_joining?: bool|null, handover_documents?: string|null, handover_details?: list<string>|null}  $settings
     */
    public function configure(User $actor, array $settings): IntegrationConnection
    {
        $this->authorise($actor);

        $baseUrl = rtrim(trim((string) ($settings['base_url'] ?? '')), '/');
        $systemCode = strtolower(trim((string) ($settings['system_code'] ?? '')));

        if (preg_match('/^[a-z0-9][a-z0-9_.-]{0,63}$/', $systemCode) !== 1) {
            throw new DomainException('Enter the integration code HumIQ shows for this connection (letters, digits, _ . -).');
        }

        try {
            $this->client->destination(HumiqClient::eventsUrl($baseUrl, $systemCode));
        } catch (UnsafeDestination $e) {
            throw new DomainException('HumIQ URL: '.$e->getMessage());
        }

        $reasonId = $this->notJoinedReason($settings['not_joined_reason_id'] ?? null);
        $credentials = collect(['api_key', 'signing_secret', 'webhook_secret'])
            ->mapWithKeys(fn (string $key): array => [$key => trim((string) ($settings[$key] ?? ''))])
            ->filter(fn (string $value): bool => $value !== '')
            ->all();

        foreach ($credentials as $key => $value) {
            if (mb_strlen($value) < 16 || mb_strlen($value) > 255 || preg_match('/\s/', $value) === 1) {
                throw new DomainException('The '.str_replace('_', ' ', $key).' looks incomplete: paste it exactly as HumIQ showed it.');
            }
        }

        $tenantId = TenantContext::current()->requireId();

        return DB::transaction(function () use ($actor, $baseUrl, $systemCode, $reasonId, $credentials, $settings, $tenantId): IntegrationConnection {
            Tenant::query()->whereKey($tenantId)->lockForUpdate()->firstOrFail();
            /** @var IntegrationConnection|null $connection */
            $connection = IntegrationConnection::query()->where('type', HumiqConnection::KEY)->lockForUpdate()->first();
            // Contract 1.1 hand-over checks: kept as they are unless the form sends them.
            $checks = HumiqHandovers::checks($connection);
            $documents = $settings['handover_documents'] ?? $checks['documents'];

            if (! array_key_exists((string) $documents, HumiqHandovers::documentOptions())) {
                throw new DomainException('Choose which joining documents a hand-over to HumIQ needs.');
            }

            $config = [
                'base_url' => $baseUrl, 'system_code' => $systemCode, 'not_joined_reason_id' => $reasonId, 'handler' => HumiqLifecycleHandler::KEY,
                'handover_requires_confirmed_joining' => (bool) ($settings['handover_requires_confirmed_joining'] ?? $checks['requires_confirmed_joining']),
                'handover_documents' => (string) $documents,
                'handover_details' => array_values(array_intersect(array_keys(HumiqHandovers::detailOptions()), (array) ($settings['handover_details'] ?? $checks['details']))),
            ];

            if ($connection === null) {
                if (count($credentials) < 3) {
                    throw new DomainException('Enter the API key, the signing secret and the webhook secret HumIQ issued for this connection.');
                }

                if (IntegrationConnection::query()->where('name', 'HumIQ HRMS')->exists()) {
                    throw new DomainException('Another integration connection is already named "HumIQ HRMS".');
                }

                $connection = IntegrationConnection::query()->create([
                    'type' => HumiqConnection::KEY,
                    'name' => 'HumIQ HRMS',
                    'status' => ($settings['enabled'] ?? false) ? ConnectionStatus::Active : ConnectionStatus::Disabled,
                    'public_key' => 'hq_'.Str::lower(Str::random(32)),
                    'config' => $config,
                    'secrets' => $credentials,
                    'created_by' => $actor->getKey(),
                    'updated_by' => $actor->getKey(),
                ]);

                AuditLog::record($connection, 'humiq_connection_created', null, [...self::auditable($config), 'status' => $connection->status->value]);

                return $connection;
            }

            $before = self::auditable((array) $connection->config);
            $movedHumiq = [$connection->config['base_url'] ?? null, $connection->config['system_code'] ?? null] !== [$baseUrl, $systemCode];
            $secrets = (array) $connection->secrets;

            if (isset($credentials['webhook_secret']) && $credentials['webhook_secret'] !== ($secrets['webhook_secret'] ?? null)) {
                $credentials['previous_webhook_secret'] = (string) ($secrets['webhook_secret'] ?? '');
                $credentials['previous_webhook_secret_expires_at'] = now()->addHours((int) config('humiq.webhooks.rotation_overlap_hours', 24))->getTimestamp();
            }

            $changed = array_keys(array_filter($credentials, fn (mixed $value, string $key): bool => in_array($key, ['api_key', 'signing_secret', 'webhook_secret'], true) && $value !== ($secrets[$key] ?? null), ARRAY_FILTER_USE_BOTH));

            $connection->forceFill([
                'config' => $config,
                'secrets' => [...$secrets, ...$credentials],
                'secret_rotated_at' => $changed !== [] ? now() : $connection->secret_rotated_at,
                'updated_by' => $actor->getKey(),
            ])->save();

            AuditLog::record($connection, 'humiq_connection_updated', $before, [...self::auditable($config), 'credentials_changed' => $changed]);

            if ($movedHumiq) {
                $this->catalogues->discard($connection);
                DB::afterCommit(fn () => HumiqCatalogues::dispatchDue());
            }

            return $connection;
        });
    }

    public function enable(User $actor): IntegrationConnection
    {
        $this->authorise($actor);

        return $this->switch(ConnectionStatus::Active, $actor, null);
    }

    public function disable(User $actor, string $reason): IntegrationConnection
    {
        // Switching off needs no usable tenant: an incident never waits.
        $this->authorise($actor, forDisabling: true);
        $reason = trim($reason);

        if ($reason === '') {
            throw new DomainException('A reason is required.');
        }

        return $this->switch(ConnectionStatus::Disabled, $actor, mb_substr($reason, 0, 255));
    }

    /**
     * Calls HumIQ with the stored credentials (HumiqClient::probe: writes nothing there) and records
     * the outcome on the connection — never a credential. Audited.
     *
     * @return array{ok: bool, message: string}
     */
    public function test(User $actor): array
    {
        $this->authorise($actor);
        $connection = self::current() ?? throw new DomainException('Set up the HumIQ connection first.');
        $result = $this->client->probe($connection);

        IntegrationConnection::query()->whereKey($connection->getKey())->update([
            'last_tested_at' => now(),
            'last_test_ok' => $result['ok'],
            'last_test_message' => mb_substr($result['message'], 0, 255),
            ...($result['ok'] ? ['last_connected_at' => now()] : []),
            'updated_at' => now(),
        ]);

        AuditLog::record($connection, 'humiq_connection_tested', null, ['ok' => $result['ok'], 'message' => mb_substr($result['message'], 0, 255)]);

        return $result;
    }

    /**
     * Sends a failed event again — the same event id and body, a fresh attempt budget. When HumIQ
     * refused it without storing it (any 4xx except an idempotency conflict), its document links are
     * renewed so HumIQ can still fetch the files.
     */
    public function retry(IntegrationOutboxEvent $event, User $actor): IntegrationOutboxEvent
    {
        $this->authorise($actor);

        $retried = DB::transaction(function () use ($event): IntegrationOutboxEvent {
            /** @var IntegrationOutboxEvent $locked */
            $locked = IntegrationOutboxEvent::query()->whereKey($event->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== IntegrationOutboxStatus::Failed) {
                throw new DomainException('Only a failed event can be retried.');
            }

            if ($locked->payload_purged_at !== null || $locked->payload === null) {
                throw new DomainException('This event\'s data was purged after its retention period; it cannot be sent again.');
            }

            $neverStored = $locked->last_response_status !== null && $locked->last_response_status >= 400 && $locked->last_response_status < 500 && $locked->last_error_code !== 'idempotency_conflict';
            $renew = $neverStored && $locked->documents_expire_at !== null;

            $locked->forceFill([
                'status' => IntegrationOutboxStatus::Pending,
                'attempts' => 0,
                'next_retry_at' => now(),
                'claimed_until' => null,
                'failed_at' => null,
                'manual_retries' => $locked->manual_retries + 1,
                ...($renew ? ['documents_expire_at' => HumiqDocuments::linkExpiry()] : []),
            ])->save();

            if ($renew) {
                $locked->documentTransfers()->update(['expires_at' => $locked->documents_expire_at, 'updated_at' => now()]);
            }

            AuditLog::record($locked, 'humiq_event_retried', null, ['event_id' => $locked->event_id, 'event_type' => $locked->event_type->value, 'manual_retry' => $locked->manual_retries, 'links_renewed' => $renew]);

            return $locked;
        });

        DB::afterCommit(function () use ($retried): void {
            DeliverHumiqEvent::dispatch((int) $retried->getKey());
        });

        return $retried;
    }

    /**
     * Gives up on a failed event (with a reason) so the candidate's later events can go. Audited.
     */
    public function dismiss(IntegrationOutboxEvent $event, User $actor, string $reason): IntegrationOutboxEvent
    {
        $this->authorise($actor, forDisabling: true);
        $reason = trim($reason);

        if ($reason === '') {
            throw new DomainException('A reason is required.');
        }

        $dismissed = DB::transaction(function () use ($event, $actor, $reason): IntegrationOutboxEvent {
            /** @var IntegrationOutboxEvent $locked */
            $locked = IntegrationOutboxEvent::query()->whereKey($event->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== IntegrationOutboxStatus::Failed) {
                throw new DomainException('Only a failed event can be dismissed.');
            }

            $locked->forceFill(['status' => IntegrationOutboxStatus::Dismissed, 'dismissed_at' => now(), 'dismissed_by' => $actor->getKey(), 'dismiss_reason' => mb_substr($reason, 0, 255), 'next_retry_at' => null])->save();
            AuditLog::record($locked, 'humiq_event_dismissed', null, ['event_id' => $locked->event_id, 'event_type' => $locked->event_type->value], $locked->dismiss_reason);

            return $locked;
        });

        DB::afterCommit(fn () => HumiqDelivery::releaseNext($dismissed));

        return $dismissed;
    }

    /**
     * Processes a failed or ignored HumIQ webhook again (e.g. after the offer was recorded as
     * accepted, or a not-joined reason was chosen). Audited.
     */
    public function reprocessWebhook(InboundWebhookEvent $event, User $actor): InboundWebhookEvent
    {
        $this->authorise($actor);

        $reset = DB::transaction(function () use ($event): InboundWebhookEvent {
            /** @var InboundWebhookEvent $locked */
            $locked = InboundWebhookEvent::query()->whereKey($event->getKey())->lockForUpdate()->firstOrFail();
            $connection = IntegrationConnection::query()->find($locked->integration_connection_id);

            if ($connection?->type !== HumiqConnection::KEY) {
                throw new DomainException('This is not a HumIQ webhook.');
            }

            if (! in_array($locked->status, [InboundWebhookStatus::Failed, InboundWebhookStatus::Ignored], true)) {
                throw new DomainException('Only a failed or ignored webhook can be processed again.');
            }

            $locked->forceFill(['status' => InboundWebhookStatus::Received, 'attempts' => 0, 'claimed_until' => null, 'last_error' => null, 'reprocess_count' => $locked->reprocess_count + 1])->save();
            AuditLog::record($locked, 'humiq_webhook_reprocessed', null, ['delivery' => $locked->external_id, 'reprocess' => $locked->reprocess_count]);

            return $locked;
        });

        DB::afterCommit(function () use ($reset): void {
            ProcessInboundWebhook::dispatch((int) $reset->getKey());
        });

        return $reset;
    }

    /**
     * Settings as the audit trail records them: the HumIQ host and integration code, no path query.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public static function auditable(array $config): array
    {
        return [
            'base_url' => is_string($config['base_url'] ?? null) ? strtok($config['base_url'], '?#') : null,
            'system_code' => $config['system_code'] ?? null,
            'not_joined_reason_id' => $config['not_joined_reason_id'] ?? null,
            'handover_requires_confirmed_joining' => $config['handover_requires_confirmed_joining'] ?? null,
            'handover_documents' => $config['handover_documents'] ?? null,
            'handover_details' => $config['handover_details'] ?? null,
        ];
    }

    /**
     * The Joining reasons RMS may record when HumIQ reports that a candidate did not join.
     *
     * @return array<int, string>
     */
    public static function notJoinedReasonOptions(): array
    {
        return RecruitmentRejectionReason::query()->where('category', RejectionCategory::Joining->value)->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all();
    }

    private function notJoinedReason(mixed $id): ?int
    {
        if (blank($id)) {
            return null;
        }

        if (! array_key_exists((int) $id, self::notJoinedReasonOptions())) {
            throw new DomainException('Choose an active Joining reason for candidates who do not join.');
        }

        return (int) $id;
    }

    private function switch(ConnectionStatus $to, User $actor, ?string $reason): IntegrationConnection
    {
        $switched = DB::transaction(function () use ($to, $actor, $reason): IntegrationConnection {
            /** @var IntegrationConnection|null $connection */
            $connection = IntegrationConnection::query()->where('type', HumiqConnection::KEY)->lockForUpdate()->first();

            if ($connection === null) {
                throw new DomainException('Set up the HumIQ connection first.');
            }

            if ($connection->status === $to) {
                throw new DomainException('The HumIQ connection is already '.strtolower($to->label()).'.');
            }

            $connection->forceFill($to === ConnectionStatus::Active
                ? ['status' => $to, 'disabled_at' => null, 'disabled_by' => null, 'disable_reason' => null, 'consecutive_failures' => 0, 'updated_by' => $actor->getKey()]
                : ['status' => $to, 'disabled_at' => now(), 'disabled_by' => $actor->getKey(), 'disable_reason' => $reason, 'updated_by' => $actor->getKey()])->save();

            AuditLog::record($connection, $to === ConnectionStatus::Active ? 'humiq_connection_enabled' : 'humiq_connection_disabled', ['status' => $to === ConnectionStatus::Active ? 'disabled' : 'active'], ['status' => $to->value], $reason);

            return $connection;
        });

        // Switched back on: events held while it was off go now, oldest first.
        if ($to === ConnectionStatus::Active) {
            DB::afterCommit(function (): void {
                HumiqCatalogues::dispatchDue();
                HumiqDelivery::dispatchDue();
            });
        }

        return $switched;
    }

    /**
     * Reads HumIQ's lists now (HumiqCatalogues).
     *
     * @throws DomainException when the actor may not, or HumIQ did not give its lists
     */
    public function refreshLists(User $actor): void
    {
        $this->authorise($actor);
        $error = $this->catalogues->refresh();

        if ($error !== null) {
            throw new DomainException($error);
        }
    }

    /**
     * Settles which HumIQ record an RMS location, department, designation or employment type stands for. Audited.
     */
    public function matchValue(User $actor, string $list, string $value, string $code): void
    {
        $this->authorise($actor);
        $this->catalogues->link($list, $value, $code);
    }

    private function authorise(User $actor, bool $forDisabling = false): void
    {
        $tenant = TenantContext::current()->requireTenant();

        if (! $forDisabling && ! $tenant->fresh()->isUsable()) {
            throw new DomainException('The HumIQ connection cannot be changed while the organisation is not active.');
        }

        if (! $actor->can('integrations.manage')) {
            throw new DomainException('Managing the HumIQ connection needs the integrations.manage permission.');
        }
    }
}
