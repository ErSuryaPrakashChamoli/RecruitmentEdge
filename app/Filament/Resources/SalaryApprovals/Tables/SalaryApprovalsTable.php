<?php

namespace App\Filament\Resources\SalaryApprovals\Tables;

use App\Enums\SalaryApprovalStatus;
use App\Models\SalaryApproval;
use App\Services\Metrics\MetricPeriod;
use App\Services\SalaryApprovals\SalaryApprovals;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class SalaryApprovalsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['steps', 'requester', 'revision', 'offer.designation', 'offer.candidateApplication.candidate', 'offer.candidateApplication.requisition']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('offer.candidateApplication.candidate.full_name')
                    ->label('Candidate')
                    ->html()
                    ->formatStateUsing(fn (SalaryApproval $record) => view('filament.tables.columns.person-name', [
                        'name' => $record->offer->candidateApplication->candidate->full_name,
                        'subtitle' => $record->offer->designation?->name,
                    ]))
                    ->searchable(),
                TextColumn::make('offer.offer_code')
                    ->label('Offer')
                    ->description(fn (SalaryApproval $record): ?string => $record->revision !== null ? "Revision #{$record->revision->revision}" : null)
                    ->searchable(),
                // Whoever reads a request reads its salary: that is what it is about.
                TextColumn::make('ctc')
                    ->label('CTC per year')
                    ->state(fn (SalaryApproval $record): float => $record->current()->ctc)
                    ->money(),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (SalaryApprovalStatus $state): string => $state->label())
                    ->color(fn (SalaryApprovalStatus $state): string => $state->color())
                    ->description(fn (SalaryApproval $record): ?string => $record->status === SalaryApprovalStatus::Pending ? str(SalaryApprovals::whereItWaits($record))->after('waiting for approval at ')->ucfirst()->toString() : null),
                TextColumn::make('requester.name')
                    ->label('Sent by')
                    ->placeholder('—'),
                TextColumn::make('created_at')
                    ->label('Sent')
                    ->dateTime('j M Y, g:i a', MetricPeriod::timezone())
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(collect(SalaryApprovalStatus::cases())->mapWithKeys(fn (SalaryApprovalStatus $status): array => [$status->value => $status->label()])->all()),
            ])
            ->recordActions([ViewAction::make()->label('Open')])
            ->emptyStateHeading('No salaries here')
            ->emptyStateDescription('A recruiter sends a salary for approval from the offer. It then comes to each level in turn.')
            ->emptyStateIcon('heroicon-o-check-badge');
    }
}
