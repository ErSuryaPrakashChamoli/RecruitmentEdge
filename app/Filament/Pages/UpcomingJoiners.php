<?php

namespace App\Filament\Pages;

use App\Enums\AssetRequestStatus;
use App\Enums\JoiningStatus;
use App\Filament\Support\JoinerColumns;
use App\Models\CandidateJoining;
use App\Services\JoiningAssetService;
use App\Services\Metrics\MetricPeriod;
use BackedEnum;
use Carbon\CarbonImmutable;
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
 * For the asset team (owner's request, 2026-12-23): everybody who accepted an offer and is still to join, whether or not
 * the recruiter has asked for their assets yet: when they join, in which HumIQ team (the owner's "cluster") and
 * department, under which manager, and where their assets stand. Read-only; a row opens the asset request when there is
 * one. Never the pay or the candidate's contact details.
 */
class UpcomingJoiners extends Page implements HasTable
{
    use HasTabs;
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static string|UnitEnum|null $navigationGroup = 'Offer, Joining & Handover';

    protected static ?int $navigationSort = 26;

    protected static ?string $navigationLabel = 'Upcoming Joiners';

    protected static ?string $title = 'Upcoming Joiners';

    protected static ?string $slug = 'upcoming-joiners';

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
        return 'Everyone who accepted an offer and is still to join: when, in which team, under whom, and whether their assets were asked for.';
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
        $nextWeek = fn (Builder $query): Builder => $query
            ->whereDate('expected_doj', '>=', MetricPeriod::now()->toDateString())
            ->whereDate('expected_doj', '<=', MetricPeriod::now()->addDays(7)->toDateString());
        $notAsked = fn (Builder $query): Builder => $query->whereDoesntHave('assetRequest', fn (Builder $request): Builder => $request->where('status', '!=', AssetRequestStatus::Revoked->value));

        return [
            'all' => Tab::make('All upcoming')->badge(self::joinings()->count() ?: null),
            'next_7_days' => Tab::make('Next 7 days')->badge($nextWeek(self::joinings())->count() ?: null)->badgeColor('info')->modifyQueryUsing($nextWeek),
            'not_asked' => Tab::make('Assets not asked')->badge($notAsked(self::joinings())->count() ?: null)->badgeColor('warning')->modifyQueryUsing($notAsked),
        ];
    }

    public function table(Table $table): Table
    {
        $joining = fn (CandidateJoining $record): CandidateJoining => $record;

        return $table
            ->query(fn (): Builder => self::joinings()->with(JoinerColumns::RELATIONS))
            ->modifyQueryUsing($this->modifyQueryWithActiveTab(...))
            ->columns([
                JoinerColumns::person($joining),
                TextColumn::make('expected_doj')
                    ->label('Joins on')
                    ->date()
                    ->description(fn (CandidateJoining $record): ?string => self::whenNote($record))
                    ->sortable(),
                JoinerColumns::team($joining),
                JoinerColumns::department($joining),
                JoinerColumns::reportsTo($joining),
                JoinerColumns::assetStatus($joining),
                TextColumn::make('recruiter')
                    ->label('Recruiter')
                    ->state(fn (CandidateJoining $record): ?string => $record->candidateApplication?->recruiter?->fullName())
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('shift')
                    ->label('Shift')
                    ->state(fn (CandidateJoining $record): ?string => $record->workingShift()?->name)
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('employee_category')
                    ->label('Employee category')
                    ->state(fn (CandidateJoining $record): ?string => $record->humiqChoiceName('employee_category'))
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([JoinerColumns::departmentFilter()])
            ->recordUrl(fn (CandidateJoining $record): ?string => JoinerColumns::requestUrl($record))
            ->emptyStateHeading('Nobody is due to join')
            ->emptyStateDescription('People appear here once they accept an offer, until their first day.')
            ->emptyStateIcon('heroicon-o-calendar-days');
    }

    /**
     * "Today", "In 3 days", "Date passed": how soon, and "Confirmed" once the candidate confirmed the date.
     */
    private static function whenNote(CandidateJoining $joining): ?string
    {
        if ($joining->expected_doj === null) {
            return null;
        }

        $days = (int) CarbonImmutable::parse(MetricPeriod::now()->toDateString())->diffInDays(CarbonImmutable::parse($joining->expected_doj->toDateString()), false);
        $when = match (true) {
            $days < 0 => 'Date passed',
            $days === 0 => 'Today',
            $days === 1 => 'Tomorrow',
            default => "In {$days} days",
        };

        return $joining->status === JoiningStatus::Confirmed ? "{$when} · Confirmed" : $when;
    }

    /**
     * @return Builder<CandidateJoining>
     */
    private static function joinings(): Builder
    {
        return CandidateJoining::query()->whereIn('candidate_joinings.status', [JoiningStatus::Expected, JoiningStatus::Confirmed]);
    }
}
