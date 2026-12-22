<?php

namespace App\Filament\Resources\HireSeparations\Schemas;

use App\Enums\HireSeparationAlert;
use App\Enums\HireSeparationStatus;
use App\Models\HireSeparation;
use App\Services\Notices\StaffNotices;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class HireSeparationInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            Section::make('Who left')->columnSpan(1)->schema([
                TextEntry::make('candidate.full_name')->label('Name'),
                TextEntry::make('position')->label('Position')->state(fn (HireSeparation $record): string => StaffNotices::position($record->candidateApplication?->requisition)),
                TextEntry::make('recruiter')->label('Recruiter')->state(fn (HireSeparation $record): string => $record->candidateApplication?->recruiter?->fullName() ?? '—'),
                TextEntry::make('hiring_manager')->label('Hiring manager')->state(fn (HireSeparation $record): string => $record->candidateApplication?->requisition?->hiringManager?->fullName() ?? '—'),
                TextEntry::make('joined_on')->label('Joined')->date(),
                TextEntry::make('last_working_day')->label('Last working day')->date(),
                TextEntry::make('days_served')->label('Days after joining')->numeric(),
                TextEntry::make('alert')->label('Alert')->badge()
                    ->formatStateUsing(fn (HireSeparationAlert $state): string => $state->label())
                    ->color(fn (HireSeparationAlert $state): string => $state->color())
                    ->helperText(fn (HireSeparation $record): string => $record->alert->description()),
            ]),
            Section::make('The separation')->columnSpan(1)->schema([
                TextEntry::make('reference')->label('Reference'),
                TextEntry::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn (HireSeparationStatus $state): string => $state->label())
                    ->color(fn (HireSeparationStatus $state): string => $state->color()),
                TextEntry::make('kind')->label('Reason')->state(fn (HireSeparation $record): string => $record->kindLabel()),
                TextEntry::make('raised')->label('Raised')->state(fn (HireSeparation $record): string => $record->source->label()
                    .(($record->raisedBy->name ?? $record->raised_by_name) !== null ? ' by '.($record->raisedBy->name ?? $record->raised_by_name) : '')
                    .' on '.$record->raised_at->format('d M Y')),
                TextEntry::make('remarks')->label('Remarks for HumIQ\'s HR')->state(fn (HireSeparation $record): ?string => $record->remarks)->placeholder('None'),
                TextEntry::make('humiq_exit_number')->label('HumIQ exit')->placeholder('Not opened yet'),
                TextEntry::make('humiq_note')->label('From HumIQ')->placeholder('—')->visible(fn (HireSeparation $record): bool => $record->humiq_note !== null),
                TextEntry::make('withdrawal')->label('Withdrawn')
                    ->state(fn (HireSeparation $record): string => ($record->withdrawnBy !== null ? 'By '.$record->withdrawnBy->name : 'In HumIQ').' on '.$record->withdrawn_at?->format('d M Y').StaffNotices::reason($record->withdrawnBy !== null ? $record->withdrawal_reason : null))
                    ->visible(fn (HireSeparation $record): bool => $record->withdrawn_at !== null),
            ]),
        ]);
    }
}
