<?php

namespace App\Filament\Resources\Offers\Schemas;

use App\Enums\InterviewRoundNumber;
use App\Filament\Resources\CandidateApplications\Schemas\ApplicationPicker;
use App\Filament\Resources\Candidates\Schemas\CandidateInfolist;
use App\Filament\Support\AmountInput;
use App\Models\CandidateApplication;
use App\Models\Interview;
use App\Models\InterviewFeedback;
use App\Models\Offer;
use App\Services\ClientRegion;
use App\Services\Integrations\Humiq\HumiqConnectionService;
use App\Services\OfferCompensation;
use App\Services\OfferPosition;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * The pay fields of an offer, the same on the offer form and in "Request revision". The CTC is typed per year or per
 * month (each fills the other; the yearly one is stored). The fixed pay is shown and never typed: the CTC less the variable
 * pay, or all of it where the salary structure has the variable pay outside the CTC. The rule itself is
 * OfferCompensation's. What the administrator's salary structure decides is shown instead of asked for: variable pay of its
 * own, and the CTC where the amounts of the components add up to it.
 */
class OfferCompensationFields
{
    /**
     * @param  bool  $revision  for a revision the pay is worked out again although the offer's own terms are locked
     * @return array<int, Component>
     */
    public static function make(bool $revision = false): array
    {
        $byStructure = fn (Get $get, ?Model $record): ?float => OfferSalaryFields::variablePay($get, $record, $revision);
        $isTyped = fn (Get $get, ?Model $record): bool => $byStructure($get, $record) === null;
        $addsUp = fn (Get $get, ?Model $record): bool => OfferSalaryFields::addsUpTheCtc($get, $record, $revision);
        $addedUp = fn (Get $get, ?Model $record): ?float => OfferSalaryFields::breakup($get, $record, $revision)?->ctc;
        // The variable pay is then paid on top of the CTC, and the monthly pay takes all of it.
        $isBeside = fn (Get $get, ?Model $record): bool => ($breakup = OfferSalaryFields::breakup($get, $record, $revision)) !== null && ! $breakup->variableInCtc;
        $fixedIsTyped = fn (Get $get, ?Model $record): bool => $isTyped($get, $record) && ! $isBeside($get, $record) && ! $addsUp($get, $record);

        return [
            TextEntry::make('proposed_net_pay')
                ->label('Proposed by the interviewers')
                ->state(fn (Get $get, ?Model $record): array => self::proposedPay(self::application($get, $record)))
                ->visible(fn (Get $get, ?Model $record): bool => self::proposedPay(self::application($get, $record)) !== [])
                ->listWithLineBreaks()
                ->columnSpanFull()
                ->helperText('Net pay, for your reference only. It is not part of the offer, and the candidate never sees it.'),
            AmountInput::make('offered_ctc')
                ->label('CTC per year')
                ->placeholder('e.g. 6,00,000')
                ->minValue(1)
                ->maxValue(OfferCompensation::MAXIMUM)
                ->required()
                ->hidden($addsUp)
                ->live(onBlur: true)
                ->afterStateUpdated(function (mixed $state, Get $get, Set $set): void {
                    $set('monthly_ctc', is_numeric($state) ? OfferCompensation::perMonth((float) $state) : null);
                    self::showFixedPay($get, $set);
                })
                ->hint(fn (Get $get, ?Model $record): ?string => self::budgetWarning(self::application($get, $record), $get('offered_ctc')))
                ->hintColor('warning')
                ->belowContent(fn (Get $get, ?Model $record): ?string => self::comparison(self::application($get, $record))),
            AmountInput::make('monthly_ctc')
                ->label('CTC per month')
                ->placeholder('e.g. 50,000')
                ->minValue(0)
                ->hidden($addsUp)
                ->dehydrated(false)
                ->live(onBlur: true)
                ->afterStateHydrated(fn (TextInput $component, Get $get) => $component->state(is_numeric($get('offered_ctc')) ? OfferCompensation::perMonth((float) $get('offered_ctc')) : null))
                ->afterStateUpdated(function (mixed $state, Get $get, Set $set): void {
                    $set('offered_ctc', is_numeric($state) ? OfferCompensation::perYear((float) $state) : null);
                    self::showFixedPay($get, $set);
                })
                ->helperText('Type either one. The other is worked out.'),
            TextEntry::make('ctc_by_structure')
                ->label('CTC per year')
                ->state(fn (Get $get, ?Model $record): string => ($ctc = $addedUp($get, $record)) !== null ? OfferCompensation::describe($ctc) : 'Enter the amounts for this person')
                ->visible($addsUp)
                ->helperText('Added up from the amounts under Salary breakup.')
                ->hint(fn (Get $get, ?Model $record): ?string => self::budgetWarning(self::application($get, $record), $addedUp($get, $record)))
                ->hintColor('warning')
                ->belowContent(fn (Get $get, ?Model $record): ?string => self::comparison(self::application($get, $record))),
            AmountInput::make('variable_salary')
                ->label('Variable pay per year')
                ->minValue(0)
                ->lte(fn (Get $get, ?Model $record): ?string => $addsUp($get, $record) ? null : 'offered_ctc')
                ->validationMessages(['lte' => OfferCompensation::VARIABLE_ABOVE_CTC])
                ->live(onBlur: true)
                ->afterStateUpdated(fn (Get $get, Set $set) => self::showFixedPay($get, $set))
                ->visible($isTyped)
                ->helperText(fn (Get $get, ?Model $record): string => $isBeside($get, $record)
                    ? 'Outside the CTC: paid on performance, on top of it. Leave empty if there is none.'
                    : 'The part of the CTC paid on performance. Leave empty if there is none.'),
            TextEntry::make('variable_by_structure')
                ->label('Variable pay per year')
                ->state(fn (Get $get, ?Model $record): string => OfferCompensation::money($byStructure($get, $record) ?? 0))
                ->hidden($isTyped)
                ->helperText('Set by the salary structure.'),
            AmountInput::make('fixed_salary')
                ->label('Fixed pay per year')
                ->disabled()
                ->dehydrated(false)
                ->visible($fixedIsTyped)
                ->helperText('Worked out: the CTC less the variable pay.'),
            TextEntry::make('fixed_by_structure')
                ->label('Fixed pay per year')
                ->state(fn (Get $get, ?Model $record): string => OfferCompensation::money(OfferSalaryFields::breakup($get, $record, $revision)?->fixedPay() ?? 0))
                ->hidden($fixedIsTyped)
                ->helperText(fn (Get $get, ?Model $record): string => $isBeside($get, $record)
                    ? 'The whole CTC: the variable pay is outside it.'
                    : 'Worked out: the CTC less the variable pay.'),
            AmountInput::make('joining_bonus')
                ->label('Joining bonus')
                ->minValue(0)
                ->maxValue(OfferCompensation::MAXIMUM)
                ->helperText('Paid once, outside the CTC.'),
        ];
    }

    /**
     * What CTC means here, and what happens to it after the hand-over.
     */
    public static function definition(): string
    {
        return 'CTC is everything the person costs the company in a year, including '
            .(ClientRegion::isIndia() ? 'the employer\'s PF and other contributions.' : 'what the employer pays for pension, insurance and the like.')
            .(HumiqConnectionService::current() !== null ? ' HumIQ receives this yearly CTC and works out the salary breakup from its own salary structure.' : '');
    }

    /**
     * What the candidate expects and the position's budget, to set the CTC against.
     */
    public static function comparison(?CandidateApplication $application): ?string
    {
        $candidate = $application?->candidate;
        $requisition = $application?->requisition;
        $lines = [];

        if ($candidate?->expected_salary !== null) {
            $lines[] = 'Candidate expects '.CandidateInfolist::salary($candidate->expected_salary, $candidate->expected_salary_basis).'.';
        }

        if ($requisition?->salary_min !== null && $requisition->salary_max !== null) {
            $lines[] = 'Budget '.OfferCompensation::money((float) $requisition->salary_min).' to '.OfferCompensation::money((float) $requisition->salary_max).' a year.';
        }

        return implode(' ', $lines) ?: null;
    }

    /**
     * The net pay proposed with the feedback of any round, the latest first, each with its interviewer and round, for a reader
     * who may see it. It is only shown to whoever enters the CTC: no field takes it over and the offer never stores it, so
     * nothing the candidate gets can carry it.
     *
     * @return array<int, string>
     */
    public static function proposedPay(?CandidateApplication $application): array
    {
        return $application?->loadMissing('interviews.feedback.interviewer')->interviews
            ->filter(fn (Interview $interview): bool => (bool) auth()->user()?->can('viewProposedPay', $interview))
            ->flatMap(fn (Interview $interview): Collection => $interview->feedback
                ->whereNotNull('proposed_net_salary')
                ->map(fn (InterviewFeedback $feedback): array => [
                    'id' => $feedback->id,
                    'line' => $feedback->proposedPay().' in hand'.($feedback->interviewer !== null ? ', by '.$feedback->interviewer->fullName() : '')
                        .', '.(InterviewRoundNumber::tryFrom((int) $interview->round_number)?->label() ?? $interview->round_number).' round',
                ]))
            ->sortByDesc('id')
            ->pluck('line')
            ->values()
            ->all() ?? [];
    }

    /**
     * Says when the CTC is outside the position's budget, so a monthly figure typed as a yearly one stands out. It never
     * stops an offer.
     */
    public static function budgetWarning(?CandidateApplication $application, mixed $ctc): ?string
    {
        $requisition = $application?->requisition;

        return match (true) {
            ! is_numeric($ctc) => null,
            $requisition?->salary_min !== null && (float) $ctc < (float) $requisition->salary_min => 'Below the budget. Is this the yearly figure?',
            $requisition?->salary_max !== null && (float) $ctc > (float) $requisition->salary_max => 'Above the budget',
            default => null,
        };
    }

    private static function showFixedPay(Get $get, Set $set): void
    {
        $ctc = $get('offered_ctc');
        $variable = $get('variable_salary');
        $fixed = OfferCompensation::fixedPay(is_numeric($ctc) ? (float) $ctc : null, is_numeric($variable) ? (float) $variable : null);

        $set('fixed_salary', $fixed !== null && $fixed >= 0 ? $fixed : null);
    }

    /**
     * The application the offer is for, or is being raised for. Many fields ask for it, so it is read once.
     */
    public static function application(Get $get, ?Model $record): ?CandidateApplication
    {
        if ($record instanceof Offer) {
            return $record->loadMissing(['candidateApplication.candidate', 'candidateApplication.requisition'])->candidateApplication;
        }

        $chosen = $get('candidate_application_id');

        return filled($chosen) ? once(fn (): ?CandidateApplication => ApplicationPicker::selectableApplications()->with(['candidate', 'requisition'])->find($chosen)) : null;
    }

    /**
     * The position on the form now. A form without a field of it, such as the approvers', keeps the offer's.
     */
    public static function position(Get $get, ?Model $record): OfferPosition
    {
        return OfferPosition::forTerms(self::application($get, $record), self::positionTerms($get, $record));
    }

    /**
     * @return array<string, mixed> OfferPosition::TERMS
     */
    public static function positionTerms(Get $get, ?Model $record): array
    {
        $onForm = array_keys((array) $get(''));
        $terms = $record instanceof Offer ? $record->only(OfferPosition::TERMS) : [];

        foreach (OfferPosition::TERMS as $term) {
            if (in_array($term, $onForm, true) || ! $record instanceof Offer) {
                $terms[$term] = $get($term);
            }
        }

        return $terms;
    }
}
