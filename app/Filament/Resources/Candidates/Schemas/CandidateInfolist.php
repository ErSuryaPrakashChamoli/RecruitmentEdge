<?php

namespace App\Filament\Resources\Candidates\Schemas;

use App\Enums\HumiqJoiningStatus;
use App\Enums\IntegrationOutboxStatus;
use App\Filament\Support\MasterDataLabel;
use App\Models\Candidate;
use App\Models\IntegrationOutboxEvent;
use App\Services\Integrations\Humiq\HumiqConnectionService;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Collection;

/**
 * The candidate's 360 view. Their applications (one per requisition they've been put forward
 * for) and possible-duplicate matches live in the relation manager tabs already attached via
 * CandidateResource::getRelations() — not duplicated here.
 */
class CandidateInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Overview')
                ->columns(3)
                ->schema([
                    TextEntry::make('candidate_code')
                        ->label('Code'),
                    TextEntry::make('full_name'),
                    TextEntry::make('source.name')
                        ->formatStateUsing(MasterDataLabel::for('source'))
                        ->label('Source'),
                ]),
            Section::make('Contact')
                ->columns(3)
                ->schema([
                    TextEntry::make('mobile'),
                    TextEntry::make('alternate_mobile')
                        ->placeholder('—'),
                    TextEntry::make('email')
                        ->placeholder('—'),
                    TextEntry::make('location')
                        ->placeholder('—'),
                    TextEntry::make('current_city')
                        ->placeholder('—'),
                ]),
            Section::make('Professional')
                ->columns(3)
                ->schema([
                    TextEntry::make('qualification')
                        ->placeholder('—'),
                    TextEntry::make('current_company')
                        ->placeholder('—'),
                    TextEntry::make('current_designation')
                        ->placeholder('—'),
                    TextEntry::make('total_experience')
                        ->label('Total Experience (years)')
                        ->placeholder('—'),
                    TextEntry::make('relevant_experience')
                        ->label('Relevant Experience (years)')
                        ->placeholder('—'),
                    TextEntry::make('notice_period_days')
                        ->label('Notice Period (days)')
                        ->placeholder('—'),
                    TextEntry::make('current_salary')
                        ->money('INR')
                        ->placeholder('—'),
                    TextEntry::make('expected_salary')
                        ->money('INR')
                        ->placeholder('—'),
                ]),
            Section::make('Notes')
                ->schema([
                    TextEntry::make('remarks')
                        ->placeholder('—')
                        ->columnSpanFull(),
                ])
                ->visible(fn (Candidate $record) => filled($record->remarks)),
            Section::make('HumIQ')
                ->description('The employee record in HumIQ HRMS and what was sent to it.')
                ->columns(3)
                ->schema([
                    TextEntry::make('humiq_employee_code')->label('Employee code')->weight('bold')->copyable()
                        ->state(fn (Candidate $record): ?string => $record->humiqEmployeeLink?->humiq_employee_code)
                        ->placeholder('Not created in HumIQ yet'),
                    TextEntry::make('humiq_employee_id')->label('HumIQ employee reference')
                        ->state(fn (Candidate $record): ?string => $record->humiqEmployeeLink?->humiq_employee_id)
                        ->placeholder('—'),
                    TextEntry::make('humiq_joining_status')->label('Joining status in HumIQ')->badge()
                        ->state(fn (Candidate $record): ?string => $record->humiqEmployeeLink?->joining_status?->label())
                        ->color(fn (Candidate $record): string => $record->humiqEmployeeLink?->joining_status?->color() ?? 'gray')
                        ->helperText(fn (Candidate $record): ?string => match ($record->humiqEmployeeLink?->joining_status) {
                            HumiqJoiningStatus::Joined => $record->humiqEmployeeLink->joined_on !== null ? 'Joined on '.$record->humiqEmployeeLink->joined_on->toFormattedDateString() : null,
                            HumiqJoiningStatus::Upcoming => $record->humiqEmployeeLink->expected_joining_date !== null ? 'Expected '.$record->humiqEmployeeLink->expected_joining_date->toFormattedDateString() : null,
                            default => null,
                        })
                        ->placeholder('—'),
                    TextEntry::make('humiq_offer_sync')->label('Offer sync status')
                        ->state(fn (Candidate $record): ?string => ($latest = self::humiqEvents($record)->first()) !== null ? $latest->event_type->label().' — '.$latest->status->label() : null)
                        ->placeholder('Nothing sent'),
                    TextEntry::make('humiq_last_sync')->label('Last sync')
                        ->state(fn (Candidate $record): ?string => collect([$record->humiqEmployeeLink?->last_event_at, self::humiqEvents($record)->max('delivered_at')])->filter()->max()?->toDayDateTimeString())
                        ->placeholder('—'),
                    TextEntry::make('humiq_history')->label('Integration history')->columnSpanFull()->listWithLineBreaks()
                        ->state(fn (Candidate $record): array => self::humiqEvents($record)->map(fn (IntegrationOutboxEvent $event): string => $event->created_at->toDayDateTimeString().' · '.$event->event_type->label().' · '.$event->status->label()
                            .($event->last_error_code !== null && $event->status !== IntegrationOutboxStatus::Delivered ? ' ('.$event->last_error_code.')' : ''))->all())
                        ->placeholder('—'),
                ])
                ->visible(fn (): bool => HumiqConnectionService::current() !== null),
        ]);
    }

    /**
     * The candidate's ten latest HumIQ events (loaded once per record).
     *
     * @return Collection<int, IntegrationOutboxEvent>
     */
    private static function humiqEvents(Candidate $record): Collection
    {
        return $record->loadMissing(['humiqEvents' => fn ($query) => $query->latest('id')->limit(10)])->humiqEvents;
    }
}
