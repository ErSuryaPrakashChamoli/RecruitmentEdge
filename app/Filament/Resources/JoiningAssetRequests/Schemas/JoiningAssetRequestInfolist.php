<?php

namespace App\Filament\Resources\JoiningAssetRequests\Schemas;

use App\Enums\AssetRequestStatus;
use App\Enums\HireSeparationStatus;
use App\Enums\JoiningStatus;
use App\Filament\Resources\JoiningAssetRequests\Tables\JoiningAssetRequestsTable;
use App\Filament\Support\JoinerColumns;
use App\Models\JoiningAssetRequest;
use App\Services\Metrics\MetricPeriod;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/**
 * What the asset team reads about one new joiner: who (with the photo of their information form), when, which department,
 * HumIQ team and manager, their employee ID and official email, what was asked for and given, and what became of it;
 * once the person leaves, the separation's state, reason and last working day. Nothing about pay, contact details, other
 * documents or the remarks of a separation.
 */
class JoiningAssetRequestInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make('Leaving')
                ->description('Collect what was given by the last working day.')
                ->visible(fn (JoiningAssetRequest $record): bool => $record->separation !== null)
                ->columns(['default' => 2, 'lg' => 4])
                ->schema([
                    TextEntry::make('separation.status')->label('Separation')->badge()
                        ->formatStateUsing(fn (HireSeparationStatus $state): string => $state->label())
                        ->color(fn (HireSeparationStatus $state): string => $state->color()),
                    TextEntry::make('separation_reason')->label('Reason')
                        ->state(fn (JoiningAssetRequest $record): ?string => $record->separation?->kindLabel()),
                    TextEntry::make('separation.last_working_day')->label('Last working day')->date(),
                    TextEntry::make('separation.days_served')->label('Days after joining'),
                ]),
            Section::make('New joiner')->columns(['default' => 2, 'lg' => 4])->schema([
                TextEntry::make('photo')->hiddenLabel()
                    ->visible(fn (JoiningAssetRequest $record): bool => JoinerColumns::photoUrl($record->joining) !== null)
                    ->html()
                    ->state(fn (JoiningAssetRequest $record): string => '<img src="'.e((string) JoinerColumns::photoUrl($record->joining)).'" alt="Photo" style="width: 6rem; height: 6rem; border-radius: 0.5rem; object-fit: cover">'),
                TextEntry::make('joining.candidateApplication.candidate.full_name')->label('Name'),
                TextEntry::make('position')->label('Position')
                    ->state(fn (JoiningAssetRequest $record): ?string => $record->joining->candidateApplication->requisition?->designation?->name)
                    ->placeholder('—'),
                TextEntry::make('employee_code')->label('Employee ID')
                    ->state(fn (JoiningAssetRequest $record): ?string => $record->joining->employeeCode())
                    ->placeholder('Not given yet'),
                TextEntry::make('official_email')->label('Official email')->placeholder('—')->copyable(),
                TextEntry::make('department')->label('Department')
                    ->state(fn (JoiningAssetRequest $record): ?string => collect([
                        $record->joining->candidateApplication->requisition?->department?->name,
                        $record->joining->candidateApplication->requisition?->location?->name,
                    ])->filter()->implode(', ') ?: null)
                    ->placeholder('—'),
                TextEntry::make('humiq_team')->label('Team')
                    ->state(fn (JoiningAssetRequest $record): ?string => $record->joining->humiqChoiceName('team'))
                    ->placeholder('—'),
                TextEntry::make('reports_to')->label('Reports to')
                    ->state(fn (JoiningAssetRequest $record): ?string => $record->joining->managerOnJoining()?->fullName())
                    ->placeholder('—'),
                TextEntry::make('joins_on')
                    ->label(fn (JoiningAssetRequest $record): string => $record->joining->status === JoiningStatus::Joined ? 'Joined on' : 'Joins on')
                    ->state(fn (JoiningAssetRequest $record) => $record->joining->status === JoiningStatus::Joined ? $record->joining->actual_doj : $record->joining->expected_doj)
                    ->date(),
                TextEntry::make('joining.status')->label('Joining')
                    ->badge()
                    ->formatStateUsing(fn (JoiningStatus $state): string => $state->label())
                    ->color(fn (JoiningStatus $state): string => $state->color()),
                TextEntry::make('shift')->label('Shift')
                    ->state(fn (JoiningAssetRequest $record): ?string => $record->joining->workingShift()?->name)
                    ->placeholder('—'),
                TextEntry::make('recruiter')->label('Recruiter')
                    ->state(fn (JoiningAssetRequest $record): ?string => $record->joining->candidateApplication->recruiter?->fullName())
                    ->placeholder('—'),
            ]),
            Grid::make(['default' => 1, 'lg' => 2])->schema([
                Section::make('Assets asked for')->schema([
                    TextEntry::make('item_lines')->hiddenLabel()->listWithLineBreaks()->bulleted()
                        ->state(fn (JoiningAssetRequest $record): array => $record->itemLines()),
                    TextEntry::make('notes')->label('Notes from the recruiter')->placeholder('None'),
                    TextEntry::make('asked')->label('Asked by')
                        ->state(fn (JoiningAssetRequest $record): string => ($record->requestedBy?->name ?? '—').', '.$record->requested_at?->timezone(MetricPeriod::timezone())->format('j M Y, g:i a')),
                ]),
                Section::make('Where it stands')->schema([
                    TextEntry::make('status')->badge()
                        ->formatStateUsing(fn (AssetRequestStatus $state): string => $state->label())
                        ->color(fn (AssetRequestStatus $state): string => $state->color())
                        ->helperText(fn (JoiningAssetRequest $record): ?string => JoiningAssetRequestsTable::statusNote($record)),
                    TextEntry::make('not_ready_reason')->label('Why not ready')
                        ->visible(fn (JoiningAssetRequest $record): bool => $record->status === AssetRequestStatus::NotReady),
                    TextEntry::make('ready_expected_on')->label('Ready by')->date()
                        ->visible(fn (JoiningAssetRequest $record): bool => $record->status === AssetRequestStatus::NotReady),
                    TextEntry::make('answer_note')->label('Note from the asset team')
                        ->visible(fn (JoiningAssetRequest $record): bool => $record->status === AssetRequestStatus::Ready && $record->answer_note !== null),
                    TextEntry::make('answered')->label('Answered by')
                        ->visible(fn (JoiningAssetRequest $record): bool => $record->answered_at !== null)
                        ->state(fn (JoiningAssetRequest $record): string => ($record->answeredBy?->name ?? '—').', '.$record->answered_at?->timezone(MetricPeriod::timezone())->format('j M Y, g:i a')),
                    TextEntry::make('go_ahead_reason')->label('Allowed to join before the assets are ready')
                        ->visible(fn (JoiningAssetRequest $record): bool => $record->go_ahead_at !== null)
                        ->helperText(fn (JoiningAssetRequest $record): string => 'By '.($record->goAheadBy?->name ?? '—').', '.$record->go_ahead_at?->timezone(MetricPeriod::timezone())->format('j M Y')),
                    TextEntry::make('revoked_at')->label('Revoked')
                        ->visible(fn (JoiningAssetRequest $record): bool => $record->status === AssetRequestStatus::Revoked)
                        ->dateTime('j M Y, g:i a', MetricPeriod::timezone())
                        ->helperText(fn (JoiningAssetRequest $record): string => ($record->revoked_reason !== null ? ucfirst($record->revoked_reason).'. ' : '').'Take back anything already given.'),
                ]),
            ]),
        ]);
    }
}
