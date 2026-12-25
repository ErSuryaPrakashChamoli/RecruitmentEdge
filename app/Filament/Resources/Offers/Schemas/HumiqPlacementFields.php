<?php

namespace App\Filament\Resources\Offers\Schemas;

use App\Enums\OfferLetterType;
use App\Filament\Resources\CandidateApplications\Schemas\ApplicationPicker;
use App\Models\CandidateApplication;
use App\Models\CandidateJoining;
use App\Models\Offer;
use App\Services\Integrations\Humiq\HumiqCatalogues;
use App\Services\Integrations\Humiq\HumiqHandovers;
use App\Services\Integrations\Humiq\HumiqLists;
use App\Services\Integrations\Humiq\HumiqPlacement;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Model;

/**
 * What HumIQ needs to work out this person's salary, chosen from HumIQ's own lists: the company (when there is more than
 * one), grade, level and salary structure — and, in the hand-over window, the HumIQ record of an RMS value HumIQ does not
 * know. Used on the offer form (record: the offer, or none yet) and in the hand-over window (record: the joining). Shown
 * only once HumIQ has given its lists.
 */
class HumiqPlacementFields
{
    public static function available(): bool
    {
        return app(HumiqCatalogues::class)->lists() !== null;
    }

    /**
     * @param  bool  $matching  also ask for the HumIQ record of each RMS value HumIQ does not know (hand-over window)
     * @param  bool  $withCompany  the offer form asks for the company with the letter instead (company())
     * @param  bool  $withStructure  the offer form chooses the RMS salary structure alone, and HumIQ's follows from it
     *                               (owner, 2026-12-25: one place to choose it); the hand-over window still asks for it
     * @return array<int, Select|TextEntry>
     */
    public static function make(bool $matching = false, bool $withCompany = true, bool $withStructure = true): array
    {
        return [
            // First, because every other list depends on it.
            ...($withCompany ? [self::select('humiq_company_code', 'company')
                ->visible(fn (): bool => count(self::lists()?->entries('company') ?? []) > 1)
                ->helperText(fn (Get $get, ?Model $record): ?string => blank($get('humiq_company_code')) && isset(self::placement($get, $record)->codes['company']) ? 'Named like your organisation. Choose another if this person joins there.' : null)
                ->required(fn (Get $get, ?Model $record): bool => $record instanceof CandidateJoining && ! isset(self::placement($get, $record)->codes['company']))] : []),
            ...($matching ? self::matches() : []),
            self::select('humiq_grade_code', 'grade')
                ->placeholder('Not set')
                ->required(fn (Get $get, ?Model $record): bool => self::needed('grade', $get, $record)),
            self::select('humiq_level_code', 'level')
                ->placeholder('Not set')
                ->required(fn (Get $get, ?Model $record): bool => self::needed('level', $get, $record)),
            ...($matching ? array_map(fn (string $list, Select $select): Select => $select->required(fn (Get $get, ?Model $record): bool => self::needed($list, $get, $record)), array_keys(HumiqLists::ON_JOINING), self::onJoining()) : []),
            ...($withStructure ? [self::structure()] : []),
            TextEntry::make('humiq_receives')
                ->label('What HumIQ receives')
                ->columnSpanFull()
                ->listWithLineBreaks()
                ->bulleted()
                ->state(fn (Get $get, ?Model $record): array => self::placement($get, $record)?->summary() ?? [])
                ->placeholder('Choose the application first.'),
        ];
    }

    /**
     * HumIQ's salary structure, chosen in the hand-over window where the RMS structure links none that applies.
     */
    private static function structure(): Select
    {
        return self::select('humiq_structure_code', HumiqLists::STRUCTURE)
            ->visible(fn (): bool => (self::lists()?->entries(HumiqLists::STRUCTURE) ?? []) !== [])
            ->options(fn (Get $get, ?Model $record): array => self::placement($get, $record)->structures ?? [])
            ->helperText(fn (Get $get, ?Model $record): string => ($placement = self::placement($get, $record))?->structureProblem()
                ?? $placement?->structureNote()
                ?? 'HumIQ splits the yearly CTC with this structure. Only those that apply to this person on the joining date are listed.')
            ->required(fn (Get $get, ?Model $record): bool => $record instanceof CandidateJoining && ($placement = self::placement($get, $record)) !== null && count($placement->structures) > 1 && $placement->structure === null);
    }

    /**
     * The company the person joins and the letter is issued by, on the offer form: chosen from HumIQ's companies, the
     * letter's usual one or the only one to begin with (owner, 2026-12-23: each letter type has its own company).
     */
    public static function company(): Select
    {
        return self::select('humiq_company_code', 'company')
            ->label('Company')
            ->placeholder('Choose')
            ->default(fn (): ?string => count($companies = self::lists()?->entries('company') ?? []) === 1 ? (string) $companies[0]['code'] : null)
            // An offer made before the company was asked starts from the one HumIQ would have taken.
            ->formatStateUsing(function (?string $state, ?Model $record): ?string {
                $lists = self::lists();

                return match (true) {
                    $lists === null => null,
                    $lists->entry('company', $state) !== null => $state,
                    $record instanceof Offer => HumiqPlacement::of($record, $lists)->codes['company'] ?? null,
                    default => null,
                };
            })
            ->helperText('The letter carries its legal name, and HumIQ adds the person to it.')
            ->required();
    }

    /**
     * What HumIQ keeps of an employee and RMS has no field for (category, team, cost centre …), chosen on the offer before
     * it is made: whatever HumIQ asks for at the hand-over must be chosen, until the offer is accepted and these are the
     * joining's to change.
     *
     * @return array<int, Select>
     */
    public static function onOffer(): array
    {
        return array_map(fn (string $list, Select $select): Select => $select->required(fn (Get $get, ?Model $record): bool => ! ($record instanceof Offer && $record->joining()->exists())
            && in_array($list, app(HumiqHandovers::class)->required(), true)
            && (self::lists()?->entries($list, self::placement($get, $record)->codes['company'] ?? null) ?? []) !== []), array_keys(HumiqLists::ON_JOINING), self::onJoining());
    }

    /**
     * The same choices on the onboarding details page, where a half-filled record may be saved: nothing is compulsory, and
     * the salary structure is left to the hand-over.
     *
     * @return array<int, Select>
     */
    public static function employment(): array
    {
        return [
            self::select('humiq_company_code', 'company')
                ->visible(fn (): bool => count(self::lists()?->entries('company') ?? []) > 1),
            self::select('humiq_grade_code', 'grade'),
            self::select('humiq_level_code', 'level'),
            ...self::onJoining(),
            ...array_map(fn (Select $match): Select => $match->required(false), self::matches()),
        ];
    }

    /**
     * Whether a hand-over waits for this detail (HumiqPlacement::missing()), so the window asks for it before it is approved.
     */
    private static function needed(string $list, Get $get, ?Model $record): bool
    {
        return $record instanceof CandidateJoining && in_array($list, app(HumiqHandovers::class)->required(), true)
            && (self::lists()?->entries($list, self::placement($get, $record)->codes['company'] ?? null) ?? []) !== [];
    }

    /**
     * What HumIQ keeps of an employee and RMS has no field for: category, team, cost centre …
     *
     * @return array<int, Select>
     */
    private static function onJoining(): array
    {
        return array_map(fn (string $list): Select => self::select("humiq_position.{$list}", $list), array_keys(HumiqLists::ON_JOINING));
    }

    /**
     * One select per RMS value of this hire HumIQ does not know; what is chosen is remembered for the next one.
     *
     * @return array<int, Select>
     */
    private static function matches(): array
    {
        return array_map(fn (string $list): Select => Select::make("matches.{$list}")
            ->label(fn (Get $get, ?Model $record): string => HumiqLists::MATCHED[$list].' "'.(self::unmatched($get, $record)[$list]['name'] ?? '').'" in HumIQ')
            ->helperText('HumIQ has no record of this name. What you choose is remembered.')
            ->options(fn (Get $get, ?Model $record): array => self::lists()?->options($list, self::placement($get, $record)->codes['company'] ?? null) ?? [])
            ->visible(fn (Get $get, ?Model $record): bool => isset(self::unmatched($get, $record)[$list]))
            ->searchable()
            ->required()
            ->live()
            ->afterStateUpdated(self::dropWhatNoLongerApplies(...)), array_keys(HumiqLists::MATCHED));
    }

    /**
     * After a change the lists depend on (company, grade, location, joining date …): a choice that no longer applies is
     * taken back, so it cannot be saved unseen.
     */
    public static function dropWhatNoLongerApplies(Get $get, Set $set, ?Model $record): void
    {
        $placement = self::placement($get, $record);

        if ($placement === null) {
            return;
        }

        foreach (array_keys(HumiqLists::MATCHED) as $list) {
            $chosen = $get("matches.{$list}");

            if (filled($chosen) && $placement->lists->entry($list, (string) $chosen, $placement->codes['company'] ?? null) === null) {
                $set("matches.{$list}", null);
            }
        }

        foreach (['grade' => 'humiq_grade_code', 'level' => 'humiq_level_code', ...array_map(fn (string $list): string => "humiq_position.{$list}", array_combine(array_keys(HumiqLists::ON_JOINING), array_keys(HumiqLists::ON_JOINING)))] as $list => $field) {
            if (isset($placement->gone[$list])) {
                $set($field, null);
            }
        }

        if (filled($get('humiq_structure_code')) && ! isset($placement->structures[$get('humiq_structure_code')])) {
            $set('humiq_structure_code', null);
        }
    }

    private static function select(string $field, string $list): Select
    {
        return Select::make($field)
            ->label(HumiqLists::LABELS[$list])
            ->options(fn (Get $get, ?Model $record): array => self::lists()?->options($list, $list === 'company' ? null : self::placement($get, $record)->codes['company'] ?? null) ?? [])
            ->visible(fn (): bool => (self::lists()?->entries($list) ?? []) !== [])
            ->placeholder(fn (Get $get, ?Model $record): string => self::placement($get, $record)?->name($list) ?? 'Choose')
            // A code HumIQ no longer offers is not offered again.
            ->formatStateUsing(fn (?string $state): ?string => self::lists()?->entry($list, $state) !== null ? $state : null)
            ->searchable()
            ->live()
            ->afterStateUpdated(self::dropWhatNoLongerApplies(...));
    }

    /**
     * This hire in HumIQ's terms with what is on the form now.
     */
    private static function placement(Get $get, ?Model $record): ?HumiqPlacement
    {
        $lists = self::lists();

        if ($lists === null) {
            return null;
        }

        return self::placementWith($lists->linking(self::chosenMatches($get, $record)), $get, $record);
    }

    /**
     * @return array<string, array{value: string, name: string}>
     */
    private static function unmatched(Get $get, ?Model $record): array
    {
        $lists = self::lists();

        return $lists !== null ? self::placementWith($lists, $get, $record)->unmatched ?? [] : [];
    }

    private static function placementWith(HumiqLists $lists, Get $get, ?Model $record): ?HumiqPlacement
    {
        $joining = $record instanceof CandidateJoining ? $record : null;
        $offer = $joining !== null ? $joining->loadMissing('offer.candidateApplication.requisition')->offer : self::offerOnForm($get, $record instanceof Offer ? $record : null);

        if ($offer === null) {
            return null;
        }

        $draft = (clone $offer)->fill(collect(Offer::HUMIQ)->map(fn (string $list, string $column): ?string => filled($get($column)) ? (string) $get($column) : null)->all());

        // The joining as it stands on the form: its shift (onboarding details page only) and HumIQ's own values.
        $draftJoining = $joining !== null ? (clone $joining)->unsetRelation('shift')->fill([
            'humiq_position' => array_filter((array) $get('humiq_position'), filled(...)),
            ...(filled($get('shift_id')) ? ['shift_id' => $get('shift_id')] : []),
        ]) : null;

        return HumiqPlacement::of($draft, $lists, $joining?->expected_doj?->toDateString(), $draftJoining);
    }

    private static function offerOnForm(Get $get, ?Offer $record): ?Offer
    {
        $needed = ['requisition.location', 'requisition.designation', 'requisition.department'];
        $applicationId = $get('candidate_application_id');
        $application = match (true) {
            $record !== null => $record->candidateApplication?->loadMissing($needed),
            filled($applicationId) => once(fn (): ?CandidateApplication => ApplicationPicker::selectableApplications()->with($needed)->find($applicationId)),
            default => null,
        };

        if ($application === null) {
            return null;
        }

        return (new Offer)->forceFill([
            'designation_id' => $get('designation_id') ?: null,
            'department_id' => $get('department_id') ?: null,
            'employment_type' => $get('employment_type') ?: null,
            'location_id' => $get('location_id') ?: null,
            'expected_joining_date' => $get('expected_joining_date') ?: null,
            'salary_structure_id' => $get('salary_structure_id') ?: null,
            'shift_id' => $get('shift_id') ?: null,
            'letter_type' => OfferLetterType::of($get('letter_type')),
            'humiq_position' => array_filter((array) $get('humiq_position'), filled(...)) ?: null,
        ])->setRelation('candidateApplication', $application);
    }

    /**
     * @return array<string, array<string, string|null>>
     */
    private static function chosenMatches(Get $get, ?Model $record): array
    {
        if (! $record instanceof CandidateJoining) {
            return [];
        }

        $chosen = array_filter((array) $get('matches'), filled(...));

        return collect(self::unmatched($get, $record))->intersectByKeys($chosen)
            ->map(fn (array $value, string $list): array => [$value['value'] => (string) $chosen[$list]])->all();
    }

    private static function lists(): ?HumiqLists
    {
        return app(HumiqCatalogues::class)->lists();
    }
}
