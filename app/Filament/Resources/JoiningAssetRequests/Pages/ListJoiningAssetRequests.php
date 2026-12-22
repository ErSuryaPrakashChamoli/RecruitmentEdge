<?php

namespace App\Filament\Resources\JoiningAssetRequests\Pages;

use App\Enums\AssetRequestStatus;
use App\Enums\JoiningStatus;
use App\Filament\Resources\JoiningAssetRequests\JoiningAssetRequestResource;
use App\Filament\Widgets\JoinerAssetsOverview;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListJoiningAssetRequests extends ListRecords
{
    protected static string $resource = JoiningAssetRequestResource::class;

    public const string TO_PREPARE = 'to_prepare';

    protected function getHeaderWidgets(): array
    {
        return [JoinerAssetsOverview::class];
    }

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $toPrepare = fn (Builder $query): Builder => $query->whereIn('joining_asset_requests.status', AssetRequestStatus::waitingValues());

        return [
            self::TO_PREPARE => Tab::make('To prepare')
                ->badge($toPrepare(JoiningAssetRequestResource::getEloquentQuery())->count() ?: null)
                ->badgeColor('warning')
                ->modifyQueryUsing($toPrepare),
            'ready' => Tab::make('Ready')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('joining_asset_requests.status', AssetRequestStatus::Ready)
                    ->whereHas('joining', fn (Builder $joining) => $joining->whereIn('status', [JoiningStatus::Expected, JoiningStatus::Confirmed]))),
            'joined' => Tab::make('Joined')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('joining_asset_requests.status', '!=', AssetRequestStatus::Revoked)
                    ->whereHas('joining', fn (Builder $joining) => $joining->where('status', JoiningStatus::Joined))),
            'leaving' => Tab::make('Leaving')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('joining_asset_requests.status', '!=', AssetRequestStatus::Revoked)
                    ->whereHas('separation')),
            'not_joining' => Tab::make('Not joining')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('joining_asset_requests.status', AssetRequestStatus::Revoked)),
            'all' => Tab::make('All'),
        ];
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return self::TO_PREPARE;
    }
}
