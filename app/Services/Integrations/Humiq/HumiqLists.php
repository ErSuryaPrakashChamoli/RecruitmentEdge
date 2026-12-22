<?php

namespace App\Services\Integrations\Humiq;

use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * What HumIQ lets RMS choose for a hire (contract 1.2 §7a), as last read: each record with its HumIQ code, name, the
 * companies it applies to (null = all) and the names HumIQ already knows it by; a salary structure with its versions.
 * Plus the links RMS keeps where its own name for something differs from HumIQ's.
 *
 * A value RMS already has (a location, department, designation, employment type) finds its HumIQ record by the link saved
 * for it, else by a name HumIQ has mapped to exactly one record, else by exactly the same name. Two candidates are no
 * match: somebody chooses.
 */
final readonly class HumiqLists
{
    public const string STRUCTURE = 'salary_structure';

    /** Lists whose values RMS has itself, so they are matched; the rest are chosen per offer. */
    public const array MATCHED = ['location' => 'Location', 'department' => 'Department', 'designation' => 'Designation', 'employment_type' => 'Employment type', 'shift' => 'Shift'];

    /** Lists RMS has no field for, chosen per hire on its joining (contract 1.3). */
    public const array ON_JOINING = ['employee_category' => 'Employee category', 'business_unit' => 'Business unit', 'division' => 'Division', 'team' => 'Team', 'cost_centre' => 'Cost centre', 'work_mode' => 'Work mode'];

    /** Every list, by the contract's name. */
    public const array LABELS = ['company' => 'Company', ...self::MATCHED, 'grade' => 'Grade', 'level' => 'Level', ...self::ON_JOINING, self::STRUCTURE => 'Salary structure'];

    /** Lists a HumIQ before contract 1.3 does not give; RMS then neither asks for nor checks them. */
    private const array SINCE_1_3 = ['shift', 'employee_category', 'business_unit', 'division', 'team', 'cost_centre', 'work_mode'];

    /** HumIQ's own choices and requirements for the joiner's details (contract 1.3), kept beside the lists. */
    private const string ONBOARDING = 'onboarding';

    /**
     * @param  array<string, list<array<string, mixed>>>  $lists
     * @param  array<string, array<string, string>>  $links  list => RMS value => HumIQ code
     */
    public function __construct(private array $lists, private array $links = []) {}

    /**
     * HumIQ's answer reduced to what RMS keeps and checked for shape, or null when it is not the contract's answer.
     *
     * @param  array<string, mixed>  $answer
     * @return array<string, list<array<string, mixed>>>|null
     */
    public static function clean(array $answer): ?array
    {
        $lists = [];

        foreach (array_keys(self::LABELS) as $list) {
            if (! is_array($answer[$list] ?? null)) {
                if (in_array($list, self::SINCE_1_3, true)) {
                    continue;
                }

                return null;
            }

            $lists[$list] = [];

            foreach ($answer[$list] as $record) {
                $code = is_array($record) ? self::text($record['code'] ?? null, 64) : null;

                if ($code === null) {
                    continue;
                }

                $lists[$list][] = [
                    'code' => $code,
                    'name' => self::text($record['name'] ?? null, 255) ?? $code,
                    'legal_name' => self::text($record['legal_name'] ?? null, 255),
                    'companies' => is_array($record['companies'] ?? null) ? self::texts($record['companies']) : null,
                    'aliases' => self::texts($record['aliases'] ?? []),
                    ...($list === self::STRUCTURE ? ['versions' => self::versions($record['versions'] ?? [])] : []),
                ];
            }
        }

        return is_array($answer[self::ONBOARDING] ?? null) ? [...$lists, self::ONBOARDING => self::onboarding($answer[self::ONBOARDING])] : $lists;
    }

    /**
     * HumIQ's choices for one detail of the joiner (gender, state, family relation …), empty when it gives none.
     *
     * @return array<string, string> value => label
     */
    public function onboardingOptions(string $list): array
    {
        return (array) ($this->lists[self::ONBOARDING]['options'][$list] ?? []);
    }

    /**
     * The sections of the joiner's details HumIQ asks for before they join.
     *
     * @return list<string>
     */
    public function requiredSections(): array
    {
        return array_values((array) ($this->lists[self::ONBOARDING]['required'] ?? []));
    }

    /**
     * The employment details HumIQ asks for when somebody is hired, by list.
     *
     * @return list<string>
     */
    public function requiredPosition(): array
    {
        return array_values((array) ($this->lists[self::ONBOARDING]['required_position'] ?? []));
    }

    /**
     * The same lists with $links on top of those saved: what a window shows while somebody is still matching.
     *
     * @param  array<string, array<string, string|null>>  $links
     */
    public function linking(array $links): self
    {
        $merged = $this->links;

        foreach ($links as $list => $codes) {
            // `+`, not a spread: an RMS id is a numeric key and must stay one.
            $merged[$list] = array_filter($codes, filled(...)) + ($merged[$list] ?? []);
        }

        return new self($this->lists, $merged);
    }

    /**
     * The records a hire of $company may have (every record while the company is not known).
     *
     * @return list<array<string, mixed>>
     */
    public function entries(string $list, ?string $company = null): array
    {
        return array_values(array_filter($this->lists[$list] ?? [], fn (array $entry): bool => $company === null || ! is_array($entry['companies'] ?? null) || in_array($company, $entry['companies'], true)));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function entry(string $list, ?string $code, ?string $company = null): ?array
    {
        return blank($code) ? null : array_find($this->entries($list, $company), fn (array $entry): bool => (string) $entry['code'] === $code);
    }

    /**
     * The company somebody joins: the one chosen, else the only one, else the one named like the organisation.
     */
    public function company(?string $chosen, Tenant $tenant): ?string
    {
        $companies = $this->entries('company');

        return match (true) {
            $this->entry('company', $chosen) !== null => $chosen,
            count($companies) === 1 => (string) $companies[0]['code'],
            default => $this->match('company', '', $tenant->legal_name) ?? $this->match('company', '', $tenant->name),
        };
    }

    public function name(string $list, ?string $code): ?string
    {
        return $this->entry($list, $code)['name'] ?? null;
    }

    /**
     * HumIQ code => "Name (CODE)", for a select.
     *
     * @return array<string, string>
     */
    public function options(string $list, ?string $company = null): array
    {
        return self::labelled($this->entries($list, $company));
    }

    /**
     * The HumIQ record $name stands for, or null when nobody has matched it and no single record has that name. A value
     * RMS keeps under HumIQ's own code ($code: shifts) is that record.
     */
    public function match(string $list, string $value, ?string $name, ?string $company = null, ?string $code = null): ?string
    {
        $linked = $this->links[$list][$value] ?? null;

        if ($this->entry($list, $linked, $company) !== null) {
            return $linked;
        }

        if ($this->entry($list, $code, $company) !== null) {
            return $code;
        }

        $wanted = self::same($name);

        if ($wanted === '') {
            return null;
        }

        $entries = $this->entries($list, $company);

        foreach ([fn (array $entry): array => $entry['aliases'] ?? [], fn (array $entry): array => [$entry['name'], $entry['legal_name'] ?? null]] as $names) {
            $found = array_values(array_filter($entries, fn (array $entry): bool => in_array($wanted, array_map(self::same(...), $names($entry)), true)));

            if (count($found) === 1) {
                return (string) $found[0]['code'];
            }
        }

        return null;
    }

    /**
     * The salary structures that apply to a hire with $codes, or may once a code still missing is chosen.
     *
     * @param  array<string, string>  $codes  list => HumIQ code, of what is known
     * @return array<string, string>
     */
    public function structureOptions(array $codes, string $currency, string $date): array
    {
        return self::labelled(array_filter($this->entries(self::STRUCTURE, $codes['company'] ?? null),
            fn (array $structure): bool => $this->whyNot($structure, $codes, $currency, $date, assumeMissing: true) === null));
    }

    /**
     * Why HumIQ would not use this salary structure for a hire with $codes joining on $date, or null when it would.
     *
     * @param  array<string, string>  $codes
     */
    public function structureProblem(string $code, array $codes, string $currency, string $date): ?string
    {
        $structure = $this->entry(self::STRUCTURE, $code);

        return match (true) {
            $structure === null => "HumIQ no longer offers the salary structure {$code}.",
            $this->entry(self::STRUCTURE, $code, $codes['company'] ?? null) === null => "{$structure['name']} is not for this company.",
            default => $this->whyNot($structure, $codes, $currency, $date, assumeMissing: false),
        };
    }

    /**
     * Details only HumIQ has (a business unit, a team …) that the structure is also limited to: HumIQ's HR checks them.
     *
     * @return list<string>
     */
    public function otherConditions(string $code, string $date): array
    {
        return collect($this->entry(self::STRUCTURE, $code)['versions'] ?? [])->filter(fn (array $version): bool => self::inForce($version, $date))
            ->flatMap(fn (array $version): array => $version['other_conditions'])->unique()->values()->all();
    }

    /**
     * @param  array<string, mixed>  $structure
     * @param  array<string, string>  $codes
     */
    private function whyNot(array $structure, array $codes, string $currency, string $date, bool $assumeMissing): ?string
    {
        $reason = "{$structure['name']} is not in force on ".Carbon::parse($date)->format('j M Y').'.';
        $closest = 0;

        foreach ($structure['versions'] ?? [] as $version) {
            if (! self::inForce($version, $date)) {
                continue;
            }

            [$depth, $why] = $this->versionProblem($structure['name'], $version, $codes, $currency, $assumeMissing);

            if ($why === null) {
                return null;
            }

            if ($depth > $closest) {
                [$closest, $reason] = [$depth, $why];
            }
        }

        return $reason;
    }

    /**
     * @param  array<string, mixed>  $version
     * @param  array<string, string>  $codes
     * @return array{int, string|null} how far the version got (the furthest one explains best), and what stopped it
     */
    private function versionProblem(string $name, array $version, array $codes, string $currency, bool $assumeMissing): array
    {
        if (strcasecmp((string) $version['currency'], $currency) !== 0) {
            return [1, "{$name} is in {$version['currency']}, this offer is in {$currency}."];
        }

        $conditions = [...($version['company'] !== null ? ['company' => [$version['company']]] : []), ...$version['applies_to']];

        foreach ($conditions as $list => $allowed) {
            $has = $codes[$list] ?? null;

            if ($has === null ? $assumeMissing && $allowed !== [] : in_array($has, $allowed, true)) {
                continue;
            }

            $label = strtolower(self::LABELS[$list] ?? str_replace('_', ' ', $list));
            $names = implode(' or ', array_map(fn (string $code): string => $this->name($list, $code) ?? $code, array_slice($allowed, 0, 5))) ?: 'none in use';

            return [2, "{$name} is only for {$label} {$names}.".($has === null ? " Choose the {$label}." : '')];
        }

        return [3, null];
    }

    /**
     * @param  array<string, mixed>  $version
     */
    private static function inForce(array $version, string $date): bool
    {
        return $version['effective_from'] <= $date && ($version['effective_to'] === null || $version['effective_to'] >= $date);
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     * @return array<string, string>
     */
    private static function labelled(array $entries): array
    {
        return collect($entries)->mapWithKeys(fn (array $entry): array => [$entry['code'] => $entry['name'] === $entry['code'] ? $entry['name'] : "{$entry['name']} ({$entry['code']})"])->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function versions(mixed $versions): array
    {
        $kept = [];

        foreach (is_array($versions) ? $versions : [] as $version) {
            $from = is_array($version) ? self::text($version['effective_from'] ?? null, 10) : null;

            if ($from === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) !== 1) {
                continue;
            }

            $appliesTo = [];

            foreach (is_array($version['applies_to'] ?? null) ? $version['applies_to'] : [] as $list => $codes) {
                $appliesTo[(string) $list] = self::texts($codes);
            }

            $kept[] = [
                'effective_from' => $from,
                'effective_to' => self::text($version['effective_to'] ?? null, 10),
                'currency' => self::text($version['currency'] ?? null, 8) ?? '',
                'company' => self::text($version['company'] ?? null, 64),
                'applies_to' => $appliesTo,
                'other_conditions' => self::texts($version['other_conditions'] ?? []),
            ];
        }

        return $kept;
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array{required: list<string>, required_position: list<string>, options: array<string, array<string, string>>}
     */
    private static function onboarding(array $given): array
    {
        $options = [];

        foreach (is_array($given['options'] ?? null) ? $given['options'] : [] as $list => $values) {
            foreach (is_array($values) ? $values : [] as $value => $label) {
                if (($label = self::text($label, 255)) !== null) {
                    // A plain list ("A+", "B.Tech") is its own label.
                    $options[(string) $list][array_is_list($values) ? $label : (string) $value] = $label;
                }
            }
        }

        return ['required' => self::texts($given['required'] ?? []), 'required_position' => self::texts($given['required_position'] ?? []), 'options' => $options];
    }

    /**
     * @return list<string>
     */
    private static function texts(mixed $values): array
    {
        return array_values(array_filter(array_map(fn (mixed $value): ?string => self::text($value, 255), is_array($values) ? $values : []), filled(...)));
    }

    private static function text(mixed $value, int $max): ?string
    {
        $text = is_string($value) || is_int($value) ? trim((string) $value) : '';

        return $text === '' || mb_strlen($text) > $max ? null : $text;
    }

    private static function same(?string $name): string
    {
        return Str::lower(Str::squish((string) $name));
    }
}
