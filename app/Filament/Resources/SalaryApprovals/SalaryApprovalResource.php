<?php

namespace App\Filament\Resources\SalaryApprovals;

use App\Filament\Resources\SalaryApprovals\Pages\ListSalaryApprovals;
use App\Filament\Resources\SalaryApprovals\Pages\ViewSalaryApproval;
use App\Filament\Resources\SalaryApprovals\Schemas\SalaryApprovalInfolist;
use App\Filament\Resources\SalaryApprovals\Tables\SalaryApprovalsTable;
use App\Models\SalaryApproval;
use App\Models\User;
use App\Services\SalaryApprovals\SalaryApprovals;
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
 * The salaries sent for approval: an approver opens one, reads all of it and decides; whoever sent it follows it. Nothing
 * is typed in here but the decision (SalaryApprovalService). Seen by those it concerns only (SalaryApprovals::visibleTo).
 */
class SalaryApprovalResource extends Resource
{
    protected static ?string $model = SalaryApproval::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCheckBadge;

    protected static string|UnitEnum|null $navigationGroup = 'Offer, Joining & Handover';

    protected static ?int $navigationSort = 5;

    protected static ?string $navigationLabel = 'Salary Approvals';

    protected static ?string $modelLabel = 'salary approval';

    /** The candidate and the offer are what people search for. */
    protected static bool $isGloballySearchable = false;

    public static function infolist(Schema $schema): Schema
    {
        return SalaryApprovalInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return SalaryApprovalsTable::configure($table);
    }

    public static function getEloquentQuery(): Builder
    {
        return app(SalaryApprovals::class)->visibleTo(parent::getEloquentQuery(), self::user());
    }

    /**
     * The salaries that wait for this person's decision.
     */
    public static function getNavigationBadge(): ?string
    {
        $waiting = count(app(SalaryApprovals::class)->waitingFor(self::user()));

        return $waiting > 0 ? (string) $waiting : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Salaries waiting for your approval';
    }

    public static function getRecordTitle(?Model $record): ?string
    {
        return $record instanceof SalaryApproval ? 'Salary of '.$record->offer->candidateApplication->candidate->full_name : null;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSalaryApprovals::route('/'),
            'view' => ViewSalaryApproval::route('/{record}'),
        ];
    }

    private static function user(): User
    {
        /** @var User $user */
        $user = Filament::auth()->user();

        return $user;
    }
}
