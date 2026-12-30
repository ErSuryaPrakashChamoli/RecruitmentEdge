<?php

namespace App\Filament\Platform\Widgets;

use App\Enums\ComplianceExportStatus;
use App\Enums\DeletionRequestStatus;
use App\Enums\PlatformCapability;
use App\Enums\PlatformEventSeverity;
use App\Enums\TenantStatus;
use App\Filament\Platform\Concerns\InteractsWithPlatform;
use App\Models\ComplianceExport;
use App\Models\PlatformEvent;
use App\Models\Tenant;
use App\Models\TenantDeletionRequest;
use App\Services\Platform\PlatformDirectory;
use Closure;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * SaaS-5: counts only — tenants by state, open platform work, failures waiting for an operator.
 */
class PlatformOverview extends StatsOverviewWidget
{
    use InteractsWithPlatform;

    public static function canView(): bool
    {
        return self::allows(PlatformCapability::TenantsView);
    }

    protected function getStats(): array
    {
        return [
            $this->read('Tenants in use', function (Stat $stat): Stat {
                $byStatus = Tenant::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
                $usable = collect(TenantStatus::usableValues())->sum(fn (string $status): int => (int) ($byStatus[$status] ?? 0));
                $closed = (int) $byStatus->sum() - $usable;

                return $stat->value($usable)->description("{$closed} closed, suspended or provisioning");
            }),
            $this->read('Open deletions', function (Stat $stat): Stat {
                $failedPurges = TenantDeletionRequest::query()->where('status', DeletionRequestStatus::Failed->value)->count();

                return $stat->value(TenantDeletionRequest::query()->where('is_open', true)->count())
                    ->description("{$failedPurges} failed purges")
                    ->color($failedPurges > 0 ? 'danger' : 'gray');
            }),
            $this->read('Support access', function (Stat $stat): Stat {
                $support = app(PlatformDirectory::class)->supportCounts();

                return $stat->value($support['active'])->description("{$support['requested']} awaiting the tenant");
            }),
            $this->read('Critical events', function (Stat $stat): Stat {
                $criticalEvents = PlatformEvent::query()->where('severity', PlatformEventSeverity::Critical->value)->whereNull('acknowledged_at')->count();

                return $stat->value($criticalEvents)
                    ->description('Not acknowledged')
                    ->color($criticalEvents > 0 ? 'danger' : 'gray');
            }),
            $this->read('Failed jobs', fn (Stat $stat): Stat => $stat->value(DB::table('failed_jobs')->count())->description('All tenants and the platform')),
            $this->read('Compliance exports', fn (Stat $stat): Stat => $stat
                ->value(ComplianceExport::query()->where('status', ComplianceExportStatus::Ready->value)->count())
                ->description('Ready, until they expire')),
            // Programme PB-015.
            $this->read('Open support cases', function (Stat $stat): Stat {
                $cases = app(PlatformDirectory::class)->supportCaseCounts();

                return $stat->value($cases['open'])
                    ->description("{$cases['critical']} critical · {$cases['unassigned']} unassigned")
                    ->color($cases['critical'] > 0 ? 'danger' : ($cases['open'] > 0 ? 'warning' : 'success'));
            }),
        ];
    }

    /**
     * One count that cannot be read (a table missing from the database) says so in its own place and is
     * reported to the log; the operator still sees the others.
     *
     * @param  Closure(Stat): Stat  $fill
     */
    private function read(string $label, Closure $fill): Stat
    {
        try {
            return $fill(Stat::make($label, null));
        } catch (Throwable $e) {
            report($e);

            return Stat::make($label, 'Not available')
                ->description('Could not be read. The reason is in the server log.')
                ->color('danger');
        }
    }
}
