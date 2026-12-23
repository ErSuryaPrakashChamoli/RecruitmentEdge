<?php

namespace App\Filament\Widgets;

use App\Enums\AssetRequestStatus;
use App\Enums\JoiningStatus;
use App\Filament\Pages\EmployeeAssets;
use App\Filament\Pages\UpcomingJoiners;
use App\Filament\Resources\JoiningAssetRequests\JoiningAssetRequestResource;
use App\Filament\Widgets\Concerns\AuthorizesWidget;
use App\Models\CandidateJoining;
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
 * the coming week (and of those, whose assets nobody asked for), what is late, who will not join and who is leaving, of
 * every hire, assets recorded or not. On the dashboard and above the Joiner Assets list.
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
        $comingWeek = CandidateJoining::query()->whereIn('status', [JoiningStatus::Expected, JoiningStatus::Confirmed])
            ->whereDate('expected_doj', '>=', $today)
            ->whereDate('expected_doj', '<=', MetricPeriod::now()->addDays(7)->toDateString());
        $joiningSoon = (clone $comingWeek)->count();
        $notAsked = $comingWeek->whereDoesntHave('assetRequest', fn (Builder $request) => $request->where('status', '!=', AssetRequestStatus::Revoked->value))->count();
        $notReady = $this->requests()->where('status', AssetRequestStatus::NotReady->value)->count();
        $notJoining = $this->requests()->where('status', AssetRequestStatus::Revoked->value)->where('revoked_at', '>=', now()->subDays(30))->count();
        $leaving = CandidateJoining::query()->where('status', JoiningStatus::Joined)
            ->whereHas('separation', fn (Builder $separation) => $separation->whereDate('last_working_day', '>=', $today))
            ->count();

        return [
            Stat::make('Assets to prepare', $toPrepare)->description('New joiners still waiting')->color($toPrepare > 0 ? 'warning' : 'success')->url($url),
            Stat::make('Joining in the next 7 days', $joiningSoon)
                ->description(match (true) {
                    $notAsked > 0 => "{$notAsked} with no assets asked for yet",
                    $joiningSoon > 0 => 'Assets asked for every one',
                    default => 'Nobody in the coming week',
                })
                ->color($notAsked > 0 ? 'warning' : 'info')
                ->url(UpcomingJoiners::getUrl(['tab' => 'next_7_days'])),
            Stat::make('Not ready yet', $notReady)->description('With a date given')->color($notReady > 0 ? 'warning' : 'gray')->url($url),
            Stat::make('Not joining', $notJoining)->description('Last 30 days: take assets back')->color($notJoining > 0 ? 'danger' : 'gray')->url($url),
            Stat::make('Leaving', $leaving)->description('Collect their assets by the exit date')->color($leaving > 0 ? 'danger' : 'gray')
                ->url(EmployeeAssets::getUrl(['tab' => EmployeeAssets::LEAVING])),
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
