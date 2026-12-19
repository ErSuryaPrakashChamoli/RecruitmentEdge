<?php

namespace Database\Factories;

use App\Models\HumiqCatalogue;
use App\Models\IntegrationConnection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * HumIQ's lists as RMS last read them: one company (Acme Hiring), Bengaluru, Engineering, Software Engineer, Permanent,
 * grade G1 and G2, level L1, and one salary structure for everybody. Real ones are read by HumiqCatalogues::refresh().
 *
 * @extends Factory<HumiqCatalogue>
 */
class HumiqCatalogueFactory extends Factory
{
    public function definition(): array
    {
        return [
            'integration_connection_id' => IntegrationConnection::factory()->humiq(),
            'lists' => self::lists(),
            'fetched_at' => now(),
            'checked_at' => now(),
        ];
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    public static function lists(): array
    {
        return [
            'company' => [['code' => 'ACMEH', 'name' => 'Acme Hiring', 'legal_name' => null, 'aliases' => []]],
            'location' => [self::entry('BLR', 'Bengaluru')],
            'department' => [self::entry('ENG', 'Engineering')],
            'designation' => [self::entry('SWE', 'Software Engineer')],
            'grade' => [self::entry('G1', 'Grade 1'), self::entry('G2', 'Grade 2')],
            'level' => [self::entry('L1', 'Level 1')],
            'employment_type' => [self::entry('PERM', 'Permanent')],
            'shift' => [self::entry('GEN', 'General')],
            'employee_category' => [self::entry('STAFF', 'Staff'), self::entry('WORKER', 'Worker')],
            'business_unit' => [self::entry('BU1', 'Business unit 1')],
            'division' => [],
            'team' => [self::entry('PLAT', 'Platform')],
            'cost_centre' => [self::entry('CC100', 'Cost centre 100')],
            'work_mode' => [self::entry('OFFICE', 'Office')],
            'salary_structure' => [self::structure('STANDARD', 'Standard')],
        ];
    }

    /**
     * @param  list<string>|null  $companies
     * @param  list<string>  $aliases
     * @return array<string, mixed>
     */
    public static function entry(string $code, string $name, ?array $companies = null, array $aliases = []): array
    {
        return ['code' => $code, 'name' => $name, 'companies' => $companies, 'aliases' => $aliases];
    }

    /**
     * A salary structure with one version, in force since 2020 for everybody unless $version says otherwise.
     *
     * @param  array<string, mixed>  $version
     * @return array<string, mixed>
     */
    public static function structure(string $code, string $name, array $version = []): array
    {
        return [...self::entry($code, $name), 'versions' => [[
            'effective_from' => '2020-04-01', 'effective_to' => null, 'currency' => 'INR', 'company' => null, 'applies_to' => [], 'other_conditions' => [],
            ...$version,
        ]]];
    }
}
