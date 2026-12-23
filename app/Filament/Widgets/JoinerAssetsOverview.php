<?php

namespace App\Filament\Widgets;

use App\Enums\AssetRequestStatus;
use App\Enums\JoiningStatus;
use App\Filament\Resources\JoiningAssetRequests\JoiningAssetRequestResource;
use App\Filament\Widgets\Concerns\AuthorizesWidget;
use App\Models\JoiningAssetRequest;
use App\Models\User;
use App\Services\JoiningAssetService;
use App\Services\Metrics\MetricPeriod;
use App\Services\Notices\StaffAudience;
use Filament\Facades\Filament;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Eloquent\Builder;

/**
 * The asset team's numbers (owner's request, 2026-12-22): how many new joiners still need their assets, who joins in
 * the coming week, what is late, who will not join and who is leaving. On the dashboard and above the Joiner Assets list.
 */
class JoinerAssetsOverview extends StatsOverviewWidget
{
    use AuthorizesWidget;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected static function requiredPermission(): string
    {
        return JoiningAssetService::PERMISSION;
    }

    /**
     * Whether the dashboard opens with it: for the asset team, not for the CHRO, who holds the permission only as part
     * of every permission (the same people AssetNotices tells).
     */
    public static function isForAssetTeam(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && StaffAudience::preparesAssets($user);
    }

    protected function getStats(): array
    {
        $today = MetricPeriod::now()->toDateString();
        $url = JoiningAssetRequestResource::getUrl('index');

        $toPrepare = $this->requests()->whereIn('status', AssetRequestStatus::waitingValues())->count();
        $comingWeek = $this->requests()->where('status', '!=', AssetRequestStatus::Revoked->value)
            ->whereHas('joining', fn (Builder $joining) => $joining->whereIn('status', [JoiningStatus::Expected, JoiningStatus::Confirmed])
                ->whereDate('expected_doj', '>=', $today)
                ->whereDate('expected_doj', '<=', MetricPeriod::now()->addDays(7)->toDateString()))
            ->count();
        $notReady = $this->requests()->where('status', AssetRequestStatus::NotReady->value)->count();
        $notJoining = $this->requests()->where('status', AssetRequestStatus::Revoked->value)->where('revoked_at', '>=', now()->subDays(30))->count();
        $leaving = $this->requests()->where('status', '!=', AssetRequestStatus::Revoked->value)
            ->whereHas('separation', fn (Builder $separation) => $separation->whereDate('last_working_day', '>=', MetricPeriod::now()->subDays(30)->toDateString()))
            ->count();

        return [
            Stat::make('Assets to prepare', $toPrepare)->description('New joiners still waiting')->color($toPrepare > 0 ? 'warning' : 'success')->url($url),
            Stat::make('Joining in the next 7 days', $comingWeek)->description('Assets asked for')->color('info')->url($url),
            Stat::make('Not ready yet', $notReady)->description('With a date given')->color($notReady > 0 ? 'warning' : 'gray')->url($url),
            Stat::make('Not joining', $notJoining)->description('Last 30 days: take assets back')->color($notJoining > 0 ? 'danger' : 'gray')->url($url),
            Stat::make('Leaving', $leaving)->description('Last working day from 30 days ago on: collect assets')->color($leaving > 0 ? 'danger' : 'gray')
                ->url(JoiningAssetRequestResource::getUrl('index', ['tab' => 'leaving'])),
        ];
    }

    /**
     * @return Builder<JoiningAssetRequest>
     */
    private function requests(): Builder
    {
        /** @var User $user */
        $user = Filament::auth()->user();

        return JoiningAssetRequest::query()->visibleTo($user);
    }
}
