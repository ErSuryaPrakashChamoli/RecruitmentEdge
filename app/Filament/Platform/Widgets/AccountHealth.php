<?php

namespace App\Filament\Platform\Widgets;

use App\Enums\PlatformCapability;
use App\Filament\Platform\Concerns\InteractsWithPlatform;
use App\Services\Platform\PlatformDirectory;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Programme PB-010: the business team's next actions — money overdue, trials and terms about to end,
 * renewals, deals waiting for approval, customers who have not started, customers close to a limit.
 * Counts from stored records only (PlatformDirectory::accountHealth); no forecasting.
 */
class AccountHealth extends StatsOverviewWidget
{
    use InteractsWithPlatform;

    protected ?string $heading = 'Accounts';

    public static function canView(): bool
    {
        return self::allows(PlatformCapability::CommercialView);
    }

    protected function getStats(): array
    {
        $health = app(PlatformDirectory::class)->accountHealth();
        $renewals = $health['annual_renewals'] + $health['agreements_ending'];
        $warnings = collect($health['usage_warnings']);

        return [
            Stat::make('Overdue invoices', $health['overdue_invoices'])
                ->description('Open and past their due date')
                ->color($health['overdue_invoices'] > 0 ? 'danger' : 'success'),
            Stat::make('Trials ending', $health['trials_ending'])
                ->description('Within 7 days')
                ->color($health['trials_ending'] > 0 ? 'warning' : 'gray'),
            Stat::make('Renewals coming up', $renewals)
                ->description("{$health['annual_renewals']} annual renewals · {$health['agreements_ending']} agreement terms ending (60 days)")
                ->color($renewals > 0 ? 'warning' : 'gray'),
            Stat::make('Agreements awaiting approval', $health['agreements_pending'])
                ->color($health['agreements_pending'] > 0 ? 'warning' : 'gray'),
            Stat::make('Awaiting owner sign-up', $health['awaiting_owner'])
                ->description('Tenants in use whose owner has not joined')
                ->color($health['awaiting_owner'] > 0 ? 'warning' : 'success'),
            Stat::make('Near a limit', $warnings->count())
                ->description($warnings->isEmpty() ? 'Every tenant below 80 % of its limits' : $warnings->take(3)->map(fn (array $warning): string => "{$warning['slug']}: {$warning['label']} {$warning['used']}/{$warning['limit']}")->implode(' · '))
                ->color($warnings->isEmpty() ? 'success' : 'warning'),
        ];
    }
}
