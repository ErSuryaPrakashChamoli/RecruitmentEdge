<?php

namespace App\Filament\Resources\InformationSheets\Tables;

use App\Enums\InformationSheetStatus;
use App\Filament\Resources\InformationSheets\Actions\InformationSheetActions;
use App\Models\CandidateInformationSheet;
use App\Services\Metrics\MetricPeriod;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class InformationSheetsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['recruiter', 'requisition.designation', 'candidate', 'matchedCandidate']))
            ->defaultSort(fn (Builder $query): Builder => $query->orderByRaw('coalesce(submitted_at, sent_at) desc')->orderByDesc('id'))
            ->columns([
                TextColumn::make('full_name')
                    ->label('Name')
                    ->description(fn (CandidateInformationSheet $record): ?string => $record->mobile ?? $record->email)
                    ->searchable(['full_name', 'mobile', 'email'])
                    ->sortable(),
                TextColumn::make('requisition.code')
                    ->label('Position')
                    ->state(fn (CandidateInformationSheet $record): ?string => $record->requisition?->designation?->name ?? $record->requisition?->code)
                    ->placeholder('—'),
                TextColumn::make('recruiter.first_name')
                    ->label('Recruiter')
                    ->formatStateUsing(fn (CandidateInformationSheet $record): ?string => $record->recruiter?->fullName())
                    ->searchable(['first_name', 'last_name']),
                TextColumn::make('status')
                    ->badge()
                    ->state(fn (CandidateInformationSheet $record): string => $record->status()->label())
                    ->color(fn (CandidateInformationSheet $record): string => $record->status()->color())
                    ->description(fn (CandidateInformationSheet $record): ?string => $record->isOpen() && $record->status() !== InformationSheetStatus::Expired ? InformationSheetActions::linkState($record) : null),
                TextColumn::make('sent_at')
                    ->label('Sent')
                    ->dateTime('j M Y, g:i a', MetricPeriod::timezone())
                    ->placeholder('Own link')
                    ->sortable(),
                TextColumn::make('submitted_at')
                    ->label('Received')
                    ->dateTime('j M Y, g:i a', MetricPeriod::timezone())
                    ->placeholder('—')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(InformationSheetStatus::options())
                    ->query(fn (Builder $query, array $data): Builder => ($status = InformationSheetStatus::tryFrom((string) ($data['value'] ?? ''))) === null ? $query : $query->withStatus($status)),
                Filter::make('mine')
                    ->label('My candidates only')
                    ->query(fn (Builder $query): Builder => $query->where('recruiter_id', auth()->user()?->employee_id)),
            ])
            ->recordActions(InformationSheetActions::forRecord())
            ->emptyStateHeading('No information forms yet')
            ->emptyStateDescription('Send the form to a candidate, or share your own form link. What they fill in appears here.')
            ->emptyStateIcon('heroicon-o-clipboard-document-list');
    }
}
