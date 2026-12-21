<?php

namespace App\Services;

use App\Services\Tenancy\TenantContext;
use DateTimeZone;
use Locale;
use NumberFormatter;
use ResourceBundle;

/**
 * The country a client works in (tenants.country, chosen when the client is created) and what follows from it: the
 * identity papers a form asks for, the country an address starts with, and the currency and time zone a new client gets
 * when none is given. Without a client (the platform's own pages) it is India, where the platform is run from.
 *
 * Amounts follow tenants.currency (ClientCurrency), days and times tenants.timezone (MetricPeriod), phone numbers the
 * country (PhoneNumber).
 */
final class ClientRegion
{
    public const string INDIA = 'IN';

    /**
     * The zone most business is done in, for countries with more than one.
     *
     * @var array<string, string>
     */
    private const array MAIN_TIMEZONES = [
        'AR' => 'America/Argentina/Buenos_Aires', 'AU' => 'Australia/Sydney', 'BR' => 'America/Sao_Paulo', 'CA' => 'America/Toronto', 'CD' => 'Africa/Kinshasa',
        'CL' => 'America/Santiago', 'CN' => 'Asia/Shanghai', 'CY' => 'Asia/Nicosia', 'DE' => 'Europe/Berlin', 'EC' => 'America/Guayaquil', 'ES' => 'Europe/Madrid',
        'ID' => 'Asia/Jakarta', 'KZ' => 'Asia/Almaty', 'MN' => 'Asia/Ulaanbaatar', 'MX' => 'America/Mexico_City', 'MY' => 'Asia/Kuala_Lumpur', 'NZ' => 'Pacific/Auckland',
        'PG' => 'Pacific/Port_Moresby', 'PS' => 'Asia/Hebron', 'PT' => 'Europe/Lisbon', 'RU' => 'Europe/Moscow', 'UA' => 'Europe/Kyiv', 'US' => 'America/New_York',
        'UZ' => 'Asia/Tashkent', 'VN' => 'Asia/Ho_Chi_Minh',
    ];

    public static function country(): string
    {
        $country = strtoupper((string) TenantContext::current()->tenant()?->country);

        return $country !== '' ? $country : self::INDIA;
    }

    public static function isIndia(): bool
    {
        return self::country() === self::INDIA;
    }

    /**
     * "India", "United Arab Emirates"; the code itself for one that does not exist.
     */
    public static function countryName(?string $country = null): string
    {
        $country ??= self::country();

        return (string) Locale::getDisplayRegion("-{$country}", 'en') ?: $country;
    }

    /**
     * Every country to choose from, the client's own first: code => name.
     *
     * @return array<string, string>
     */
    public static function countries(): array
    {
        $countries = once(function (): array {
            $names = [];

            foreach (ResourceBundle::create('en', 'ICUDATA-region')?->get('Countries') ?? [] as $code => $name) {
                if (preg_match('/^[A-Z]{2}$/', (string) $code) === 1 && ! in_array($code, ['EU', 'EZ', 'UN', 'QO', 'XA', 'XB', 'ZZ'], true)) {
                    $names[$code] = (string) $name;
                }
            }

            asort($names);

            return $names;
        });

        return [...array_intersect_key($countries, [self::country() => true]), ...$countries];
    }

    /**
     * The papers a person's name and address are checked against, as a form names them.
     */
    public static function identityPaper(): string
    {
        return self::isIndia() ? 'Aadhaar card' : 'ID card or passport';
    }

    /**
     * What a country pays in; null for a country that does not exist.
     */
    public static function currencyOf(string $country): ?string
    {
        $currency = new NumberFormatter('en_'.strtoupper($country), NumberFormatter::CURRENCY)->getTextAttribute(NumberFormatter::CURRENCY_CODE);

        return is_string($currency) && $currency !== 'XXX' && strlen($currency) === 3 ? $currency : null;
    }

    /**
     * The country's time zone, or the main one of several; null when that cannot be said for certain.
     */
    public static function timezoneOf(string $country): ?string
    {
        $country = strtoupper($country);

        if (isset(self::MAIN_TIMEZONES[$country])) {
            return self::MAIN_TIMEZONES[$country];
        }

        $zones = preg_match('/^[A-Z]{2}$/', $country) === 1 ? DateTimeZone::listIdentifiers(DateTimeZone::PER_COUNTRY, $country) : [];

        return count($zones) === 1 ? $zones[0] : null;
    }

    public static function hasSeveralTimezones(string $country): bool
    {
        return preg_match('/^[A-Z]{2}$/', $country) === 1 && count(DateTimeZone::listIdentifiers(DateTimeZone::PER_COUNTRY, $country)) > 1;
    }
}
