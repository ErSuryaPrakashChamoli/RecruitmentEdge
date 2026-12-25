<?php

namespace App\Filament\Resources\CandidateApplications\RelationManagers;

use App\Enums\InterviewMode;
use App\Enums\InterviewResult;
use App\Enums\InterviewRoundNumber;
use App\Filament\Resources\CandidateApplications\Actions\ApplicationActions;
use App\Filament\Resources\InformationSheets\Concerns\SharesInformationForm;
use App\Models\Interview;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Summary of the application's interview rounds on its 360 view, with a Schedule Interview header
 * action routed through InterviewService::schedule() — the per-interview workflow actions
 * (confirm/reschedule/complete/...) stay on the Interviews resource and the Interview Calendar.
 */
class InterviewsRelationManager extends RelationManager
{
    use SharesInformationForm;

    protected static string $relationship = 'interviews';

    protected static ?string $title = 'Interviews';

    /**
     * Every round of the candidate: for those who manage interviews, not for somebody who only holds one of them.
     */
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return (bool) auth()->user()?->can('interviews.manage');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('round_number')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['feedback', 'candidateApplication']))
            ->columns([
                TextColumn::make('round_number')
                    ->label('Round')
                    ->formatStateUsing(fn (int $state): string => InterviewRoundNumber::tryFrom($state)?->label() ?? (string) $state),
                TextColumn::make('interviewer.first_name')
                    ->label('Interviewer')
                    ->formatStateUsing(fn (Interview $record) => $record->interviewer?->fullName() ?? '—'),
                TextColumn::make('scheduled_at')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('mode')
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn (InterviewMode $state) => $state->label()),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (Interview $record): string => $record->statusLabel())
                    ->color(fn (Interview $record): string => $record->statusColor()),
                TextColumn::make('result')
                    ->badge()
                    ->formatStateUsing(fn (?InterviewResult $state) => $state?->label() ?? '—')
                    ->color(fn (?InterviewResult $state) => $state?->color() ?? 'gray'),
            ])
            ->headerActions([
                $this->scheduleInterviewAction(),
            ])
            ->recordActions([])
            ->toolbarActions([]);
    }

    protected function scheduleInterviewAction(): Action
    {
        return ApplicationActions::scheduleInterview()->record($this->getOwnerRecord())->color('primary');
    }
}
