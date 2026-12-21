<?php

namespace App\Filament\Support;

use App\Models\Location;
use App\Services\ClientRegion;
use App\Services\NameCase;
use App\Services\Salary\IndianStates;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

/**
 * The searchable dropdowns for a qualification, a city, a state and a country, the same on every form (owner,
 * 2026-12-18), filled from ProfileOptionLists. Search ignores dots, spaces and case ("ba" finds B.A.) and knows old city names
 * ("Gurgaon" finds Gurugram). What is not on the list can still be used: "Use …" appears at the end of the results, for
 * a qualification only when nothing on the list matches. A value stored before the list existed stays selectable.
 */
class ProfileOptionSelect
{
    private const int MAX_RESULTS = 50;

    public static function qualification(string $name = 'qualification'): Select
    {
        return self::select($name, ProfileOptionLists::QUALIFICATIONS)
            ->placeholder('Select a qualification')
            ->searchPrompt('Type to search, e.g. B.Tech')
            ->getSearchResultsUsing(fn (string $search): array => self::search($search, ProfileOptionLists::QUALIFICATIONS));
    }

    public static function city(string $name = 'current_city'): Select
    {
        return self::select($name, ProfileOptionLists::cities(...))
            ->placeholder('Select a city')
            ->searchPrompt(fn (): string => ClientRegion::isIndia() ? 'Type to search, e.g. Pune' : 'Type to search')
            ->getSearchResultsUsing(fn (string $search): array => self::search($search, ProfileOptionLists::cities(), ProfileOptionLists::CITY_ALIASES, alwaysOfferTyped: true));
    }

    /**
     * City, State and Country that keep to each other: a listed city fills its state and country, a listed state fills
     * its country, and changing the country empties a state that is not in it. A city that is not on the list changes nothing
     * but the state an earlier one brought. A state the city is not in is refused, because taxes and funds follow the state.
     *
     * @return array{0: Select, 1: Select, 2: Select}
     */
    public static function place(): array
    {
        return [
            self::city('city')
                ->live()
                ->helperText('Choosing a city fills in the state and the country.')
                ->afterStateUpdated(function (?string $state, ?string $old, Get $get, Set $set): void {
                    $city = ProfileOptionLists::cityMeant($state);

                    if ($city !== null) {
                        $set('state', ProfileOptionLists::stateOf($city));
                        $set('country', ProfileOptionLists::countryOf($city));
                    } elseif (filled($get('state')) && ProfileOptionLists::stateOf($old) === $get('state')) {
                        $set('state', null);
                    }
                }),
            self::select('state', [])
                ->options(fn (Get $get): array => self::options(self::stateGroups($get('country'))))
                ->getSearchResultsUsing(fn (string $search, Get $get): array => self::search($search, self::stateGroups($get('country')), ProfileOptionLists::STATE_ALIASES))
                ->placeholder('Select a state')
                ->searchPrompt(fn (): string => ClientRegion::isIndia() ? 'Type to search, e.g. Uttar Pradesh' : 'Type to search')
                ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                    $right = IndianStates::insteadOfWritten((new Location)->forceFill(['city' => $get('city'), 'state' => $value, 'country' => $get('country')]));

                    if ($right !== null) {
                        $fail("{$get('city')} is in ".IndianStates::name($right).'. Choose that state, or correct the city.');
                    }
                })
                ->live()
                ->afterStateUpdated(function (?string $state, Get $get, Set $set): void {
                    if (blank($get('country')) && in_array($state, ProfileOptionLists::statesIn(ProfileOptionLists::homeCountry()), true)) {
                        $set('country', ProfileOptionLists::homeCountry());
                    }
                }),
            self::select('country', ProfileOptionLists::countries(...))
                ->getSearchResultsUsing(fn (string $search): array => self::search($search, ProfileOptionLists::countries(), ProfileOptionLists::COUNTRY_ALIASES))
                ->placeholder('Select a country')
                ->searchPrompt(fn (): string => 'Type to search, e.g. '.ProfileOptionLists::homeCountry())
                ->live()
                ->afterStateUpdated(function (?string $state, Get $get, Set $set): void {
                    $chosen = $get('state');
                    $elsewhere = collect(ProfileOptionLists::STATES)->keys()->contains(fn (string $country): bool => $country !== $state && in_array($chosen, ProfileOptionLists::statesIn($country), true));

                    if (filled($state) && $elsewhere && ! in_array($chosen, ProfileOptionLists::statesIn($state), true)) {
                        $set('state', null);
                    }
                }),
        ];
    }

    /**
     * Every listed city, for a plain input's suggestions on the public pages.
     *
     * @return list<string>
     */
    public static function cities(): array
    {
        return collect(ProfileOptionLists::CITIES)->flatten()->unique()->sort()->values()->all();
    }

    /**
     * @param  array<string, list<string>>|Closure(): array<string, list<string>>  $groups
     */
    private static function select(string $name, array|Closure $groups): Select
    {
        return Select::make($name)
            ->options(fn (): array => self::options(value($groups)))
            ->getOptionLabelUsing(fn (?string $value): ?string => $value)
            ->searchable()
            ->native(false)
            ->rule('max:255');
    }

    /**
     * @param  array<string, list<string>>  $groups
     * @return array<string, array<string, string>>
     */
    private static function options(array $groups): array
    {
        return array_map(fn (array $entries): array => array_combine($entries, $entries), $groups);
    }

    /**
     * The states to choose from: the client's own country's until another is chosen.
     *
     * @return array<string, list<string>>
     */
    private static function stateGroups(?string $country): array
    {
        return ProfileOptionLists::STATES[blank($country) ? ProfileOptionLists::homeCountry() : $country] ?? [];
    }

    /**
     * Matches that start with what was typed come first, then those containing it.
     *
     * @param  array<string, list<string>>  $groups
     * @param  array<string, string>  $aliases  another name => the listed entry
     * @return array<string, string>
     */
    private static function search(string $search, array $groups, array $aliases = [], bool $alwaysOfferTyped = false): array
    {
        $typed = trim((string) preg_replace('/\s+/', ' ', $search));
        $needle = self::normalise($typed);

        if ($needle === '') {
            return [];
        }

        // [what is searched, the entry it stands for]
        $candidates = collect($groups)->flatten()->unique()->map(fn (string $entry): array => [$entry, $entry])->values()
            ->concat(collect($aliases)->map(fn (string $entry, string $alias): array => [$alias, $entry])->values());

        $matches = $candidates
            ->filter(fn (array $pair): bool => str_contains(self::normalise($pair[0]), $needle))
            ->sortBy(fn (array $pair): array => [str_starts_with(self::normalise($pair[0]), $needle) ? 0 : 1, mb_strlen($pair[0])])
            ->unique(fn (array $pair): string => $pair[1])
            ->take(self::MAX_RESULTS);

        $results = $matches->mapWithKeys(fn (array $pair): array => [$pair[1] => $pair[1]])->all();
        $isListed = $candidates->contains(fn (array $pair): bool => self::normalise($pair[0]) === $needle);

        if (! $isListed && mb_strlen($typed) >= 2 && mb_strlen($typed) <= 255 && ($results === [] || $alwaysOfferTyped)) {
            // Only a city is offered beside its matches, and it is a name.
            $typed = $alwaysOfferTyped ? (string) NameCase::person($typed) : $typed;
            $results[$typed] = "Use \"{$typed}\"";
        }

        return $results;
    }

    private static function normalise(string $value): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($value));
    }
}
