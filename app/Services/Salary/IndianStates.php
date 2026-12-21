<?php

namespace App\Services\Salary;

use App\Filament\Support\ProfileOptionLists;
use App\Models\Location;

/**
 * The states and union territories of config statutory_rules, and the one a work location is in. Professional tax and the
 * labour welfare fund follow it.
 */
final class IndianStates
{
    /**
     * Code => name, in the order of the names.
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect((array) config('statutory_rules.states'))->map(fn (array $state): string => $state['name'])->sort()->all();
    }

    public static function name(?string $code): ?string
    {
        return config("statutory_rules.states.{$code}.name");
    }

    /**
     * The code of a state as somebody wrote it: "Maharashtra", "maharashtra ", "Orissa", "MH".
     */
    public static function code(?string $state): ?string
    {
        $written = self::plain($state);

        if ($written === '') {
            return null;
        }

        foreach (ProfileOptionLists::STATE_ALIASES as $alias => $name) {
            if (self::plain($alias) === $written) {
                $written = self::plain($name);
            }
        }

        foreach (self::options() as $code => $name) {
            if (self::plain($name) === $written || self::plain($code) === $written) {
                return $code;
            }
        }

        return null;
    }

    /**
     * The state a location is in; null when neither its city nor its state says. A listed city is in one state, so it
     * decides: the state beside it can be left over from an earlier address. Every other city goes by the state written.
     */
    public static function ofLocation(?Location $location): ?string
    {
        return self::ofCity($location) ?? self::code($location?->state) ?? self::code(ProfileOptionLists::stateOf($location?->city));
    }

    /**
     * What does not fit together in a location, for whoever makes the offer: a wrong address means the taxes and funds of
     * another state. Null when nothing contradicts.
     */
    public static function doubtAbout(?Location $location): ?string
    {
        $state = self::ofLocation($location);

        if ($state === null || ! self::includesLocation($location)) {
            return null;
        }

        $used = self::name($state);

        if (self::insteadOfWritten($location) !== null) {
            return "The location \"{$location->name}\" is saved with the city {$location->city} but the state {$location->state}. {$used} is used. Correct the state under Organisation, Locations.";
        }

        $called = self::code(ProfileOptionLists::onlyStateOf($location->name));

        return $called !== null && $called !== $state
            ? "The location \"{$location->name}\" is saved with the address ".implode(', ', array_filter([$location->city, $used])).", so the rules of {$used} are used. If the job is in ".ProfileOptionLists::cityMeant($location->name).', '.self::name($called).', correct the address under Organisation, Locations.'
            : null;
    }

    /**
     * Whether a location is in India. A location without a country is in the client's own.
     */
    public static function includesLocation(?Location $location): bool
    {
        $country = trim((string) $location?->country);

        return $country === '' || strcasecmp(ProfileOptionLists::COUNTRY_ALIASES[$country] ?? $country, ProfileOptionLists::homeCountry('IN')) === 0;
    }

    /**
     * The state a location's city is in, where another one is written beside it; null when the two agree or one is not known.
     */
    public static function insteadOfWritten(?Location $location): ?string
    {
        $ofCity = self::ofCity($location);

        return self::code($location?->state) === null || self::code($location?->state) === $ofCity ? null : $ofCity;
    }

    private static function ofCity(?Location $location): ?string
    {
        return self::includesLocation($location) ? self::code(ProfileOptionLists::onlyStateOf($location?->city)) : null;
    }

    private static function plain(?string $name): string
    {
        return (string) preg_replace('/[^a-z]/', '', str_replace('&', 'and', mb_strtolower((string) $name)));
    }
}
