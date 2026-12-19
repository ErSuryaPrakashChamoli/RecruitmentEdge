<?php

namespace App\Services\Integrations\Humiq;

use App\Enums\ConnectionStatus;
use App\Enums\EmploymentType;
use App\Jobs\RefreshHumiqCatalogue;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Designation;
use App\Models\HumiqCatalogue;
use App\Models\IntegrationConnection;
use App\Models\Location;
use App\Models\Shift;
use App\Services\Integrations\Connections\HumiqConnection;
use App\Services\Tenancy\TenantContext;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * HumIQ's lists in RMS (contract 1.2 §7a): reads them, keeps the last good copy per connection, and keeps which HumIQ
 * record each RMS value stands for.
 *
 * - Read every humiq.lists.every_hours (integrations:sweep), when the connection is switched on or changed, on request,
 *   and before a hand-over when older than humiq.lists.hand_over_minutes. Always outside a transaction.
 * - A failed read keeps the copy RMS has and records why; a HumIQ that does not answer lists yet leaves RMS without
 *   any, and everything works as before: names are sent and HumIQ matches them.
 */
class HumiqCatalogues
{
    /** @var array<int, HumiqLists|null> tenant id => lists read in this request */
    private array $read = [];

    public function __construct(private readonly HumiqClient $client) {}

    public function current(): ?HumiqCatalogue
    {
        $connection = HumiqConnectionService::current();

        return $connection === null ? null : HumiqCatalogue::query()->where('integration_connection_id', $connection->id)->first();
    }

    /**
     * What the current tenant may choose from, or null when HumIQ has never given its lists.
     */
    public function lists(): ?HumiqLists
    {
        $tenantId = TenantContext::current()->requireId();

        if (! array_key_exists($tenantId, $this->read)) {
            $catalogue = $this->current();
            $this->read[$tenantId] = $catalogue?->lists !== null ? new HumiqLists((array) $catalogue->lists, (array) $catalogue->links) : null;
        }

        return $this->read[$tenantId];
    }

    /**
     * Reads the lists from HumIQ now.
     *
     * @return string|null what went wrong, null when the lists are up to date
     */
    public function refresh(): ?string
    {
        $connection = HumiqConnectionService::current();

        if ($connection === null) {
            return 'Set up the HumIQ connection first (Administration → HumIQ HRMS).';
        }

        $answer = $this->client->masters($connection);
        $lists = $answer->accepted() ? HumiqLists::clean($answer->data) : null;
        $error = match (true) {
            $lists !== null => null,
            $answer->accepted() => 'HumIQ\'s answer could not be read as its lists.',
            $answer->status === 404 => 'This HumIQ does not give its lists yet: it needs an update.',
            default => ($answer->status !== null ? "HumIQ answered {$answer->status}: " : '').$answer->message,
        };

        $catalogue = HumiqCatalogue::query()->firstOrNew(['integration_connection_id' => $connection->id]);
        $catalogue->fill([
            'checked_at' => now(),
            'last_error' => $error !== null ? mb_substr($error, 0, 255) : null,
            ...($lists !== null ? ['lists' => $lists, 'fetched_at' => now()] : []),
        ])->save();

        $this->forget();

        return $error;
    }

    /**
     * Before a hand-over: reads the lists again when the last read is older than humiq.lists.hand_over_minutes.
     */
    public function refreshIfOld(): void
    {
        $checkedAt = $this->current()?->checked_at;

        if (HumiqConnectionService::current()?->status === ConnectionStatus::Active
            && ($checkedAt === null || $checkedAt->lte(now()->subMinutes((int) config('humiq.lists.hand_over_minutes', 10))))) {
            $this->refresh();
        }
    }

    /**
     * Queues a read when the current tenant's switched-on connection is due for one.
     */
    public static function dispatchDue(): int
    {
        $connection = IntegrationConnection::query()->where('type', HumiqConnection::KEY)->where('status', ConnectionStatus::Active->value)->first();

        if ($connection === null) {
            return 0;
        }

        $catalogue = HumiqCatalogue::query()->where('integration_connection_id', $connection->id)->first();
        $nextCheck = match (true) {
            $catalogue?->checked_at === null => null,
            $catalogue->last_error !== null => $catalogue->checked_at->addMinutes((int) config('humiq.lists.retry_minutes', 60)),
            default => $catalogue->checked_at->addHours((int) config('humiq.lists.every_hours', 6)),
        };

        if ($nextCheck !== null && $nextCheck->isFuture()) {
            return 0;
        }

        RefreshHumiqCatalogue::dispatch((int) $connection->id);

        return 1;
    }

    /**
     * The connection now points at another HumIQ: its lists are not this one's. The links stay, and count only for
     * codes the new lists have.
     */
    public function discard(IntegrationConnection $connection): void
    {
        HumiqCatalogue::query()->where('integration_connection_id', $connection->id)
            ->update(['lists' => null, 'fetched_at' => null, 'checked_at' => null, 'last_error' => null, 'updated_at' => now()]);

        $this->forget();
    }

    /**
     * Remembers which HumIQ record an RMS value stands for. The caller has checked that the user may; audited.
     *
     * @throws DomainException when RMS or HumIQ has no such value
     */
    public function link(string $list, string $value, string $code): void
    {
        DB::transaction(function () use ($list, $value, $code): void {
            $catalogue = $this->current();
            $catalogue = $catalogue !== null ? HumiqCatalogue::query()->whereKey($catalogue->id)->lockForUpdate()->first() : null;
            $entry = $catalogue?->lists !== null ? (new HumiqLists((array) $catalogue->lists))->entry($list, $code) : null;
            $name = $this->rmsName($list, $value);

            if ($entry === null || $name === null) {
                throw new DomainException('HumIQ no longer has that '.strtolower(HumiqLists::MATCHED[$list] ?? 'value').': refresh the lists and choose again.');
            }

            $links = (array) $catalogue->links;
            $before = $links[$list][$value] ?? null;

            if ($before === $code) {
                return;
            }

            $links[$list] = [$value => $code] + ($links[$list] ?? []);
            $catalogue->update(['links' => $links]);
            AuditLog::record($catalogue->connection, 'humiq_value_matched', ['list' => $list, 'value' => $name, 'humiq_code' => $before], ['list' => $list, 'value' => $name, 'humiq_code' => $code]);
        });

        $this->forget();
    }

    /**
     * RMS's own values of a list HumIQ must recognise: id (or employment type) => name.
     *
     * @return array<string, string>
     */
    public function rmsValues(string $list): array
    {
        $names = fn (Builder $query): array => $query->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all();

        return match ($list) {
            'location' => $names(Location::query()),
            'department' => $names(Department::query()),
            'designation' => $names(Designation::query()),
            'shift' => $names(Shift::query()),
            'employment_type' => collect(EmploymentType::cases())->mapWithKeys(fn (EmploymentType $type): array => [$type->value => $type->label()])->all(),
            default => [],
        };
    }

    /**
     * The name of one RMS value, also of a record no longer in use: somebody may still be joining in it.
     */
    private function rmsName(string $list, string $value): ?string
    {
        return match ($list) {
            'location' => Location::query()->withTrashed()->whereKey($value)->value('name'),
            'department' => Department::query()->withTrashed()->whereKey($value)->value('name'),
            'designation' => Designation::query()->withTrashed()->whereKey($value)->value('name'),
            'shift' => Shift::query()->withTrashed()->whereKey($value)->value('name'),
            'employment_type' => EmploymentType::tryFrom($value)?->label(),
            default => null,
        };
    }

    /**
     * RMS's active values HumIQ's lists do not recognise yet.
     *
     * @return array<string, array<string, string>> list => RMS value => name
     */
    public function unmatched(): array
    {
        $lists = $this->lists();

        if ($lists === null) {
            return [];
        }

        $shiftCodes = Shift::query()->pluck('code', 'id')->all();

        return collect(array_keys(HumiqLists::MATCHED))
            ->filter(fn (string $list): bool => $lists->entries($list) !== [])
            ->mapWithKeys(fn (string $list): array => [$list => array_filter($this->rmsValues($list),
                fn (string $name, int|string $value): bool => $lists->match($list, (string) $value, $name, code: $list === 'shift' ? $shiftCodes[$value] ?? null : null) === null, ARRAY_FILTER_USE_BOTH)])
            ->filter()->all();
    }

    /**
     * The lists or links changed, or a change of them was rolled back: read them again.
     */
    public function forget(): void
    {
        $this->read = [];
    }
}
