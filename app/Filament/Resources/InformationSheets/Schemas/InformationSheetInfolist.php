<?php

namespace App\Filament\Resources\InformationSheets\Schemas;

use App\Enums\InformationSheetStatus;
use App\Filament\Resources\InformationSheets\Actions\InformationSheetActions;
use App\Models\CandidateInformationSheet;
use App\Services\InformationSheets\InformationSheetFields;
use App\Services\InformationSheets\InformationSheetForm;
use App\Services\Metrics\MetricPeriod;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;

class InformationSheetInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make('Check needed')
                ->description(fn (CandidateInformationSheet $record): string => self::checkNote($record))
                ->icon('heroicon-o-exclamation-triangle')
                ->iconColor('warning')
                ->visible(fn (CandidateInformationSheet $record): bool => $record->status() === InformationSheetStatus::NeedsCheck),
            Section::make('Changes asked')
                ->description(fn (CandidateInformationSheet $record): string => self::changesNote($record))
                ->icon('heroicon-o-pencil-square')
                ->iconColor('warning')
                ->visible(fn (CandidateInformationSheet $record): bool => $record->status() === InformationSheetStatus::ChangesAsked),
            Section::make()
                ->columns(['default' => 2, 'lg' => 4])
                ->schema([
                    TextEntry::make('status')->badge()
                        ->state(fn (CandidateInformationSheet $record): string => $record->status()->label())
                        ->color(fn (CandidateInformationSheet $record): string => $record->status()->color()),
                    TextEntry::make('mobile')->placeholder('—'),
                    TextEntry::make('email')->placeholder('—'),
                    TextEntry::make('recruiter')->state(fn (CandidateInformationSheet $record): ?string => $record->recruiter?->fullName()),
                    TextEntry::make('position')
                        ->state(fn (CandidateInformationSheet $record): ?string => $record->requisition !== null ? InformationSheetForm::positionLabel($record->requisition) : ($record->details()['job']['position'] ?? null))
                        ->placeholder('Not chosen'),
                    TextEntry::make('source.name')->label('Source')->placeholder('—'),
                    TextEntry::make('sent_at')->label('Sent')->dateTime('j M Y, g:i a', MetricPeriod::timezone())->placeholder('Came through the recruiter\'s own link'),
                    TextEntry::make('expires_at')->label('Link works until')->dateTime('j M Y, g:i a', MetricPeriod::timezone())
                        ->visible(fn (CandidateInformationSheet $record): bool => $record->isOpen()),
                    TextEntry::make('submitted_at')->label('Received')->dateTime('j M Y, g:i a', MetricPeriod::timezone())
                        ->visible(fn (CandidateInformationSheet $record): bool => $record->submitted_at !== null),
                ]),
            Section::make('What the candidate filled in')
                ->schema(fn (CandidateInformationSheet $record): array => [View::make('filament.components.information-sheet')->viewData(['sheet' => $record])])
                ->visible(fn (CandidateInformationSheet $record): bool => $record->submitted_at !== null),
        ]);
    }

    /**
     * What the candidate was asked to change, and whether they still can.
     */
    public static function changesNote(CandidateInformationSheet $record): string
    {
        return 'Asked on '.$record->changes_requested_at->timezone(MetricPeriod::timezone())->format('j M Y, g:i a').' to change: '.InformationSheetFields::partNames($record->changes_requested).'. '
            .($record->changes_note !== null ? "“{$record->changes_note}” " : '')
            .InformationSheetActions::linkState($record).'.';
    }

    /**
     * Names the candidate it matched only to somebody who may open them.
     */
    private static function checkNote(CandidateInformationSheet $record): string
    {
        $matched = $record->matchedCandidate;

        return match (true) {
            $matched !== null && (bool) auth()->user()?->can('view', $matched) => "The mobile number or email already belongs to {$matched->full_name} ({$matched->candidate_code}). Say whether this is the same person.",
            (bool) auth()->user()?->can('candidates.override-duplicate') => 'The mobile number or email already belongs to a candidate of another recruiter. Say whether this is a different person.',
            default => 'The mobile number or email already belongs to a candidate of another recruiter. Ask your manager to check it.',
        };
    }
}
