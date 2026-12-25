<?php

namespace App\Filament\Resources\Offers\Schemas;

use App\Enums\EmploymentType;
use App\Enums\SalaryCalculation;
use App\Enums\SalaryComponentType;
use App\Enums\StatutoryItem;
use App\Filament\Resources\SalaryStructures\SalaryStructureResource;
use App\Filament\Support\AmountInput;
use App\Filament\Support\SalaryBreakupPanel;
use App\Models\Location;
use App\Models\Offer;
use App\Models\SalaryStructure;
use App\Services\ClientCurrency;
use App\Services\Metrics\MetricPeriod;
use App\Services\OfferPosition;
use App\Services\Salary\IndianStates;
use App\Services\Salary\OfferSalary;
use App\Services\Salary\SalaryBreakup;
use App\Services\Salary\SalaryBreakupLines;
use App\Services\Salary\StatutoryMath;
use App\Services\Salary\StatutoryRule;
use App\Services\Salary\StatutoryRules;
use Carbon\CarbonImmutable;
use Closure;
use DomainException;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

/**
 * The salary breakup on the offer form and in "Request revision": worked out from the CTC while it is typed, with the few
 * things the administrator's salary structure leaves open for one person. What is shown is only a preview of what
 * Salary\OfferSalary works out again on every save.
 */
class OfferSalaryFields
{
    public static function available(): bool
    {
        return SalaryStructure::query()->where('is_active', true)->exists();
    }

    /**
     * Shown where there is something to work out with, where the offer has a breakup, and to the administrator who could
     * make the first salary structure.
     */
    public static function visible(?Model $record): bool
    {
        return self::available()
            || ($record instanceof Offer && $record->breakup() !== null)
            || (bool) auth()->user()?->can('settings.manage');
    }

    public static function description(): HtmlString|string
    {
        return self::available()
            ? 'Worked out with the salary structure and statutory rules your administrator has set up.'
            : new HtmlString('No salary structure is set up yet, so offers go out without a breakup. <a class="underline" href="'.e(SalaryStructureResource::getUrl('index')).'">Set up a salary structure</a>');
    }

    /**
     * @param  bool  $revision  for a revision the breakup is worked out again although the offer's own terms are locked
     * @return array<int, Component>
     */
    public static function make(bool $revision = false): array
    {
        $now = fn (Get $get, ?Model $record): array => self::now($get, $record, $revision);
        $hasChoices = fn (Get $get, ?Model $record): bool => self::hasChoices($now($get, $record), $get);

        return [
            Grid::make(['default' => 1, 'xl' => 5])->columnSpanFull()->visible(self::available(...))->schema([
                Group::make([
                    self::structure(),
                    self::amounts($now),
                    self::statutoryItems($now),
                ])->columnSpan(['default' => 'full', 'xl' => 2])->visible($hasChoices),
                SalaryBreakupPanel::make(
                    fn (Get $get, ?Model $record): ?SalaryBreakup => $now($get, $record)['breakup'] ?? throw new DomainException($now($get, $record)['problem']),
                )->columnSpan(fn (Get $get, ?Model $record): array => ['default' => 'full', 'xl' => $hasChoices($get, $record) ? 3 : 5]),
            ]),
            // An offer keeps its breakup after the last structure was switched off.
            SalaryBreakupPanel::make(fn (?Model $record): ?SalaryBreakup => $record instanceof Offer ? $record->breakup() : null)
                ->visible(fn (?Model $record): bool => ! self::available() && $record instanceof Offer && $record->breakup() !== null),
        ];
    }

    /**
     * The variable pay a year the salary structure gives what is on the form now, or null when it is typed on the offer. A
     * locked offer shows what it was released with.
     */
    public static function variablePay(Get $get, ?Model $record, bool $revision): ?float
    {
        return self::isLocked($record, $revision) ? null : self::now($get, $record, $revision)['variable'];
    }

    /**
     * Whether the salary structure adds the CTC up from the amounts of this person, so that it is shown instead of typed.
     */
    public static function addsUpTheCtc(Get $get, ?Model $record, bool $revision): bool
    {
        return ! self::isLocked($record, $revision) && (bool) self::now($get, $record, $revision)['structure']?->addsUp();
    }

    /**
     * The salary with what is on the form now, or null while it cannot be worked out.
     */
    public static function breakup(Get $get, ?Model $record, bool $revision): ?SalaryBreakup
    {
        return self::now($get, $record, $revision)['breakup'];
    }

    private static function isLocked(?Model $record, bool $revision): bool
    {
        return $record instanceof Offer && ! $record->termsAreEditable() && ! $revision;
    }

    /**
     * The one place the salary structure is chosen (owner, 2026-12-25): HumIQ's follows from it (HumiqPlacement). Only the
     * structures that may pay the position are offered, the consultants' for a consultant (SalaryStructure::suits()).
     */
    private static function structure(): Select
    {
        $options = fn (Get $get, ?Model $record): array => SalaryStructure::query()
            ->where(fn ($query) => $query->where('is_active', true)->when($record instanceof Offer ? $record->salary_structure_id : null, fn ($query, int $chosen) => $query->orWhere('id', $chosen)))
            ->orderBy('name')
            ->get()
            ->filter(fn (SalaryStructure $structure): bool => $structure->suits(self::position($get, $record)->employmentType))
            ->mapWithKeys(fn (SalaryStructure $structure): array => [$structure->id => $structure->name.($structure->is_active ? '' : ' (not in use any more)')])
            ->all();
        $isConsultant = fn (Get $get, ?Model $record): bool => self::position($get, $record)->employmentType === EmploymentType::Consultant->value;

        return Select::make('salary_structure_id')
            ->label('Salary structure')
            ->options($options)
            ->placeholder(fn (Get $get, ?Model $record): string => ($automatic = SalaryStructure::for(self::position($get, $record))) !== null ? "Automatic: {$automatic->name}" : 'Choose')
            ->helperText(function (Get $get, ?Model $record) use ($options, $isConsultant): string {
                if ($isConsultant($get, $record) && $options($get, $record) === []) {
                    return OfferSalary::NO_CONSULTANT_STRUCTURE;
                }

                $chosen = filled($get('salary_structure_id')) && array_key_exists((int) $get('salary_structure_id'), $options($get, $record)) ? SalaryStructure::query()->find($get('salary_structure_id')) : null;
                $inUse = $chosen ?? SalaryStructure::for(self::position($get, $record));

                return ($inUse !== null ? "{$inUse->pay_basis->label()}. " : '')
                    .($isConsultant($get, $record) ? 'Only the structures made for consultants are listed. ' : '')
                    .'The structure for this position is taken by itself. Choose another only for this person. HumIQ gets the structure linked to it.';
            })
            ->visible(fn (Get $get, ?Model $record): bool => count($options($get, $record)) > 1 || filled($get('salary_structure_id')) || SalaryStructure::for(self::position($get, $record)) === null)
            ->required(fn (Get $get, ?Model $record): bool => $isConsultant($get, $record) && SalaryStructure::for(self::position($get, $record)) === null)
            ->validationMessages(['required' => 'Choose the consultant\'s salary structure.'])
            ->live();
    }

    /**
     * One field for every component any structure leaves open; those of the structure in use are shown.
     *
     * @param  Closure(Get, ?Model): array{structure: SalaryStructure|null, breakup: SalaryBreakup|null}  $now
     */
    private static function amounts(Closure $now): Fieldset
    {
        $keys = SalaryStructure::query()->where('is_active', true)->get()
            ->flatMap(fn (SalaryStructure $structure): array => array_keys(self::editable($structure)))
            ->unique()->values()->all();

        return Fieldset::make('Amounts for this person')
            ->columns(1)
            ->visible(fn (Get $get, ?Model $record): bool => self::editable($now($get, $record)['structure']) !== [])
            ->schema(array_map(fn (string $key): AmountInput => AmountInput::make("salary_options.amounts.{$key}")
                ->label(fn (Get $get, ?Model $record): string => self::editable($now($get, $record)['structure'])[$key] ?? $key)
                ->prefix(fn (Get $get, ?Model $record): ?string => self::isFigure($now($get, $record)['structure'], $key) ? null : ClientCurrency::symbol())
                ->placeholder(fn (Get $get, ?Model $record): string => self::usualAmount($now($get, $record), $key))
                ->minValue(0)
                // Without it the CTC would be short. A released offer that stays as it is needs nothing typed again.
                ->required(fn (Get $get, ?Model $record): bool => ! $now($get, $record)['stays'] && self::isLeftOpen($now($get, $record)['structure'], $key))
                ->live(onBlur: true)
                ->visible(fn (Get $get, ?Model $record): bool => isset(self::editable($now($get, $record)['structure'])[$key])), $keys));
    }

    /**
     * @param  Closure(Get, ?Model): array{structure: SalaryStructure|null, breakup: SalaryBreakup|null, location: Location|null, on: string}  $now
     */
    private static function statutoryItems(Closure $now): Fieldset
    {
        return Fieldset::make('Statutory items for this person')
            ->columns(1)
            ->visible(fn (Get $get, ?Model $record): bool => self::hasStatutoryChoices($now($get, $record), $get))
            ->schema([
                ...array_map(fn (StatutoryItem $item): Toggle => Toggle::make("salary_options.given.{$item->value}")
                    ->label($item->label())
                    ->default(true)
                    ->helperText(fn (Get $get, ?Model $record): ?string => self::notDueFrom($item, $now($get, $record)))
                    // Only what is left out is kept; a switch without a value would read as off.
                    ->formatStateUsing(fn (bool $state, ?Model $record): bool => $record instanceof Offer ? $record->salary_options['given'][$item->value] ?? true : $state)
                    ->live()
                    ->visible(fn (Get $get, ?Model $record): bool => self::canBeLeftOut($item, $now($get, $record), $get)), StatutoryItem::cases()),
                Checkbox::make('salary_options.woman')
                    ->label(fn (Get $get, ?Model $record): string => 'A woman: no professional tax up to '.SalaryBreakupLines::money(self::womenPayNothingUpTo($now($get, $record), $get) ?? 0).' a month')
                    ->live()
                    ->visible(fn (Get $get, ?Model $record): bool => self::womenPayNothingUpTo($now($get, $record), $get) !== null),
                Checkbox::make('salary_options.above_exempt_age')
                    ->label(fn (Get $get, ?Model $record): string => 'Older than '.(int) (self::exemptAge($now($get, $record), $get) ?? 0).': no professional tax on this pay')
                    ->live()
                    ->visible(fn (Get $get, ?Model $record): bool => self::exemptAge($now($get, $record), $get) !== null),
                Checkbox::make('salary_options.with_disability')
                    ->label('A person with a disability: ESI applies up to a higher pay')
                    ->live()
                    ->visible(fn (Get $get, ?Model $record): bool => self::disabilityMatters($now($get, $record), $get)),
            ]);
    }

    /**
     * @param  array{structure: SalaryStructure|null, breakup: SalaryBreakup|null, location: Location|null, on: string}  $now
     */
    private static function hasChoices(array $now, Get $get): bool
    {
        return SalaryStructure::query()->where('is_active', true)->count() > 1
            || $now['structure'] === null
            || filled($get('salary_structure_id'))
            || self::editable($now['structure']) !== []
            || self::hasStatutoryChoices($now, $get);
    }

    /**
     * @param  array{structure: SalaryStructure|null, breakup: SalaryBreakup|null, location: Location|null, on: string}  $now
     */
    private static function hasStatutoryChoices(array $now, Get $get): bool
    {
        return array_any(StatutoryItem::cases(), fn (StatutoryItem $item): bool => self::canBeLeftOut($item, $now, $get))
            || self::womenPayNothingUpTo($now, $get) !== null
            || self::exemptAge($now, $get) !== null
            || self::disabilityMatters($now, $get);
    }

    /**
     * An item the structure lets a recruiter leave out, once it plays a part for this person or was left out already.
     *
     * @param  array{structure: SalaryStructure|null, breakup: SalaryBreakup|null, location: Location|null, on: string}  $now
     */
    private static function canBeLeftOut(StatutoryItem $item, array $now, Get $get): bool
    {
        $rule = $now['structure']->statutory[$item->value] ?? [];

        if (! ($rule['on'] ?? false) || ! ($rule['optional'] ?? false)) {
            return false;
        }

        $rows = match ($item) {
            StatutoryItem::ProvidentFund => ['pf_employee', 'pf_employer'],
            StatutoryItem::StateInsurance => ['esi_employee', 'esi_employer'],
            StatutoryItem::Gratuity => ['gratuity'],
            StatutoryItem::StatutoryBonus => ['bonus'],
            StatutoryItem::ProfessionalTax => ['pt'],
            StatutoryItem::LabourWelfareFund => ['lwf_employee', 'lwf_employer'],
        };

        return self::isLeftOut($item, $get) || array_any($rows, fn (string $row): bool => $now['breakup']?->row($row) !== null);
    }

    private static function isLeftOut(StatutoryItem $item, Get $get): bool
    {
        return ($get("salary_options.given.{$item->value}") ?? true) === false;
    }

    /**
     * Who does not owe an item of the state, as managers the labour welfare fund of most: the offer does not know, so the
     * person who makes it is told.
     *
     * @param  array{structure: SalaryStructure|null, breakup: SalaryBreakup|null, location: Location|null, on: string}  $now
     */
    private static function notDueFrom(StatutoryItem $item, array $now): ?string
    {
        $state = $item->isByState() ? IndianStates::ofLocation($now['location']) : null;

        return $state !== null ? app(StatutoryRules::class)->for($item, $state, $now['on'])?->outside : null;
    }

    /**
     * Up to what pay a woman pays no professional tax in the state of the location, where that makes a difference.
     *
     * @param  array{structure: SalaryStructure|null, breakup: SalaryBreakup|null, location: Location|null, on: string}  $now
     */
    private static function womenPayNothingUpTo(array $now, Get $get): ?float
    {
        $limit = self::professionalTax($now, $get)?->parameters['female_exempt_upto'] ?? null;

        return $limit !== null && ($get('salary_options.woman') || self::taxedWages($now['breakup']) <= $limit) ? (float) $limit : null;
    }

    /**
     * From what age somebody with this pay owes no professional tax in the state of the location, where there is one.
     *
     * @param  array{structure: SalaryStructure|null, breakup: SalaryBreakup|null, location: Location|null, on: string}  $now
     */
    private static function exemptAge(array $now, Get $get): ?float
    {
        $rule = self::professionalTax($now, $get);

        return $rule !== null && StatutoryMath::hasExemptAge(self::taxedWages($now['breakup']), $rule) ? $rule->number('exempt_above_age') : null;
    }

    /**
     * The professional tax this salary pays by, or null when there is none.
     *
     * @param  array{structure: SalaryStructure|null, breakup: SalaryBreakup|null, location: Location|null, on: string}  $now
     */
    private static function professionalTax(array $now, Get $get): ?StatutoryRule
    {
        $item = StatutoryItem::ProfessionalTax;
        $state = IndianStates::ofLocation($now['location']);

        if ($now['breakup'] === null || $state === null || ! ($now['structure']->statutory[$item->value]['on'] ?? false) || self::isLeftOut($item, $get)) {
            return null;
        }

        $rules = app(StatutoryRules::class);

        return $rules->levies($item, $state, $now['on']) ? $rules->for($item, $state, $now['on']) : null;
    }

    private static function taxedWages(SalaryBreakup $breakup): float
    {
        return $breakup->taxedWages ?? $breakup->gross()['monthly'];
    }

    /**
     * @param  array{structure: SalaryStructure|null, breakup: SalaryBreakup|null, location: Location|null, on: string}  $now
     */
    private static function disabilityMatters(array $now, Get $get): bool
    {
        $item = StatutoryItem::StateInsurance;

        if ($now['breakup'] === null || ! ($now['structure']->statutory[$item->value]['on'] ?? false) || self::isLeftOut($item, $get)) {
            return false;
        }

        $rule = app(StatutoryRules::class)->for($item, null, $now['on']);

        return (bool) $get('salary_options.with_disability')
            || ($rule instanceof StatutoryRule && $now['breakup']->esiWages > $rule->number('wage_ceiling') && $now['breakup']->esiWages <= $rule->number('disability_wage_ceiling'));
    }

    /**
     * @return array<string, string> component key => name and what the amount is for
     */
    private static function editable(?SalaryStructure $structure): array
    {
        return collect($structure->components ?? [])->where('editable', true)
            ->mapWithKeys(fn (array $component): array => [$component['key'] => $component['name'].SalaryComponentType::from($component['type'])->per()])
            ->all();
    }

    /**
     * What a component comes to while nothing is typed for this person.
     *
     * @param  array{structure: SalaryStructure|null, breakup: SalaryBreakup|null, location: Location|null, on: string}  $now
     */
    private static function usualAmount(array $now, string $key): string
    {
        if (self::isFigure($now['structure'], $key)) {
            return 'Enter the figure';
        }

        if (self::component($now['structure'], $key)['calculation'] === SalaryCalculation::PerOffer->value) {
            return self::isLeftOpen($now['structure'], $key) ? 'Enter the amount' : 'None';
        }

        $row = $now['breakup']?->row($key);

        return $row !== null ? ClientCurrency::typed((float) ($row['monthly'] ?? $row['yearly'])) : 'Worked out';
    }

    /**
     * An amount the CTC is added up from, that nothing but this offer says.
     */
    private static function isLeftOpen(?SalaryStructure $structure, string $key): bool
    {
        return (bool) $structure?->addsUp() && ! self::isFigure($structure, $key) && self::component($structure, $key)['calculation'] === SalaryCalculation::PerOffer->value;
    }

    /**
     * Whether it is only read by the formulas, so no amount of money.
     */
    private static function isFigure(?SalaryStructure $structure, string $key): bool
    {
        return self::component($structure, $key)['type'] === SalaryComponentType::Input->value;
    }

    /**
     * @return array{calculation: string|null, type: string|null}
     */
    private static function component(?SalaryStructure $structure, string $key): array
    {
        return collect($structure->components ?? [])->firstWhere('key', $key) ?? ['calculation' => null, 'type' => null];
    }

    private static function position(Get $get, ?Model $record): OfferPosition
    {
        return OfferCompensationFields::position($get, $record);
    }

    /**
     * The salary with what is on the form now. Worked out once for one state of the form: many fields ask for it.
     *
     * @return array{structure: SalaryStructure|null, breakup: SalaryBreakup|null, variable: float|null, stays: bool, problem: string, location: Location|null, on: string}
     */
    private static function now(Get $get, ?Model $record, bool $revision): array
    {
        $offer = $record instanceof Offer ? $record : null;
        $placed = array_keys(OfferSalary::PLACED);
        // Not every form with these fields asks what HumIQ is told, a revision's for one: there it is what the offer has.
        $asked = $revision ? [] : array_intersect($placed, array_keys((array) $get('')));
        $terms = [...$offer?->only($placed) ?? [], ...OfferCompensationFields::positionTerms($get, $record)];

        foreach (array_diff([...OfferSalary::DEPENDS_ON, ...$asked], OfferPosition::TERMS) as $term) {
            $terms[$term] = $get($term);
        }

        // Read as a group, the amounts still have the commas they are typed with.
        $terms['salary_options'] = [
            ...(array) $terms['salary_options'],
            'amounts' => array_map(fn (mixed $typed): mixed => is_string($typed) ? str_replace(',', '', $typed) : $typed, (array) ($terms['salary_options']['amounts'] ?? [])),
        ];

        $application = OfferCompensationFields::application($get, $record);

        return once(function () use ($terms, $offer, $application, $revision): array {
            $salary = app(OfferSalary::class);
            $position = OfferPosition::forTerms($application, $terms);
            $structure = $salary->structure($terms['salary_structure_id'], $position);
            $now = [
                'structure' => $structure,
                'breakup' => null,
                'variable' => null,
                'stays' => $salary->staysAsReleased($offer, $terms),
                'problem' => $salary->structureProblem($terms['salary_structure_id'], $position)
                    ?? ($structure?->addsUp() ? 'Enter the amounts for this person to see the salary breakup. The CTC is added up from them.' : 'Enter the CTC to see the salary breakup.'),
                'location' => $position->locationId !== null ? Location::withTrashed()->find($position->locationId) : null,
                'on' => filled($terms['expected_joining_date']) ? CarbonImmutable::parse($terms['expected_joining_date'])->toDateString() : MetricPeriod::now()->toDateString(),
            ];

            try {
                $now['variable'] = $salary->variablePay($structure, $terms, $position);
                $breakup = match (true) {
                    $offer !== null && ! $offer->termsAreEditable() && ! $revision => $offer->breakup(),
                    $offer !== null && $revision => $offer->shownBreakup(SalaryBreakup::fromArray($salary->settle($terms, $application, $offer)['salary_breakup'] ?? null)),
                    default => $salary->workOut($terms, $application),
                };
            } catch (DomainException $e) {
                return [...$now, 'problem' => $e->getMessage()];
            }

            return [...$now, 'breakup' => $breakup, 'problem' => $structure === null ? 'No salary structure is set up for this position. Choose one.' : $now['problem']];
        });
    }
}
