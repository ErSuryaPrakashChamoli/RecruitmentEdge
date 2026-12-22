<?php

namespace App\Filament\Resources\JoiningAssetRequests\Tables;

use App\Enums\AssetRequestStatus;
use App\Enums\JoiningStatus;
use App\Filament\Resources\JoiningAssetRequests\Actions\JoinerAssetActions;
use App\Models\CandidateJoining;
use App\Models\JoiningAssetRequest;
use App\Services\Metrics\MetricPeriod;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class JoiningAssetRequestsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with([
                'joining.candidateApplication.candidate',
                'joining.candidateApplication.recruiter',
                'joining.candidateApplication.requisition.designation',
                'joining.candidateApplication.requisition.department',
                'joining.candidateApplication.requisition.location',
                'joining.candidateApplication.requisition.reportingManager',
                'joining.candidateApplication.requisition.hiringManager',
                'joining.reportingManager',
                'separation',
            ]))
            ->columns([
                TextColumn::make('joining.candidateApplication.candidate.full_name')
                    ->label('New joiner')
                    ->html()
                    ->formatStateUsing(fn (JoiningAssetRequest $record) => view('filament.tables.columns.person-name', [
                        'name' => $record->joining->candidateApplication->candidate->full_name,
                        'subtitle' => $record->joining->candidateApplication->requisition?->designation?->name,
                    ]))
                    ->searchable(),
                TextColumn::make('joins_on')
                    ->label('Joins on')
                    ->state(fn (JoiningAssetRequest $record) => $record->joining->status === JoiningStatus::Joined ? $record->joining->actual_doj : $record->joining->expected_doj)
                    ->date()
                    ->description(fn (JoiningAssetRequest $record): ?string => self::joiningNote($record->joining))
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy(
                        CandidateJoining::query()->select('expected_doj')->whereColumn('candidate_joinings.id', 'joining_asset_requests.candidate_joining_id'),
                        $direction,
                    )),
                TextColumn::make('team')
                    ->label('Team')
                    ->state(fn (JoiningAssetRequest $record): ?string => collect([
                        $record->joining->candidateApplication->requisition?->department?->name,
                        $record->joining->candidateApplication->requisition?->location?->name,
                    ])->filter()->implode(', ') ?: null)
                    ->placeholder('—'),
                TextColumn::make('reports_to')
                    ->label('Reports to')
                    ->state(fn (JoiningAssetRequest $record): ?string => $record->joining->managerOnJoining()?->fullName())
                    ->placeholder('—'),
                TextColumn::make('assets')
                    ->label('Assets')
                    ->state(fn (JoiningAssetRequest $record): string => $record->itemSummary())
                    ->wrap(),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (AssetRequestStatus $state): string => $state->label())
                    ->color(fn (AssetRequestStatus $state): string => $state->color())
                    ->description(fn (JoiningAssetRequest $record): ?string => self::leavingNote($record) ?? self::statusNote($record)),
                TextColumn::make('recruiter')
                    ->label('Recruiter')
                    ->state(fn (JoiningAssetRequest $record): ?string => $record->joining->candidateApplication->recruiter?->fullName())
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('requested_at')
                    ->label('Asked on')
                    ->dateTime('j M Y', MetricPeriod::timezone())
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->options(AssetRequestStatus::options()),
                Filter::make('joins_on')
                    ->schema([
                        Select::make('range')
                            ->label('Joins')
                            ->options([
                                'today' => 'Today',
                                'tomorrow' => 'Tomorrow',
                                'next_7_days' => 'In the next 7 days',
                                'this_month' => 'This month',
                            ]),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => self::joiningWithin($query, $data['range'] ?? null)),
            ])
            ->recordActions([
                ViewAction::make()->label('Open'),
                JoinerAssetActions::markReadyAction(),
                JoinerAssetActions::markNotReadyAction(),
            ])
            ->emptyStateHeading('No assets to prepare')
            ->emptyStateDescription('Once an offer is accepted, the recruiter asks for the new joiner\'s assets from the joining. They appear here.')
            ->emptyStateIcon('heroicon-o-computer-desktop');
    }

    public static function statusNote(JoiningAssetRequest $record): ?string
    {
        return match (true) {
            $record->status === AssetRequestStatus::NotReady && $record->go_ahead_at === null => 'Expected by '.$record->ready_expected_on?->format('d M Y'),
            $record->status->isWaiting() && $record->go_ahead_at !== null => 'Allowed to join before they are ready',
            $record->status === AssetRequestStatus::Revoked => $record->revoked_reason !== null ? ucfirst($record->revoked_reason) : null,
            default => null,
        };
    }

    /**
     * "Leaves on 26 Dec 2026" / "Left on 12 Dec 2026": the joiner's separation, when one stands.
     */
    public static function leavingNote(JoiningAssetRequest $record): ?string
    {
        $lastDay = $record->separation?->last_working_day;

        if ($lastDay === null) {
            return null;
        }

        return ($lastDay->toDateString() >= MetricPeriod::now()->toDateString() ? 'Leaves on ' : 'Left on ').$lastDay->format('d M Y');
    }

    private static function joiningNote(CandidateJoining $joining): ?string
    {
        return match ($joining->status) {
            JoiningStatus::Joined => 'Joined',
            JoiningStatus::Confirmed => 'Confirmed',
            JoiningStatus::Expected => null,
            default => $joining->status->label(),
        };
    }

    private static function joiningWithin(Builder $query, ?string $range): Builder
    {
        $today = MetricPeriod::now();

        [$from, $to] = match ($range) {
            'today' => [$today, $today],
            'tomorrow' => [$today->addDay(), $today->addDay()],
            'next_7_days' => [$today, $today->addDays(7)],
            'this_month' => [$today->startOfMonth(), $today->endOfMonth()],
            default => [null, null],
        };

        if ($from === null) {
            return $query;
        }

        return $query->whereHas('joining', fn (Builder $joining) => $joining
            ->whereIn('status', [JoiningStatus::Expected, JoiningStatus::Confirmed])
            ->whereDate('expected_doj', '>=', $from->toDateString())
            ->whereDate('expected_doj', '<=', $to->toDateString()));
    }
}
