<?php

namespace App\Filament\Pages;

use App\Enums\AssetRequestStatus;
use App\Enums\JoiningStatus;
use App\Filament\Support\JoinerColumns;
use App\Models\CandidateJoining;
use App\Models\JoiningAssetRequest;
use App\Services\JoiningAssetService;
use App\Services\Metrics\MetricPeriod;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Resources\Concerns\HasTabs;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * For the asset team (owner's request, 2026-12-23): the people RMS hired who have joined, with the assets handed over
 * to them through Joiner Assets (tag or serial number, kind), their employee ID, official email, department, HumIQ team,
 * manager and, once they leave, their exit date and why. "Leaving" and "Left" list every separated hire, assets
 * recorded or not, so that nothing stays out. Read-only; a row opens the asset request when there is one. People hired
 * before RMS, and assets given outside it, are in HumIQ's asset register.
 */
class EmployeeAssets extends Page implements HasTable
{
    use HasTabs;
    use InteractsWithTable;

    public const string LEAVING = 'leaving';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedIdentification;

    protected static string|UnitEnum|null $navigationGroup = 'Offer, Joining & Handover';

    protected static ?int $navigationSort = 27;

    protected static ?string $navigationLabel = 'Employee Assets';

    protected static ?string $title = 'Employee Assets';

    protected static ?string $slug = 'employee-assets';

    #[Url(as: 'tab')]
    public ?string $activeTab = null;

    public static function canAccess(): bool
    {
        return (bool) Filament::auth()->user()?->can(JoiningAssetService::PERMISSION);
    }

    public function mount(): void
    {
        $this->loadDefaultActiveTab();
    }

    public function getSubheading(): string
    {
        return 'The people hired through RMS who have joined, what they were given, and when those leaving go: collect their assets by the exit date.';
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([$this->getTabsContentComponent(), EmbeddedTable::make()]);
    }

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $today = MetricPeriod::now()->toDateString();
        $withAssets = fn (Builder $query): Builder => $query->whereHas('assetRequest', fn (Builder $request): Builder => $request->where('status', '!=', AssetRequestStatus::Revoked->value));
        $leaving = fn (Builder $query): Builder => $query->whereHas('separation', fn (Builder $separation): Builder => $separation->whereDate('last_working_day', '>=', $today));
        $left = fn (Builder $query): Builder => $query->whereHas('separation', fn (Builder $separation): Builder => $separation->whereDate('last_working_day', '<', $today));

        return [
            'with_assets' => Tab::make('With assets')->badge($withAssets(self::joined())->count() ?: null)->modifyQueryUsing($withAssets),
            self::LEAVING => Tab::make('Leaving')->badge($leaving(self::joined())->count() ?: null)->badgeColor('danger')->modifyQueryUsing($leaving),
            'left' => Tab::make('Left')->modifyQueryUsing($left),
            'all' => Tab::make('All joined'),
        ];
    }

    public function table(Table $table): Table
    {
        $joining = fn (CandidateJoining $record): CandidateJoining => $record;

        return $table
            ->query(fn (): Builder => self::joined()->with(JoinerColumns::RELATIONS))
            ->modifyQueryUsing($this->modifyQueryWithActiveTab(...))
            ->columns([
                JoinerColumns::person($joining),
                JoinerColumns::employeeCode($joining),
                TextColumn::make('assetRequest.official_email')
                    ->label('Official email')
                    ->placeholder('—')
                    ->copyable()
                    ->searchable(),
                TextColumn::make('assets_given')
                    ->label('Assets given')
                    ->state(fn (CandidateJoining $record): array => self::request($record)?->itemLines() ?? [])
                    ->listWithLineBreaks()
                    ->bulleted()
                    ->description(fn (CandidateJoining $record): ?string => self::request($record) !== null && self::request($record)->status !== AssetRequestStatus::Ready
                        ? self::request($record)->status->label()
                        : null)
                    ->placeholder('None recorded in RMS')
                    ->wrap(),
                TextColumn::make('asset_category')
                    ->label('Category')
                    ->state(fn (CandidateJoining $record): array => self::request($record)?->assetCategories() ?? [])
                    ->badge()
                    ->color('gray')
                    ->placeholder('—'),
                JoinerColumns::department($joining),
                JoinerColumns::team($joining),
                JoinerColumns::reportsTo($joining),
                TextColumn::make('actual_doj')->label('Joined on')->date()->sortable(),
                JoinerColumns::exit($joining),
                TextColumn::make('employee_category')
                    ->label('Employee category')
                    ->state(fn (CandidateJoining $record): ?string => $record->humiqChoiceName('employee_category'))
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('recruiter')
                    ->label('Recruiter')
                    ->state(fn (CandidateJoining $record): ?string => $record->candidateApplication?->recruiter?->fullName())
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([JoinerColumns::departmentFilter()])
            ->recordUrl(fn (CandidateJoining $record): ?string => JoinerColumns::requestUrl($record))
            ->emptyStateHeading('Nobody here')
            ->emptyStateDescription('People appear here once they join, with the assets handed over to them in Joiner Assets.')
            ->emptyStateIcon('heroicon-o-identification');
    }

    /**
     * The asset request that stands for the person, if somebody asked for their assets.
     */
    private static function request(CandidateJoining $joining): ?JoiningAssetRequest
    {
        $request = $joining->assetRequest;

        return $request !== null && $request->status !== AssetRequestStatus::Revoked ? $request : null;
    }

    /**
     * @return Builder<CandidateJoining>
     */
    private static function joined(): Builder
    {
        return CandidateJoining::query()->where('candidate_joinings.status', JoiningStatus::Joined);
    }
}
