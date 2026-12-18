<?php

namespace App\Filament\Resources\Offers\Schemas;

use App\Filament\Resources\CandidateApplications\Schemas\ApplicationPicker;
use App\Filament\Resources\Candidates\Schemas\CandidateInfolist;
use App\Models\CandidateApplication;
use App\Models\Offer;
use App\Services\Integrations\Humiq\HumiqConnectionService;
use App\Services\OfferCompensation;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Model;

/**
 * The pay fields of an offer, the same on the offer form and in "Request revision". The CTC is typed per year or per
 * month (each fills the other; the yearly one is stored), the variable pay is a part of it, and the fixed pay is the
 * rest, shown and never typed. The rule itself is OfferCompensation's.
 */
class OfferCompensationFields
{
    /**
     * @return array<int, TextInput>
     */
    public static function make(): array
    {
        return [
            TextInput::make('offered_ctc')
                ->label('CTC per year')
                ->prefix('₹')
                ->placeholder('e.g. 600000')
                ->numeric()
                ->minValue(1)
                ->maxValue(OfferCompensation::MAXIMUM)
                ->required()
                ->live(onBlur: true)
                ->afterStateUpdated(function (mixed $state, Get $get, Set $set): void {
                    $set('monthly_ctc', is_numeric($state) ? OfferCompensation::perMonth((float) $state) : null);
                    self::showFixedPay($get, $set);
                })
                ->hint(fn (Get $get, ?Model $record): ?string => self::budgetWarning(self::application($get, $record), $get('offered_ctc')))
                ->hintColor('warning')
                ->belowContent(fn (Get $get, ?Model $record): ?string => self::comparison(self::application($get, $record))),
            TextInput::make('monthly_ctc')
                ->label('CTC per month')
                ->prefix('₹')
                ->placeholder('e.g. 50000')
                ->numeric()
                ->minValue(0)
                ->dehydrated(false)
                ->live(onBlur: true)
                ->afterStateHydrated(fn (TextInput $component, Get $get) => $component->state(is_numeric($get('offered_ctc')) ? OfferCompensation::perMonth((float) $get('offered_ctc')) : null))
                ->afterStateUpdated(function (mixed $state, Get $get, Set $set): void {
                    $set('offered_ctc', is_numeric($state) ? OfferCompensation::perYear((float) $state) : null);
                    self::showFixedPay($get, $set);
                })
                ->helperText('Type either one. The other is worked out.'),
            TextInput::make('variable_salary')
                ->label('Variable pay per year')
                ->prefix('₹')
                ->numeric()
                ->minValue(0)
                ->lte('offered_ctc')
                ->validationMessages(['lte' => OfferCompensation::VARIABLE_ABOVE_CTC])
                ->live(onBlur: true)
                ->afterStateUpdated(fn (Get $get, Set $set) => self::showFixedPay($get, $set))
                ->helperText('The part of the CTC paid on performance. Leave empty if there is none.'),
            TextInput::make('fixed_salary')
                ->label('Fixed pay per year')
                ->prefix('₹')
                ->numeric()
                ->disabled()
                ->dehydrated(false)
                ->helperText('Worked out: the CTC less the variable pay.'),
            TextInput::make('joining_bonus')
                ->label('Joining bonus')
                ->prefix('₹')
                ->numeric()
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
        return 'CTC is everything the person costs the company in a year, including the employer\'s PF and other contributions.'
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

    private static function application(Get $get, ?Model $record): ?CandidateApplication
    {
        if ($record instanceof Offer) {
            return $record->loadMissing(['candidateApplication.candidate', 'candidateApplication.requisition'])->candidateApplication;
        }

        $chosen = $get('candidate_application_id');

        return filled($chosen) ? ApplicationPicker::selectableApplications()->with(['candidate', 'requisition'])->find($chosen) : null;
    }
}
