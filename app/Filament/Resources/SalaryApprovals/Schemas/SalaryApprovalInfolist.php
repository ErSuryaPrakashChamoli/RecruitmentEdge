<?php

namespace App\Filament\Resources\SalaryApprovals\Schemas;

use App\Enums\SalaryApprovalStatus;
use App\Filament\Resources\Offers\Schemas\OfferCompensationFields;
use App\Filament\Resources\SalaryApprovals\SalaryApprovalResource;
use App\Filament\Support\SalaryApprovalTrail;
use App\Filament\Support\SalaryBreakupPanel;
use App\Models\Location;
use App\Models\SalaryApproval;
use App\Services\Metrics\MetricPeriod;
use App\Services\OfferCompensation;
use App\Services\Salary\SalaryBreakup;
use App\Services\SalaryApprovals\OfferedSalary;
use App\Services\SalaryApprovals\SalaryApprovals;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

/**
 * One salary for its approvers: the whole of it, with every contribution and deduction, beside whom it is for and what the
 * levels before said about it, and all they need to know of the candidate to decide (SalaryApprovalBriefing).
 */
class SalaryApprovalInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make()->columns(['default' => 2, 'lg' => 4])->schema([
                TextEntry::make('status')->badge()
                    ->formatStateUsing(fn (SalaryApprovalStatus $state): string => $state->label())
                    ->color(fn (SalaryApprovalStatus $state): string => $state->color())
                    ->helperText(fn (SalaryApproval $record): ?string => self::statusNote($record)),
                TextEntry::make('candidate')->state(fn (SalaryApproval $record): string => $record->offer->candidateApplication->candidate->full_name),
                TextEntry::make('position')
                    ->state(fn (SalaryApproval $record): string => self::position($record))
                    ->helperText(fn (SalaryApproval $record): ?string => self::requisition($record)),
                TextEntry::make('joining')->label('Expected joining date')
                    ->state(fn (SalaryApproval $record) => ($record->revision ?? $record->offer)->expected_joining_date)
                    ->date()
                    ->placeholder('—'),
                TextEntry::make('offer')
                    ->state(fn (SalaryApproval $record): string => $record->offer->offer_code.($record->revision !== null ? ", revision #{$record->revision->revision}" : '')),
                TextEntry::make('recruiter')->state(fn (SalaryApproval $record): ?string => $record->offer->candidateApplication->recruiter?->fullName())->placeholder('—'),
                TextEntry::make('requester.name')->label('Sent by')->placeholder('—'),
                TextEntry::make('created_at')->label('Sent')->dateTime('j M Y, g:i a', MetricPeriod::timezone()),
                TextEntry::make('note')->label('Note from the sender')->columnSpanFull()
                    ->visible(fn (SalaryApproval $record): bool => $record->note !== null),
            ]),
            Grid::make(['default' => 1, 'xl' => 5])->schema([
                Section::make(fn (SalaryApproval $record): string => $record->status === SalaryApprovalStatus::Approved ? 'Approved salary' : 'Salary to approve')
                    ->description(fn (SalaryApproval $record): ?string => OfferCompensationFields::comparison($record->offer->candidateApplication))
                    ->columnSpan(['default' => 'full', 'xl' => 3])
                    ->columns(['default' => 2, 'lg' => 4])
                    ->schema([
                        self::amount('CTC per year', fn (OfferedSalary $salary): float => $salary->ctc)
                            ->helperText(fn (SalaryApproval $record): ?string => OfferCompensationFields::budgetWarning($record->offer->candidateApplication, $record->current()->ctc)),
                        self::amount('Fixed pay per year', fn (OfferedSalary $salary): float => $salary->fixed),
                        self::amount('Variable pay per year', fn (OfferedSalary $salary): float => $salary->variable),
                        self::amount('Joining bonus', fn (OfferedSalary $salary): float => $salary->joiningBonus),
                        SalaryBreakupPanel::make(fn (SalaryApproval $record): ?SalaryBreakup => $record->offer->shownBreakup($record->current()->breakup), 'No salary structure is in use, so there is no breakup.'),
                    ]),
                Group::make([
                    Section::make('Levels of approval')->schema([SalaryApprovalTrail::make(fn (SalaryApproval $record): SalaryApproval => $record)]),
                    SalaryApprovalBriefing::proofs(),
                    Section::make('Compared with the salary in force')
                        ->visible(fn (SalaryApproval $record): bool => $record->revision !== null)
                        ->schema([
                            TextEntry::make('changes_to_released')->hiddenLabel()->listWithLineBreaks()
                                ->state(fn (SalaryApproval $record): array => self::changes($record->current(), OfferedSalary::of($record->offer)) ?: ['The same as this one.']),
                        ]),
                    Section::make('Sent before')
                        ->visible(fn (SalaryApproval $record): bool => self::earlier($record)->isNotEmpty())
                        ->schema([
                            TextEntry::make('earlier')->hiddenLabel()->listWithLineBreaks()
                                ->state(fn (SalaryApproval $record): array => self::earlier($record)->map(self::earlierLine(...))->all()),
                        ]),
                ])->columnSpan(['default' => 'full', 'xl' => 2]),
            ]),
            SalaryApprovalBriefing::candidate(),
            SalaryApprovalBriefing::feedback(),
            SalaryApprovalBriefing::informationForm(),
        ]);
    }

    private static function amount(string $label, callable $of): TextEntry
    {
        return TextEntry::make(str($label)->snake()->toString())
            ->label($label)
            ->state(fn (SalaryApproval $record): string => ($amount = $of($record->current())) > 0 ? OfferCompensation::money($amount) : 'None');
    }

    private static function statusNote(SalaryApproval $record): ?string
    {
        return match ($record->status) {
            SalaryApprovalStatus::Pending => str(SalaryApprovals::whereItWaits($record))->after('waiting for approval at ')->ucfirst()->toString(),
            SalaryApprovalStatus::Approved => $record->isRevised() ? 'With changes by the approvers' : null,
            SalaryApprovalStatus::SentBack, SalaryApprovalStatus::Closed => $record->close_reason,
        };
    }

    private static function position(SalaryApproval $record): string
    {
        $offer = $record->revision ?? $record->offer;

        return collect([$offer->designation?->name, Location::withTrashed()->find($offer->location_id)?->name])->filter()->implode(', ') ?: '—';
    }

    private static function requisition(SalaryApproval $record): ?string
    {
        $requisition = $record->offer->candidateApplication->requisition;

        return $requisition !== null ? collect([$requisition->code, $requisition->department?->name])->filter()->implode(', ') : null;
    }

    /**
     * @return list<string>
     */
    private static function changes(OfferedSalary $now, OfferedSalary $before): array
    {
        return array_map(fn (array $change): string => "{$change['label']}: {$change['before']} → {$change['after']}", $now->changesFrom($before));
    }

    /**
     * @return Collection<int, SalaryApproval>
     */
    private static function earlier(SalaryApproval $record): Collection
    {
        return once(fn (): Collection => SalaryApproval::query()->where('offer_id', $record->offer_id)->where('id', '<', $record->id)->latest('id')->limit(5)->get()->toBase());
    }

    private static function earlierLine(SalaryApproval $earlier): HtmlString
    {
        $text = $earlier->created_at->timezone(MetricPeriod::timezone())->format('j M Y').': '.OfferCompensation::money($earlier->current()->ctc).' a year, '.lcfirst($earlier->status->label())
            .(filled($earlier->close_reason) ? " ({$earlier->close_reason})" : '');

        // Somebody who only decides on this one may not open the earlier ones.
        return new HtmlString(auth()->user()?->can('view', $earlier)
            ? '<a class="underline" href="'.e(SalaryApprovalResource::getUrl('view', ['record' => $earlier])).'">'.e($text).'</a>'
            : e($text));
    }
}
