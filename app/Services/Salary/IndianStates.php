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
     * The state a location is in, from its state or else its city; null when neither says.
     */
    public static function ofLocation(?Location $location): ?string
    {
        return self::code($location?->state) ?? self::code(ProfileOptionLists::stateOf($location?->city));
    }

    /**
     * Whether a location is in India. A location without a country is in the client's own.
     */
    public static function includesLocation(?Location $location): bool
    {
        $country = trim((string) $location?->country);

        return $country === '' || strcasecmp(ProfileOptionLists::COUNTRY_ALIASES[$country] ?? $country, ProfileOptionLists::homeCountry('IN')) === 0;
    }

    private static function plain(?string $name): string
    {
        return (string) preg_replace('/[^a-z]/', '', str_replace('&', 'and', mb_strtolower((string) $name)));
    }
}
