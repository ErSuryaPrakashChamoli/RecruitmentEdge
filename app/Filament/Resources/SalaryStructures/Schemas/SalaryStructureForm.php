<?php

namespace App\Filament\Resources\SalaryStructures\Schemas;

use App\Enums\PayBasis;
use App\Enums\SalaryCalculation;
use App\Enums\SalaryComponentCategory;
use App\Enums\SalaryComponentType;
use App\Enums\SalaryCount;
use App\Enums\StatutoryItem;
use App\Filament\Support\AmountInput;
use App\Filament\Support\PositionFields;
use App\Filament\Support\SalaryBreakupPanel;
use App\Models\Location;
use App\Models\SalaryStructure;
use App\Services\ClientCurrency;
use App\Services\ClientRegion;
use App\Services\Integrations\Humiq\HumiqCatalogues;
use App\Services\Integrations\Humiq\HumiqLists;
use App\Services\Salary\IndianStates;
use App\Services\Salary\OfferSalary;
use App\Services\Salary\SalaryBreakup;
use App\Services\Salary\SalaryFormula;
use App\Services\Salary\SalaryStructureDefinition;
use App\Services\Salary\SalaryStructureHints;
use App\Services\Salary\StatutoryRule;
use App\Services\Salary\StatutoryRules;
use BackedEnum;
use Closure;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;

class SalaryStructureForm
{
    private const string EMPTY = 'empty';

    private const string COPY = 'copy:';

    /** A yearly CTC is given and split. */
    private const string SPLIT = 'ctc';

    /** Amounts are given and the CTC is their sum. */
    private const string ADD_UP = 'components';

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make('Structure')
                    ->columns(['default' => 1, 'md' => 2])
                    ->schema([
                        TextInput::make('name')
                            ->required()
                            ->maxLength(255)
                            ->scopedUnique(ignoreRecord: true)
                            ->placeholder('e.g. Standard, Sales, Interns'),
                        Select::make('start_from')
                            ->label('Start from')
                            ->options(self::startingPoints(...))
                            ->helperText('Fills in the components and statutory items below. Change anything you like.')
                            ->visibleOn('create')
                            ->dehydrated(false)
                            ->live()
                            ->afterStateUpdated(function (?string $state, Set $set): void {
                                $start = self::startingPoint((string) $state);

                                if ($start !== null) {
                                    $set('pay_basis', ($start['pay_basis'] ?? PayBasis::Fixed)->value);
                                    $set('components', SalaryStructureDefinition::forForm($start['components']));
                                    $set('ctc_mode', $start['components'] !== [] && SalaryStructureDefinition::addsUp($start['components']) ? self::ADD_UP : self::SPLIT);
                                    $set('statutory', self::statutoryForForm($start['statutory']));

                                    // A consultants' starting point is offered to consultants alone (owner, 2026-12-25).
                                    if (isset($start['applies_to']['employment_types'])) {
                                        $set('applies_to.employment_types', $start['applies_to']['employment_types']);
                                    }
                                }
                            }),
                        Radio::make('pay_basis')
                            ->label('Pay')
                            ->options(PayBasis::options())
                            ->descriptions(PayBasis::descriptions())
                            ->default(PayBasis::Fixed->value)
                            ->helperText('What the letter calls it. The components below decide the amounts.')
                            ->required(),
                        Toggle::make('is_default')
                            ->label('Default structure')
                            ->helperText('For every offer whose position has no structure of its own. Only one can be the default.'),
                        Toggle::make('is_active')
                            ->label('In use')
                            ->default(true)
                            ->helperText('Switch off to stop offering it. Offers already released keep their breakup.'),
                    ]),
                PositionFields::section('Who gets this structure', 'structure'),
                Section::make('What the salary is made of')
                    ->description(fn (Get $get): string => 'Add the components you pay, say what each one counts as, and set its percentage or amount. Amounts are per month, variable pay is per year. '
                        .(self::addsUp($get('ctc_mode')) ? 'Amounts that differ for each person are typed on the offer, and the CTC is the sum of all its parts.' : 'One component takes the rest of the CTC, so that the parts add up.')
                        .(ClientRegion::isIndia() ? ' Basic and dearness allowance count in full for PF, ESI and gratuity. PF, ESI, gratuity and the yearly statutory bonus are not components: switch them on under Statutory items below.' : ''))
                    ->schema([
                        Radio::make('ctc_mode')
                            ->label('How an offer is made')
                            ->options([
                                self::SPLIT => 'I give a yearly CTC, and this structure splits it',
                                self::ADD_UP => 'I give an amount for each component, and the CTC is added up',
                            ])
                            ->formatStateUsing(fn (?SalaryStructure $record): string => $record?->addsUp() ? self::ADD_UP : self::SPLIT)
                            ->dehydrated(false)
                            ->required()
                            ->live()
                            ->afterStateUpdated(fn (?string $state, Get $get, Set $set) => $set('components', self::switched((array) $get('components'), self::addsUp($state)))),
                        self::components(),
                    ]),
                Section::make('Statutory items')
                    ->description('Rates, limits and state amounts come from the Statutory Rules page. The state is the one of the work location. A state without professional tax or a welfare fund is left out by itself.')
                    ->visible(fn (): bool => ClientRegion::isIndia())
                    ->columns(['default' => 1, 'lg' => 2])
                    ->schema([
                        ...array_map(self::statutoryItem(...), StatutoryItem::cases()),
                        Fieldset::make('Income tax')
                            ->columns(1)
                            ->columnSpan(1)
                            ->schema([
                                Toggle::make('statutory.'.StatutoryRules::INCOME_TAX.'.in_letter')
                                    ->label('Show the estimate in the candidate\'s letter')
                                    ->helperText('The offer screen always shows what the new tax regime comes to for a full year at this pay. What is really taken off depends on what the person declares.')
                                    ->default(false)
                                    ->live(),
                            ]),
                    ]),
                self::partOfTheCtc(),
                Section::make('Same structure in HumIQ')
                    ->description('HumIQ receives the yearly CTC and works out the payroll with its own structure. Set up the same components, percentages and choices here as there, and both come to the same salary: there the company\'s PF, the statutory bonus and variable pay are set in the salary structure, and gratuity for each company. Link the HumIQ structure, so offers made with this one go there with it.')
                    ->visible(self::isWithHumiq(...))
                    ->schema([
                        Select::make('humiq_structure_code')
                            ->label('HumIQ salary structure')
                            ->options(fn (): array => app(HumiqCatalogues::class)->lists()?->options(HumiqLists::STRUCTURE) ?? [])
                            ->searchable()
                            ->placeholder('Not linked'),
                    ]),
                Section::make('Try it')
                    ->description('See what a CTC comes to with this structure, before you save.')
                    ->columns(['default' => 1, 'md' => 3])
                    ->schema([
                        AmountInput::make('try_ctc')
                            ->label('CTC per year')
                            ->default(600000)
                            ->formatStateUsing(fn (mixed $state): mixed => $state ?? 600000)
                            ->dehydrated(false)
                            ->live(onBlur: true)
                            ->hidden(fn (Get $get): bool => self::addsUp($get('ctc_mode'))),
                        AmountInput::make('try_variable')
                            ->label('Variable pay per year')
                            ->dehydrated(false)
                            ->live(onBlur: true)
                            ->hidden(fn (Get $get): bool => collect($get('components'))->contains(fn (array $component): bool => self::value($component['type'] ?? null) === SalaryComponentType::Variable->value)),
                        Select::make('try_state')
                            ->label('State')
                            ->options(fn (): array => IndianStates::options())
                            ->searchable()
                            ->visible(fn (): bool => ClientRegion::isIndia())
                            ->dehydrated(false)
                            ->live()
                            ->formatStateUsing(fn (mixed $state): mixed => $state ?? IndianStates::ofLocation(Location::query()->where('is_active', true)->orderBy('id')->first())),
                        Grid::make(['default' => 1, 'md' => 3])
                            ->columnSpanFull()
                            ->visible(fn (Get $get): bool => self::leftOpen((array) $get('components')) !== [])
                            ->schema(fn (Get $get): array => array_map(self::toTry(...), self::leftOpen((array) $get('components')))),
                        SalaryBreakupPanel::make(fn (Get $get): ?SalaryBreakup => self::tried($get), 'Enter a CTC to see the salary breakup.'),
                    ]),
            ]);
    }

    private static function components(): Repeater
    {
        $is = fn (string $field, BackedEnum ...$values): Closure => fn (Get $get): bool => in_array(self::value($get($field)), array_map(fn (BackedEnum $value): string => (string) $value->value, $values), true);
        $isPercent = $is('calculation', ...array_filter(SalaryCalculation::cases(), fn (SalaryCalculation $way): bool => $way->isPercent()));
        $isVariable = $is('type', SalaryComponentType::Variable);
        $isEarning = $is('type', SalaryComponentType::Earning);
        $isInput = $is('type', SalaryComponentType::Input);
        $isBasic = $is('category', SalaryComponentCategory::Basic, SalaryComponentCategory::DearnessAllowance);

        return Repeater::make('components')
            ->hiddenLabel()
            ->addActionLabel('Add a component')
            ->default(fn (): array => SalaryStructureDefinition::forForm(SalaryStructureDefinition::presets()['standard']['components']))
            ->minItems(1)
            ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                try {
                    $isSplit = self::addsUp($get('ctc_mode')) || ! SalaryStructureDefinition::addsUp(SalaryStructureDefinition::components((array) $value));
                } catch (DomainException $e) {
                    // Anything else is said at the field it is about, or when the structure is saved.
                    $isSplit = $e->getMessage() !== SalaryStructureDefinition::ONE_TAKES_THE_REST;
                }

                if (! $isSplit) {
                    $fail(SalaryStructureDefinition::ONE_TAKES_THE_REST);
                }
            })
            ->reorderable()
            ->columns(['default' => 1, 'md' => 2, 'xl' => 4])
            ->itemLabel(fn (array $state): ?string => $state['name'] ?? null)
            ->schema([
                Hidden::make('key')->default(SalaryStructureDefinition::passingKey(...)),
                TextInput::make('name')
                    ->label('Component')
                    ->required()
                    ->maxLength(60)
                    ->placeholder('Pick or type a name')
                    ->datalist(self::usualNames(...))
                    ->live(onBlur: true),
                Select::make('type')
                    ->label('Kind')
                    ->options(self::options(SalaryComponentType::cases()))
                    ->default(SalaryComponentType::Earning->value)
                    ->selectablePlaceholder(false)
                    ->required()
                    ->live()
                    ->afterStateUpdated(function (mixed $state, Get $get, Set $set): void {
                        $ways = self::ways($state, $get('../../ctc_mode'));

                        if (! array_key_exists(self::value($get('calculation')), $ways)) {
                            $set('calculation', isset($ways[SalaryCalculation::Fixed->value]) ? SalaryCalculation::Fixed->value : array_key_first($ways));
                        }

                        $set('not_for', array_values(array_intersect((array) $get('not_for'), array_keys(self::counts($state)))));
                    }),
                Select::make('category')
                    ->label('Counts as')
                    ->options(self::options(SalaryComponentCategory::cases()))
                    ->default(SalaryComponentCategory::Other->value)
                    ->selectablePlaceholder(false)
                    ->required()
                    ->live()
                    ->visible($isEarning),
                Select::make('calculation')
                    ->label('Worked out as')
                    ->options(fn (Get $get): array => self::ways($get('type'), $get('../../ctc_mode')))
                    ->default(SalaryCalculation::Fixed->value)
                    ->selectablePlaceholder(false)
                    ->required()
                    ->live()
                    ->hidden($isInput),
                TextInput::make('value')
                    ->label('Percent')
                    ->numeric()
                    ->minValue(0)
                    // An allowance can be more than all of Basic, but not more than all of the CTC.
                    ->maxValue(fn (Get $get): int => SalaryCalculation::tryFrom(self::value($get('calculation')))?->isShareOfPay() ? 100 : 1000)
                    ->suffix('%')
                    ->required()
                    ->live(onBlur: true)
                    ->visible($isPercent),
                Select::make('of')
                    ->label('Percent of')
                    ->multiple()
                    ->options(fn (Get $get): array => self::otherNames((array) $get('../../components'), $get('key')))
                    ->placeholder('Choose')
                    ->required()
                    ->live()
                    ->visible($is('calculation', SalaryCalculation::PercentOfComponents)),
                AmountInput::make('value')
                    ->label(fn (Get $get): string => $isVariable($get) ? 'Amount a year' : 'Amount a month')
                    ->minValue(0)
                    ->required()
                    ->live(onBlur: true)
                    ->visible($is('calculation', SalaryCalculation::Fixed)),
                Textarea::make('formula')
                    ->rows(2)
                    ->autosize()
                    ->label(fn (Get $get): string => $isVariable($get) ? 'Formula, for the amount of a year' : 'Formula, for the amount of a month')
                    ->placeholder('e.g. if(work_city == "Mumbai", basic * 50 / 100, basic * 40 / 100)')
                    ->helperText(fn (Get $get): string => 'It can use '.collect(self::formulaNames($get))->keys()->push('what the guide lists')->join(', ', ' and ').'.')
                    ->hintAction(self::formulaGuide())
                    ->extraInputAttributes(['class' => 'font-mono', 'spellcheck' => 'false', 'autocapitalize' => 'off'])
                    ->required()
                    ->maxLength(SalaryFormula::LONGEST)
                    ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                        try {
                            SalaryFormula::check(['name' => 'Formula', 'type' => self::value($get('type')), 'formula' => $value], array_keys(self::otherKeys($get)), self::addsUp($get('../../ctc_mode')));
                        } catch (DomainException $e) {
                            $fail(Str::ucfirst(Str::after($e->getMessage(), 'Formula: ')));
                        }
                    })
                    ->live(onBlur: true)
                    ->columnSpanFull()
                    ->visible($is('calculation', SalaryCalculation::Formula)),
                AmountInput::make('minimum')
                    ->label('At least')
                    ->placeholder('No minimum')
                    ->minValue(0)
                    ->live(onBlur: true)
                    ->visible($isPercent),
                AmountInput::make('maximum')
                    ->label('At most')
                    ->placeholder('No maximum')
                    ->minValue(0)
                    ->live(onBlur: true)
                    ->visible($isPercent),
                Toggle::make('editable')
                    ->label('Can be changed on an offer')
                    ->inline(false)
                    ->hidden(fn (Get $get): bool => $isInput($get) || $is('calculation', SalaryCalculation::Balance, SalaryCalculation::PerOffer)($get)),
                Toggle::make('pf_wages')
                    ->label('Counts in full for PF')
                    ->inline(false)
                    ->live()
                    ->visible(fn (Get $get): bool => ClientRegion::isIndia() && $isEarning($get) && ! $isBasic($get)),
                Select::make('not_for')
                    ->label('Does not count for')
                    ->multiple()
                    ->options(fn (Get $get): array => self::counts($get('type')))
                    ->placeholder('Counts for all of them')
                    ->live()
                    ->afterStateUpdated(fn (?array $state, ?array $old, Get $get, Set $set) => $set('not_for', self::withWhatFollows((array) $state, (array) $old, $get('type'))))
                    ->columnSpan(['default' => 1, 'md' => 2])
                    ->visible(fn (Get $get): bool => self::counts($get('type')) !== []),
            ]);
    }

    /**
     * What a new structure can begin with: one of the usual ones, nothing at all, or a copy of one the client has.
     *
     * @return array<string, array<string, string>>
     */
    private static function startingPoints(): array
    {
        return array_filter([
            'New' => [...array_map(fn (array $preset): string => $preset['label'], SalaryStructureDefinition::presets()), self::EMPTY => 'An empty list'],
            'Copy of' => SalaryStructure::query()->orderBy('name')->get()->mapWithKeys(fn (SalaryStructure $structure): array => [self::COPY.$structure->id => $structure->name])->all(),
        ]);
    }

    /**
     * @return array{components: array<int, array<string, mixed>>, statutory: array<string, array<string, mixed>>, pay_basis?: PayBasis, applies_to?: array<string, list<string>>}|null
     */
    private static function startingPoint(string $chosen): ?array
    {
        if (str_starts_with($chosen, self::COPY)) {
            $structure = SalaryStructure::query()->find(Str::after($chosen, self::COPY));

            return $structure !== null ? ['components' => $structure->components, 'statutory' => $structure->statutory, 'pay_basis' => $structure->pay_basis] : null;
        }

        return $chosen === self::EMPTY ? ['components' => [], 'statutory' => []] : SalaryStructureDefinition::presets()[$chosen] ?? null;
    }

    /**
     * The statutory items as the fields hold them: a choice between 1 and 0 cannot show a false.
     *
     * @param  array<string, array<string, mixed>>  $statutory
     * @return array<string, array<string, mixed>>
     */
    private static function statutoryForForm(array $statutory): array
    {
        return array_map(
            fn (array $item): array => array_replace($item, array_map(intval(...), array_intersect_key($item, ['in_ctc' => true, 'charges_in_ctc' => true]))),
            SalaryStructureDefinition::statutory($statutory),
        );
    }

    /**
     * Names to pick from; any other can be typed.
     *
     * @return array<int, string>
     */
    private static function usualNames(): array
    {
        return [
            'Basic', ...(ClientRegion::isIndia() ? ['Dearness allowance (DA)', 'House rent allowance (HRA)', 'Leave travel allowance (LTA)'] : ['Housing allowance']),
            'Conveyance allowance', 'Medical allowance', 'Special allowance', 'Food allowance', 'Telephone and internet', 'Performance bonus', 'Sales incentive', 'Medical insurance',
        ];
    }

    /**
     * What a kind of component counts for until the administrator leaves it out.
     *
     * @return array<string, string>
     */
    private static function counts(mixed $type): array
    {
        return self::options(SalaryCount::for(self::kind($type), ClientRegion::isIndia()));
    }

    /**
     * What goes with something newly left out, as in HumIQ: professional tax and the welfare fund go by the gross pay, and the
     * ESI limit by what ESI is paid on. It is only filled in, so each can be taken out of the list again.
     *
     * @param  array<int, string>  $chosen
     * @param  array<int, string>  $before
     * @return array<int, string>
     */
    private static function withWhatFollows(array $chosen, array $before, mixed $type): array
    {
        $new = array_diff($chosen, $before);
        $follows = [
            ...(in_array(SalaryCount::Gross->value, $new, true) ? [SalaryCount::ProfessionalTax->value, SalaryCount::LabourWelfareFund->value] : []),
            ...(in_array(SalaryCount::InsuranceContributions->value, $new, true) ? [SalaryCount::InsuranceLimit->value] : []),
        ];

        return array_values(array_unique([...$chosen, ...array_intersect($follows, array_keys(self::counts($type)))]));
    }

    /**
     * The other components on the form, to take a percentage of.
     *
     * @param  array<int|string, array<string, mixed>>  $components
     * @return array<string, string>
     */
    private static function otherNames(array $components, ?string $except): array
    {
        return collect($components)
            ->filter(fn (array $component): bool => self::kind($component['type'] ?? null) !== SalaryComponentType::Variable && filled($component['name'] ?? null) && filled($component['key'] ?? null) && $component['key'] !== $except)
            ->pluck('name', 'key')
            ->all();
    }

    /**
     * @return array<string, string>
     */
    private static function ways(mixed $type, mixed $mode): array
    {
        return self::options(SalaryCalculation::for(self::kind($type), self::addsUp($mode)));
    }

    private static function kind(mixed $type): SalaryComponentType
    {
        return SalaryComponentType::tryFrom(self::value($type)) ?? SalaryComponentType::Earning;
    }

    private static function addsUp(mixed $mode): bool
    {
        return $mode === self::ADD_UP;
    }

    /**
     * The components after the administrator changed how an offer is made: what was taken from the CTC is typed on each
     * offer, and the other way round the last one paid every month takes the rest of the CTC.
     *
     * @param  array<int|string, array<string, mixed>>  $components
     * @return array<int|string, array<string, mixed>>
     */
    private static function switched(array $components, bool $addsUp): array
    {
        if ($addsUp) {
            return array_map(fn (array $component): array => SalaryCalculation::tryFrom(self::value($component['calculation'] ?? null))?->needsTheCtc(self::kind($component['type'] ?? null))
                ? [...$component, 'calculation' => SalaryCalculation::PerOffer->value]
                : $component, $components);
        }

        $last = array_key_last(array_filter($components, fn (array $component): bool => self::kind($component['type'] ?? null) === SalaryComponentType::Earning && ! in_array(SalaryCount::Ctc->value, (array) ($component['not_for'] ?? []), true)));

        if ($last !== null && SalaryStructureDefinition::addsUp($components)) {
            $components[$last]['calculation'] = SalaryCalculation::Balance->value;
        }

        return $components;
    }

    /**
     * The components as a formula of the one being edited can name them.
     *
     * @return array<string, string> key => name
     */
    private static function otherKeys(Get $get): array
    {
        return SalaryStructureDefinition::formulaNames((array) $get('../../components'));
    }

    /**
     * The names to show under a formula: the pay figures and the other components.
     *
     * @return array<string, string> name => what it is
     */
    private static function formulaNames(Get $get): array
    {
        $pay = array_map(fn (array $entry): string => $entry[0], self::payNames($get));
        $others = self::kind($get('type')) === SalaryComponentType::Variable ? [] : array_filter(self::otherKeys($get), fn (string $name): bool => $name !== Str::squish((string) $get('name')));

        return [...$others, ...$pay];
    }

    /**
     * The pay figures known when the component being edited is worked out.
     *
     * @return array<string, array{0: string, 1: string}> SalaryFormula::PAY
     */
    private static function payNames(Get $get): array
    {
        return array_intersect_key(SalaryFormula::PAY, array_flip(SalaryFormula::payFor(self::kind($get('type')), self::addsUp($get('../../ctc_mode')))));
    }

    private static function formulaGuide(): Action
    {
        return Action::make('formulaGuide')
            ->label('How to write a formula')
            ->icon('heroicon-o-question-mark-circle')
            ->modalHeading('How to write a formula')
            ->modalWidth(Width::ThreeExtraLarge)
            ->modalContent(fn (Get $get): View => view('filament.salary.formula-guide', [
                'components' => self::kind($get('type')) === SalaryComponentType::Variable ? [] : self::otherKeys($get),
                'pay' => self::payNames($get),
            ]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }

    /**
     * The components whose amount is typed on each offer, to try the structure with.
     *
     * @param  array<int|string, array<string, mixed>>  $components
     * @return list<array<string, mixed>>
     */
    private static function leftOpen(array $components): array
    {
        return collect($components)
            ->filter(fn (array $component): bool => (self::value($component['calculation'] ?? null) === SalaryCalculation::PerOffer->value || self::kind($component['type'] ?? null) === SalaryComponentType::Input) && filled($component['name'] ?? null) && filled($component['key'] ?? null))
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $component
     */
    private static function toTry(array $component): AmountInput
    {
        $kind = self::kind($component['type'] ?? null);
        $isFigure = $kind === SalaryComponentType::Input;

        return AmountInput::make("try_amounts.{$component['key']}")
            ->label($component['name'].$kind->per())
            ->prefix($isFigure ? null : ClientCurrency::symbol())
            ->placeholder($isFigure ? 'A figure to try' : 'An amount to try')
            ->minValue(0)
            ->dehydrated(false)
            ->live(onBlur: true);
    }

    /**
     * Whether HumIQ has told us its salary structures, so that one can be the same as this.
     */
    private static function isWithHumiq(): bool
    {
        return (app(HumiqCatalogues::class)->lists()?->entries(HumiqLists::STRUCTURE) ?? []) !== [];
    }

    /**
     * The parts the administrator puts in the CTC or over it (owner, 2026-12-21); the rest is said, not asked.
     */
    private static function partOfTheCtc(): Section
    {
        $isIndia = fn (): bool => ClientRegion::isIndia();
        $choice = fn (string $item, string $outside, bool $isInside = false, string $field = 'in_ctc'): Radio => Radio::make("statutory.{$item}.{$field}")
            ->boolean('Part of the CTC', $outside)
            // A structure saved before there was a choice has none.
            ->formatStateUsing(fn (mixed $state): int => (int) ($state ?? $isInside))
            ->required()
            ->live();
        $statutory = fn (StatutoryItem $item): Radio => $choice($item->value, 'Over the CTC', $item->isInsideCtc([]))
            ->label($item->label())
            ->visible(fn (Get $get): bool => $isIndia() && (bool) $get("statutory.{$item->value}.on"));

        return Section::make('Part of the CTC, or not')
            ->description(fn (): ?string => $isIndia() ? 'ESI, professional tax and the labour welfare fund are always part of the CTC: the company\'s share and the employee\'s. PF, gratuity and the statutory bonus are asked for here once they are switched on above.' : null)
            ->columns(['default' => 1, 'md' => 2])
            ->schema([
                $statutory(StatutoryItem::ProvidentFund)
                    ->label('Company\'s PF')
                    ->descriptions([1 => 'Its share comes out of the CTC. The administration and insurance charges are asked for below.', 0 => 'The company pays its share and the administration and insurance charges on top of the CTC, so the monthly pay is higher. The employee\'s own share is taken off the pay either way.']),
                // Owner, 2026-12-22, as HumIQ's structure builder asks it: only where the company's PF is part of the CTC; over it, they go with it.
                $choice(StatutoryItem::ProvidentFund->value, 'Over the CTC', SalaryStructureDefinition::chargesAreInsideCtc([]), 'charges_in_ctc')
                    ->label('PF administration and insurance charges')
                    ->visible(fn (Get $get): bool => $isIndia() && (bool) $get('statutory.pf.on') && (bool) (int) $get('statutory.pf.in_ctc'))
                    ->descriptions([1 => 'They come out of the CTC, so the monthly pay is less by them.', 0 => 'The company pays them on top of the CTC.']),
                $statutory(StatutoryItem::Gratuity)
                    ->descriptions([1 => 'It comes out of the CTC, so the monthly pay is less by it.', 0 => 'The company pays it on top of the CTC.']),
                $statutory(StatutoryItem::StatutoryBonus)
                    ->descriptions([1 => 'It is set aside out of the CTC, so the monthly pay is less by it, and paid once a year.', 0 => 'The company pays it once a year, on top of the CTC.']),
                $choice(SalaryStructureDefinition::VARIABLE_PAY, 'Outside the CTC')
                    ->label('Variable pay')
                    ->descriptions([1 => 'The monthly pay is the CTC less the variable pay.', 0 => 'The whole CTC is paid every month, and the variable pay comes on top of it.']),
            ]);
    }

    private static function statutoryItem(StatutoryItem $item): Fieldset
    {
        $path = "statutory.{$item->value}";
        $on = fn (Get $get): bool => (bool) $get("{$path}.on");
        $standard = SalaryStructureDefinition::statutory(SalaryStructureDefinition::presets()['standard']['statutory'])[$item->value];

        return Fieldset::make($item->label())
            ->columns(['default' => 1, 'md' => 2])
            ->columnSpan(1)
            ->schema([
                Toggle::make("{$path}.on")
                    ->label('Given')
                    ->helperText(self::explanation($item))
                    ->default($standard['on'])
                    ->live(),
                Toggle::make("{$path}.optional")
                    ->label('Can be left out on an offer')
                    ->default($standard['optional'])
                    ->live()
                    ->visible($on),
                ...($item === StatutoryItem::ProvidentFund ? [
                    Select::make("{$path}.basis")
                        ->label('PF is worked out on')
                        ->options(['ceiling' => 'Wages up to the legal limit', 'actual' => 'All wages, also above the limit'])
                        ->default($standard['basis'])
                        ->selectablePlaceholder(false)
                        ->live()
                        ->visible($on),
                ] : []),
                ...($item === StatutoryItem::StatutoryBonus ? [
                    TextInput::make("{$path}.percent")
                        ->label('Percent the company pays')
                        ->numeric()
                        ->suffix('%')
                        ->placeholder(fn (): string => 'The least: '.round(self::bonusRule()?->number('minimum_rate') * 100, 2))
                        ->helperText(fn (): ?string => self::isWithHumiq() ? 'HumIQ has one percentage for the whole company, under Setup centre, Payroll. Enter the same there.' : null)
                        ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                            $rule = self::bonusRule();

                            if ($rule !== null && is_numeric($value) && ! in_array(round((float) $value, 2), [$least = round($rule->number('minimum_rate') * 100, 2), $most = round($rule->number('maximum_rate') * 100, 2)], true) && ($value < $least || $value > $most)) {
                                $fail("The law allows a bonus of {$least}% to {$most}%.");
                            }
                        })
                        ->live(onBlur: true)
                        ->visible($on),
                ] : []),
            ]);
    }

    private static function bonusRule(): ?StatutoryRule
    {
        return app(StatutoryRules::class)->for(StatutoryItem::StatutoryBonus);
    }

    private static function explanation(StatutoryItem $item): string
    {
        return match ($item) {
            StatutoryItem::ProvidentFund => 'All over India. The company and the employee each pay a share, and the company pays the administration and insurance charges.',
            StatutoryItem::StateInsurance => 'All over India, up to a limit of wages. Above it nothing is taken.',
            StatutoryItem::Gratuity => 'All over India. Set aside monthly, paid on leaving.',
            StatutoryItem::StatutoryBonus => 'All over India, up to a limit of wages. Paid once a year. For a part paid with the monthly pay add a component that counts as statutory bonus: it is taken off this.',
            StatutoryItem::ProfessionalTax => 'By state. Taken off the pay.',
            StatutoryItem::LabourWelfareFund => 'By state. The company and the employee each pay a share.',
        };
    }

    /**
     * The breakup of the CTC or the amounts tried, with the structure as it stands on the form.
     */
    private static function tried(Get $get): ?SalaryBreakup
    {
        $addsUp = self::addsUp($get('ctc_mode'));
        $ctc = $addsUp ? 0 : $get('try_ctc');

        if (! $addsUp && (! is_numeric($ctc) || $ctc <= 0)) {
            return null;
        }

        $onTheForm = array_values((array) $get('components'));

        if (! $addsUp && SalaryStructureDefinition::addsUp($onTheForm)) {
            throw new DomainException(SalaryStructureDefinition::ONE_TAKES_THE_REST);
        }

        $structure = (new SalaryStructure)->forceFill([
            'components' => SalaryStructureDefinition::components($onTheForm),
            'statutory' => SalaryStructureDefinition::statutory($get('statutory')),
        ]);

        // A new component goes by a passing key on the form.
        $amounts = [];

        foreach ($structure->components as $place => $component) {
            $amounts[$component['key']] = $get('try_amounts.'.($onTheForm[$place]['key'] ?? $component['key']));
        }

        $variable = $get('try_variable');
        $location = (new Location)->forceFill(['state' => IndianStates::name($get('try_state'))]);

        $breakup = app(OfferSalary::class)->withStructure($structure, (float) $ctc, is_numeric($variable) ? (float) $variable : 0.0, ['amounts' => $amounts], $location, null);

        return $breakup->withWarnings(SalaryStructureHints::of($structure->components, $breakup));
    }

    /**
     * @param  array<int, SalaryComponentType|SalaryComponentCategory|SalaryCalculation|SalaryCount>  $cases
     * @return array<string, string>
     */
    private static function options(array $cases): array
    {
        return collect($cases)->mapWithKeys(fn (SalaryComponentType|SalaryComponentCategory|SalaryCalculation|SalaryCount $case): array => [$case->value => $case->label()])->all();
    }

    private static function value(mixed $state): string
    {
        return (string) ($state instanceof BackedEnum ? $state->value : $state);
    }
}
