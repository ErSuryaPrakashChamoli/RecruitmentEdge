<?php

namespace App\Filament\Resources\JoiningAssetRequests;

use App\Enums\AssetRequestStatus;
use App\Filament\Resources\JoiningAssetRequests\Pages\ListJoiningAssetRequests;
use App\Filament\Resources\JoiningAssetRequests\Pages\ViewJoiningAssetRequest;
use App\Filament\Resources\JoiningAssetRequests\Schemas\JoiningAssetRequestInfolist;
use App\Filament\Resources\JoiningAssetRequests\Tables\JoiningAssetRequestsTable;
use App\Models\JoiningAssetRequest;
use App\Models\User;
use App\Services\JoiningAssetService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * New joiners' assets (owner's request, 2026-12-22): the asset team sees who joins, when, in which team and under whom,
 * what was asked for and given, and says whether the assets are ready; recruiters follow the answers for their joinings.
 * Read-only apart from that answer: requests are raised from the joining (JoinerAssetActions). Never the pay, the
 * candidate's contact details or documents. Seen by those it concerns only (JoiningAssetRequest::visibleTo).
 */
class JoiningAssetRequestResource extends Resource
{
    protected static ?string $model = JoiningAssetRequest::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedComputerDesktop;

    protected static string|UnitEnum|null $navigationGroup = 'Offer, Joining & Handover';

    protected static ?int $navigationSort = 25;

    protected static ?string $navigationLabel = 'Joiner Assets';

    protected static ?string $modelLabel = 'asset request';

    protected static bool $isGloballySearchable = false;

    public static function infolist(Schema $schema): Schema
    {
        return JoiningAssetRequestInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return JoiningAssetRequestsTable::configure($table);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->visibleTo(self::user());
    }

    /**
     * For the asset team: the joiners whose assets are still to be made ready.
     */
    public static function getNavigationBadge(): ?string
    {
        if (! self::user()->can(JoiningAssetService::PERMISSION)) {
            return null;
        }

        $waiting = self::getEloquentQuery()->whereIn('status', AssetRequestStatus::waitingValues())->count();

        return $waiting > 0 ? (string) $waiting : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'New joiners whose assets are not ready yet';
    }

    public static function getRecordTitle(?Model $record): ?string
    {
        return $record instanceof JoiningAssetRequest ? 'Assets for '.($record->joining?->candidateApplication?->candidate?->full_name ?? 'a new joiner') : null;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListJoiningAssetRequests::route('/'),
            'view' => ViewJoiningAssetRequest::route('/{record}'),
        ];
    }

    private static function user(): User
    {
        /** @var User $user */
        $user = Filament::auth()->user();

        return $user;
    }
}
