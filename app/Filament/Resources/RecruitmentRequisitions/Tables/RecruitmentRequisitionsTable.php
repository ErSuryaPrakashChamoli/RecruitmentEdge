<?php

namespace App\Filament\Resources\RecruitmentRequisitions\Tables;

use App\Enums\Priority;
use App\Enums\RequisitionStatus;
use App\Filament\Resources\RecruitmentRequisitions\Actions\RequisitionLifecycleActions;
use App\Filament\Support\MasterDataLabel;
use App\Models\Employee;
use App\Models\RecruitmentRequisition;
use App\Services\RequisitionService;
use DomainException;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class RecruitmentRequisitionsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->withFilledOpeningsCount()->withTakenOpeningsCount()->with('recruiters'))
            // The newest first; by id, because several can be created in the same second.
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('code')
                    ->weight('semibold')
                    ->description(fn (RecruitmentRequisition $record) => $record->designation?->name)
                    ->searchable()
                    ->sortable(),
                TextColumn::make('department.name')
                    ->formatStateUsing(MasterDataLabel::for('department'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('designation.name')
                    ->formatStateUsing(MasterDataLabel::for('designation'))
                    ->searchable()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('assigned_recruiters')
                    ->label('Recruiters')
                    ->state(fn (RecruitmentRequisition $record): array => $record->recruiters->map(fn (Employee $recruiter): string => $recruiter->fullName())->all())
                    ->listWithLineBreaks()
                    ->limitList(2)
                    ->placeholder('Not assigned')
                    ->toggleable(),
                TextColumn::make('openings')
                    ->label('Requested')
                    ->sortable(),
                TextColumn::make('free_openings')
                    ->label('Free')
                    ->tooltip('Openings no candidate takes up yet. A candidate takes one up from the moment they are selected.')
                    ->badge()
                    ->state(fn (RecruitmentRequisition $record): string => $record->taken_openings_count > $record->openings
                        ? ($record->taken_openings_count - $record->openings).' too many'
                        : (string) $record->freeOpenings())
                    ->color(fn (RecruitmentRequisition $record): string => match (true) {
                        $record->taken_openings_count > $record->openings => 'danger',
                        $record->taken_openings_count < $record->openings => 'success',
                        default => 'gray',
                    }),
                TextColumn::make('filled_openings_count')
                    ->label('Filled')
                    ->tooltip('Filled openings: applications whose joining record is marked Joined (the pipeline stage alone does not count).')
                    ->state(fn (RecruitmentRequisition $record): string => "{$record->filledOpeningsCount()} / {$record->openings}")
                    ->badge()
                    ->color(fn (RecruitmentRequisition $record): string => $record->filledOpeningsCount() >= $record->openings ? 'success' : 'gray'),
                TextColumn::make('remaining')
                    ->label('Remaining')
                    ->badge()
                    ->state(fn (RecruitmentRequisition $record) => $record->remainingOpenings())
                    ->color(fn (RecruitmentRequisition $record) => $record->remainingOpenings() > 0 ? 'warning' : 'success')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('priority')
                    ->badge()
                    ->formatStateUsing(fn (Priority $state) => $state->label())
                    ->color(fn (Priority $state) => $state->color()),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (RequisitionStatus $state) => $state->label())
                    ->color(fn (RequisitionStatus $state) => $state->color()),
                TextColumn::make('ageing')
                    ->label('Ageing (days)')
                    ->state(fn (RecruitmentRequisition $record) => $record->ageingInDays()),
                TextColumn::make('closing_date')
                    ->date()
                    ->color(fn (RecruitmentRequisition $record): ?string => $record->daysPastClosingDate() > 0 ? 'danger' : null)
                    ->icon(fn (RecruitmentRequisition $record): ?string => $record->daysPastClosingDate() > 0 ? 'heroicon-o-exclamation-triangle' : null)
                    ->description(fn (RecruitmentRequisition $record): ?string => $record->closingDateOverdueLabel())
                    ->placeholder('Not set')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('department')
                    ->relationship('department', 'name'),
                SelectFilter::make('status')
                    ->options(collect(RequisitionStatus::cases())->mapWithKeys(fn (RequisitionStatus $s) => [$s->value => $s->label()])),
                SelectFilter::make('manager')
                    ->relationship('manager', 'first_name')
                    ->searchable(),
                Filter::make('past_closing_date')
                    ->label('Past closing date')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->pastClosingDate()),
                TrashedFilter::make(),
            ])
            ->recordActions([
                ...RequisitionLifecycleActions::make(),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                    ForceDeleteBulkAction::make(),
                    // SaaS-3: each restored active requisition takes room under the plan's limit
                    // (one that does not fit is reported as not restored).
                    RestoreBulkAction::make()
                        ->using(function (RestoreBulkAction $action, Collection $records): void {
                            foreach ($records as $record) {
                                try {
                                    app(RequisitionService::class)->restore($record, Filament::auth()->user());
                                } catch (DomainException) {
                                    $action->reportBulkProcessingFailure();
                                }
                            }
                        }),
                ]),
            ])
            ->emptyStateHeading('No requisitions found')
            ->emptyStateDescription('Try changing your filters, or create a new requisition to start hiring.')
            ->emptyStateIcon('heroicon-o-briefcase');
    }
}
