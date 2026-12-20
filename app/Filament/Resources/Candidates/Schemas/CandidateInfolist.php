<?php

namespace App\Filament\Resources\Candidates\Schemas;

use App\Enums\HumiqJoiningStatus;
use App\Enums\InformationSheetStatus;
use App\Enums\IntegrationOutboxStatus;
use App\Enums\SalaryBasis;
use App\Filament\Actions\OpenFileAction;
use App\Filament\Resources\InformationSheets\Actions\InformationSheetActions;
use App\Filament\Resources\InformationSheets\Schemas\InformationSheetInfolist;
use App\Models\Candidate;
use App\Models\CandidateInformationSheet;
use App\Models\HumiqHandover;
use App\Models\IntegrationDocumentTransfer;
use App\Models\IntegrationOutboxEvent;
use App\Services\ClientCurrency;
use App\Services\ExperienceDuration;
use App\Services\Integrations\Humiq\HumiqConnectionService;
use App\Services\Metrics\MetricPeriod;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Support\Collection;
use WeakMap;

/**
 * The candidate's full details, below the facts at the top of their page. Their applications (one per requisition they've been put forward
 * for) and possible-duplicate matches live in the relation manager tabs already attached via
 * CandidateResource::getRelations() — not duplicated here.
 */
class CandidateInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make('Contact')
                ->columns(['default' => 2, 'lg' => 4])
                ->schema([
                    TextEntry::make('mobile'),
                    TextEntry::make('alternate_mobile')
                        ->placeholder('—'),
                    TextEntry::make('email')
                        ->columnSpan(['default' => 2, 'lg' => 1])
                        ->placeholder('—'),
                    TextEntry::make('location')
                        ->placeholder('—'),
                    TextEntry::make('current_city')
                        ->placeholder('—'),
                ]),
            Section::make('Professional')
                ->columns(['default' => 2, 'lg' => 4])
                ->schema([
                    TextEntry::make('qualification')
                        ->placeholder('—'),
                    TextEntry::make('current_company')
                        ->placeholder('—'),
                    TextEntry::make('current_designation')
                        ->placeholder('—'),
                    TextEntry::make('total_experience')
                        ->label('Total experience')
                        ->formatStateUsing(fn ($state): ?string => ExperienceDuration::label($state))
                        ->placeholder('—'),
                    TextEntry::make('relevant_experience')
                        ->label('Relevant experience')
                        ->formatStateUsing(fn ($state): ?string => ExperienceDuration::label($state))
                        ->placeholder('—'),
                    TextEntry::make('notice_period_days')
                        ->label('Notice period')
                        ->formatStateUsing(fn ($state): string => CandidateForm::NOTICE_PERIODS[(int) $state] ?? "{$state} days")
                        ->placeholder('—'),
                    TextEntry::make('current_salary')
                        ->label('Current salary')
                        ->formatStateUsing(fn ($state, Candidate $record): string => self::salary($state, $record->current_salary_basis))
                        ->placeholder('—'),
                    TextEntry::make('expected_salary')
                        ->label('Expected salary')
                        ->formatStateUsing(fn ($state, Candidate $record): string => self::salary($state, $record->expected_salary_basis))
                        ->placeholder('—'),
                    TextEntry::make('resume_path')
                        ->label('Resume')
                        ->formatStateUsing(fn (string $state): string => 'Uploaded ('.strtoupper(pathinfo($state, PATHINFO_EXTENSION)).')')
                        ->suffixAction(OpenFileAction::make('resume_path', 'Open resume'))
                        ->placeholder('Not uploaded'),
                ]),
            Section::make('Information form')
                ->key('informationForm')
                ->description(fn (Candidate $record): string => 'Filled in by the candidate on '.self::informationSheet($record)?->submitted_at->setTimezone(MetricPeriod::timezone())->format('j M Y, g:i a').'.'
                    .(self::informationSheet($record)?->status() === InformationSheetStatus::ChangesAsked ? ' '.InformationSheetInfolist::changesNote(self::informationSheet($record)) : ''))
                ->headerActions([fn (Candidate $record): array => ($sheet = self::informationSheet($record)) === null ? [] : InformationSheetActions::forCandidate($sheet)])
                ->schema(fn (Candidate $record): array => [
                    View::make('filament.components.information-sheet')->viewData(['sheet' => self::informationSheet($record)]),
                ])
                ->collapsible()
                ->visible(fn (Candidate $record): bool => self::informationSheet($record) !== null),
            Section::make('Notes')
                ->schema([
                    TextEntry::make('remarks')
                        ->placeholder('—')
                        ->columnSpanFull(),
                ])
                ->visible(fn (Candidate $record) => filled($record->remarks)),
            Section::make('HumIQ')
                ->description('The employee record in HumIQ HRMS and what was sent to it.')
                ->columns(['default' => 2, 'lg' => 4])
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
                    TextEntry::make('humiq_handover')->label('Hand-over to HumIQ')->badge()
                        ->state(fn (Candidate $record): ?string => ($handover = self::humiqHandover($record)) !== null ? $handover->reference.' · '.$handover->status->label() : null)
                        ->color(fn (Candidate $record): string => self::humiqHandover($record)?->status->color() ?? 'gray')
                        ->helperText(fn (Candidate $record): ?string => match (self::humiqHandover($record)?->status->isOpen() ? self::humiqHandover($record)->action_by : null) {
                            'sender' => 'RMS must act: fix it and send the hand-over again from the joining record.',
                            'humiq' => 'Waiting on HumIQ HR: nothing to do in RMS.',
                            default => null,
                        })
                        ->placeholder('Not handed over'),
                    TextEntry::make('humiq_handover_reasons')->label('HumIQ says')->columnSpan(2)->listWithLineBreaks()
                        ->state(fn (Candidate $record): array => self::humiqHandover($record)?->reasonLines() ?? [])
                        ->placeholder('—'),
                    TextEntry::make('humiq_document_corrections')->label('Documents HumIQ asked to replace')->columnSpanFull()->listWithLineBreaks()->color('danger')
                        ->state(fn (Candidate $record): array => self::humiqCorrections($record))
                        ->placeholder('None'),
                    TextEntry::make('humiq_history')->label('Integration history')->columnSpanFull()->listWithLineBreaks()
                        ->state(fn (Candidate $record): array => self::humiqEvents($record)->map(fn (IntegrationOutboxEvent $event): string => $event->created_at->toDayDateTimeString().' · '.$event->event_type->label().' · '.$event->status->label()
                            .($event->last_error_code !== null && $event->status !== IntegrationOutboxStatus::Delivered ? ' ('.$event->last_error_code.')' : '')
                            .($event->humiq_outcome !== null ? ' · HumIQ: '.str_replace('_', ' ', $event->humiq_outcome).' ('.collect((array) $event->humiq_reasons)->pluck('code')->filter()->implode(', ').')' : ''))->all())
                        ->placeholder('—'),
                ])
                ->visible(fn (): bool => HumiqConnectionService::current() !== null),
        ]);
    }

    /**
     * The form the candidate filled in last.
     */
    private static function informationSheet(Candidate $record): ?CandidateInformationSheet
    {
        return $record->loadMissing('informationSheets')->informationSheets->first();
    }

    /**
     * The candidate's latest hand-over to HumIQ (contract 1.1), read once per record.
     */
    private static function humiqHandover(Candidate $record): ?HumiqHandover
    {
        /** @var WeakMap<Candidate, array{0: HumiqHandover|null}> $memo */
        static $memo = new WeakMap;

        return ($memo[$record] ??= [HumiqHandover::query()->where('candidate_id', $record->getKey())->latest('id')->first()])[0];
    }

    /**
     * The files RMS handed over for this candidate that HumIQ HR rejected, with HR's note: each needs a new upload.
     *
     * @return list<string>
     */
    private static function humiqCorrections(Candidate $record): array
    {
        return IntegrationDocumentTransfer::query()
            ->whereIn('integration_outbox_id', IntegrationOutboxEvent::query()->where('candidate_id', $record->getKey())->select('id'))
            ->where('humiq_status', 'rejected')->orderByDesc('correction_requested_at')->get()
            ->unique(fn (IntegrationDocumentTransfer $transfer): string => (string) ($transfer->document_id ?? $transfer->sha256))
            ->map(fn (IntegrationDocumentTransfer $transfer): string => str_replace('_', ' ', ucfirst($transfer->document_type)).' ('.$transfer->file_name.'): '.$transfer->correction)
            ->values()->all();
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

    /**
     * "₹45,000 / month · CTC"; figures entered before the monthly basis existed show as entered.
     */
    public static function salary(mixed $amount, ?SalaryBasis $basis): string
    {
        $money = ClientCurrency::format((float) $amount);

        return $basis === null ? $money : "{$money} / month · {$basis->shortLabel()}";
    }
}
