<?php

namespace App\Services;

use App\Enums\DocumentType;
use App\Models\Candidate;
use App\Rules\MobileNumber;
use App\Services\Integrations\Humiq\HumiqCatalogues;
use App\Services\Metrics\MetricPeriod;
use App\Services\SalaryApprovals\SalaryProofs;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

/**
 * The details HR needs to onboard a selected candidate, defined once: the preboarding form the candidate fills, the
 * recruiter's page, the validation, what is still missing before a hand-over and what HumIQ receives all read this class.
 *
 * Stored per candidate (CandidateOnboardingDetail) as section => its fields, or its rows; `address` as current and
 * permanent; `is_fresher` beside `previous_employment`. Documents are not stored here: they are the candidate's documents.
 *
 * A value may be saved half finished; what is written must be well formed (rules()), what is still needed is missing().
 * The choices are HumIQ's own where it has given them (contract 1.3), else the same lists HumIQ starts with. Bank details
 * are never asked for (HumiqDocuments::NEVER_HANDED_OVER). The Aadhaar number is asked for whole (owner, 2026-12-19) and, like
 * every value here, kept encrypted; the candidate's form shows only its last four digits again.
 *
 * Addresses and identity numbers are those of the client's country (ClientRegion): PIN code, PAN and Aadhaar in India; a
 * postal code and a national ID or passport number elsewhere. HumIQ takes Indian numbers only, so the others stay here.
 *
 * @phpstan-type Field array{label: string, type: string, options?: string, required?: bool, rules?: list<mixed>, help?: string}
 */
final class OnboardingSections
{
    public const string DOCUMENTS = 'documents';

    /** Sections by key, as HumIQ names them, in the order they are filled. Shown through labels(). */
    public const array LABELS = [
        'personal' => 'Personal details',
        'address' => 'Address',
        'family' => 'Family',
        'emergency_contact' => 'Emergency contact',
        'education' => 'Education',
        'previous_employment' => 'Experience',
        'statutory' => 'KYC and statutory numbers',
        self::DOCUMENTS => 'Documents',
    ];

    /** Sections holding rows, with what one row is called. */
    public const array ROWS = ['family' => 'family member', 'emergency_contact' => 'contact', 'education' => 'qualification', 'previous_employment' => 'employer'];

    public const int MAX_ROWS = 10;

    /** Used where HumIQ has not given its own. */
    private const array OPTIONS = [
        'salutation' => ['mr' => 'Mr', 'ms' => 'Ms', 'mrs' => 'Mrs', 'miss' => 'Miss', 'mx' => 'Mx', 'dr' => 'Dr', 'prof' => 'Prof'],
        'gender' => ['male' => 'Male', 'female' => 'Female', 'non_binary' => 'Non-binary', 'undisclosed' => 'Prefer not to say'],
        'marital_status' => ['single' => 'Single', 'married' => 'Married', 'divorced' => 'Divorced', 'widowed' => 'Widowed', 'undisclosed' => 'Prefer not to say'],
        'blood_group' => ['A+' => 'A+', 'A-' => 'A-', 'B+' => 'B+', 'B-' => 'B-', 'AB+' => 'AB+', 'AB-' => 'AB-', 'O+' => 'O+', 'O-' => 'O-'],
        'family_relation' => ['spouse' => 'Spouse', 'father' => 'Father', 'mother' => 'Mother', 'son' => 'Son', 'daughter' => 'Daughter', 'brother' => 'Brother', 'sister' => 'Sister', 'other' => 'Other'],
        'qualification_mode' => ['full_time' => 'Full time', 'part_time' => 'Part time', 'distance' => 'Distance / correspondence', 'online' => 'Online'],
        'state' => [
            'AN' => 'Andaman and Nicobar Islands', 'AP' => 'Andhra Pradesh', 'AR' => 'Arunachal Pradesh', 'AS' => 'Assam', 'BR' => 'Bihar', 'CH' => 'Chandigarh',
            'CG' => 'Chhattisgarh', 'DH' => 'Dadra and Nagar Haveli and Daman and Diu', 'DL' => 'Delhi', 'GA' => 'Goa', 'GJ' => 'Gujarat', 'HR' => 'Haryana',
            'HP' => 'Himachal Pradesh', 'JK' => 'Jammu and Kashmir', 'JH' => 'Jharkhand', 'KA' => 'Karnataka', 'KL' => 'Kerala', 'LA' => 'Ladakh', 'LD' => 'Lakshadweep',
            'MP' => 'Madhya Pradesh', 'MH' => 'Maharashtra', 'MN' => 'Manipur', 'ML' => 'Meghalaya', 'MZ' => 'Mizoram', 'NL' => 'Nagaland', 'OD' => 'Odisha',
            'PY' => 'Puducherry', 'PB' => 'Punjab', 'RJ' => 'Rajasthan', 'SK' => 'Sikkim', 'TN' => 'Tamil Nadu', 'TG' => 'Telangana', 'TR' => 'Tripura',
            'UP' => 'Uttar Pradesh', 'UK' => 'Uttarakhand', 'WB' => 'West Bengal',
        ],
        'qualification' => [],
    ];

    /** The identity numbers HumIQ's contract knows. */
    private const array HUMIQ_STATUTORY = ['pan', 'aadhaar_reference', 'uan', 'pf_number', 'esic_number'];

    private const string NUMBER = 'regex:/^[A-Za-z0-9\/ \-]+$/';

    /** Names put right as they are kept (NameCase): of people and places, or with the capitals they are spelled with. */
    private const array NAMES = [
        'name' => 'person', 'city' => 'person', 'nationality' => 'person',
        'address_line_1' => 'words', 'address_line_2' => 'words', 'state' => 'words', 'occupation' => 'words', 'relation' => 'words', 'specialisation' => 'words',
        'institution' => 'words', 'board_or_university' => 'words', 'employer' => 'words', 'designation' => 'words', 'location' => 'words',
    ];

    private const string PHONE = 'regex:/^\+?[0-9 ()\-.]{6,32}$/';

    /**
     * How a name in this field is written: 'person', 'words' (NameCase), or null for anything else.
     */
    public static function nameKind(string $field): ?string
    {
        return self::NAMES[$field] ?? null;
    }

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return ClientRegion::isIndia() ? self::LABELS : [...self::LABELS, 'statutory' => 'Identity and tax numbers'];
    }

    /**
     * What a section nobody has filled in yet starts with (each address, for `address`).
     *
     * @return array<string, string>
     */
    public static function startingValues(string $section): array
    {
        return match (true) {
            $section === 'address' => ['country_code' => ClientRegion::country()],
            $section === 'personal' && ClientRegion::isIndia() => ['nationality' => 'Indian'],
            default => [],
        };
    }

    /**
     * The fields of a section (of one row, where it has rows; of each address).
     *
     * @return array<string, Field>
     */
    public static function fields(string $section): array
    {
        return match ($section) {
            'personal' => [
                'salutation' => ['label' => 'Title', 'type' => 'select', 'options' => 'salutation'],
                'date_of_birth' => ['label' => 'Date of birth', 'type' => 'date', 'required' => true, 'rules' => ['before:today', 'after:1920-01-01']],
                'gender' => ['label' => 'Gender', 'type' => 'select', 'options' => 'gender', 'required' => true],
                'marital_status' => ['label' => 'Marital status', 'type' => 'select', 'options' => 'marital_status', 'required' => true],
                'nationality' => ['label' => 'Nationality', 'type' => 'text', 'required' => true, 'rules' => ['max:64']],
                'blood_group' => ['label' => 'Blood group', 'type' => 'select', 'options' => 'blood_group'],
            ],
            'address' => [
                'address_line_1' => ['label' => 'Address line 1', 'type' => 'text', 'required' => true, 'rules' => ['max:255']],
                'address_line_2' => ['label' => 'Address line 2', 'type' => 'text', 'rules' => ['max:255']],
                'city' => ['label' => 'City', 'type' => 'text', 'required' => true, 'rules' => ['max:255']],
                ...(ClientRegion::isIndia() ? [
                    'state_code' => ['label' => 'State', 'type' => 'select', 'options' => 'state', 'required' => true, 'help' => 'Leave empty outside India.'],
                    'postal_code' => ['label' => 'PIN code', 'type' => 'text', 'required' => true],
                ] : [
                    // Not every country has them.
                    'state' => ['label' => 'State, province or region', 'type' => 'text', 'rules' => ['max:100']],
                    'postal_code' => ['label' => 'Postal code', 'type' => 'text'],
                ]),
                'country_code' => ['label' => 'Country', 'type' => 'select', 'options' => 'country', 'required' => true],
            ],
            'family' => [
                'name' => ['label' => 'Name', 'type' => 'text', 'required' => true, 'rules' => ['max:255']],
                'relation' => ['label' => 'Relation', 'type' => 'select', 'options' => 'family_relation', 'required' => true],
                'date_of_birth' => ['label' => 'Date of birth', 'type' => 'date', 'rules' => ['before_or_equal:today']],
                'gender' => ['label' => 'Gender', 'type' => 'select', 'options' => 'gender'],
                'phone' => ['label' => 'Phone', 'type' => 'tel', 'rules' => [self::PHONE]],
                'occupation' => ['label' => 'Occupation', 'type' => 'text', 'rules' => ['max:120']],
                'is_dependent' => ['label' => 'Depends on the employee', 'type' => 'checkbox'],
            ],
            'emergency_contact' => [
                'name' => ['label' => 'Name', 'type' => 'text', 'required' => true, 'rules' => ['max:255']],
                'relation' => ['label' => 'Relation', 'type' => 'text', 'required' => true, 'rules' => ['max:64']],
                'phone' => ['label' => 'Phone', 'type' => 'tel', 'required' => true, 'rules' => [self::PHONE]],
                'alternate_phone' => ['label' => 'Alternate phone', 'type' => 'tel', 'rules' => [self::PHONE]],
                'email' => ['label' => 'Email', 'type' => 'email', 'rules' => ['max:255']],
            ],
            'education' => [
                'qualification' => ['label' => 'Qualification', 'type' => 'text', 'options' => 'qualification', 'required' => true, 'rules' => ['max:255']],
                'specialisation' => ['label' => 'Specialisation', 'type' => 'text', 'rules' => ['max:255']],
                'institution' => ['label' => 'School, college or institute', 'type' => 'text', 'required' => true, 'rules' => ['max:255']],
                'board_or_university' => ['label' => 'Board or university', 'type' => 'text', 'rules' => ['max:255']],
                'year_started' => ['label' => 'Year started', 'type' => 'number', 'rules' => ['min:1940', 'max:'.(MetricPeriod::now()->year + 1)]],
                'year_of_completion' => ['label' => 'Year completed', 'type' => 'number', 'required' => true, 'rules' => ['min:1950', 'max:'.(MetricPeriod::now()->year + 6)]],
                'grade_or_score' => ['label' => 'Grade or score', 'type' => 'text', 'rules' => ['max:32']],
                'mode' => ['label' => 'Studied', 'type' => 'select', 'options' => 'qualification_mode'],
                'is_highest' => ['label' => 'Highest qualification', 'type' => 'checkbox'],
            ],
            'previous_employment' => [
                'employer' => ['label' => 'Employer', 'type' => 'text', 'required' => true, 'rules' => ['max:255']],
                'designation' => ['label' => 'Designation', 'type' => 'text', 'required' => true, 'rules' => ['max:255']],
                'from_date' => ['label' => 'From', 'type' => 'date', 'required' => true, 'rules' => ['before_or_equal:today']],
                'to_date' => ['label' => 'To', 'type' => 'date', 'rules' => ['before_or_equal:today'], 'help' => 'Leave empty while still working there.'],
                'location' => ['label' => 'Location', 'type' => 'text', 'rules' => ['max:255']],
                'reason_for_leaving' => ['label' => 'Reason for leaving', 'type' => 'text', 'rules' => ['max:255']],
            ],
            'statutory' => ! ClientRegion::isIndia() ? [
                'national_id' => ['label' => 'National ID number', 'type' => 'text', 'rules' => ['max:32', self::NUMBER], 'help' => 'As on the ID card. Needed unless you give a passport number.'],
                'passport_number' => ['label' => 'Passport number', 'type' => 'text', 'rules' => ['max:32', self::NUMBER], 'help' => 'Needed unless you give a national ID number.'],
                'tax_number' => ['label' => 'Tax number', 'type' => 'text', 'rules' => ['max:32', self::NUMBER], 'help' => 'If you have one.'],
            ] : [
                'pan' => ['label' => 'PAN', 'type' => 'text', 'required' => true, 'rules' => ['regex:/^[A-Z]{5}[0-9]{4}[A-Z]$/'], 'help' => 'Ten characters, like ABCDE1234F.'],
                'aadhaar_reference' => ['label' => 'Aadhaar number', 'type' => 'text', 'required' => true, 'rules' => ['digits:12'], 'help' => 'All 12 digits, as on the Aadhaar card.'],
                'uan' => ['label' => 'UAN', 'type' => 'text', 'rules' => ['digits:12'], 'help' => 'Universal Account Number, if there is an earlier provident fund account.'],
                'pf_number' => ['label' => 'PF number', 'type' => 'text', 'rules' => ['max:32', self::NUMBER]],
                'esic_number' => ['label' => 'ESIC number', 'type' => 'text', 'rules' => ['max:32', self::NUMBER]],
            ],
            default => [],
        };
    }

    /**
     * The choices of a list: value => label. Empty for a list HumIQ only suggests from and has not given.
     *
     * @return array<string, string>
     */
    public static function options(string $list): array
    {
        $given = app(HumiqCatalogues::class)->lists()?->onboardingOptions($list) ?? [];

        return match (true) {
            $given !== [] && $list === 'country' => [...array_intersect_key($given, [ClientRegion::country() => true]), ...$given],
            $given !== [] => $given,
            $list === 'country' => ClientRegion::countries(),
            default => self::OPTIONS[$list] ?? [],
        };
    }

    /**
     * Validation rules of what is written in $section, keyed as it is stored. Nothing is required: a draft may be saved.
     *
     * @param  array<string, mixed>  $data  the details being saved (the PIN code rule depends on the country)
     * @return array<string, list<mixed>>
     */
    public static function rules(string $section, array $data = []): array
    {
        $paths = match (true) {
            // The same address twice is checked once, so a mistake in it is named once.
            $section === 'address' => data_get($data, 'address.current') == data_get($data, 'address.permanent') ? ['address.current'] : ['address.current', 'address.permanent'],
            isset(self::ROWS[$section]) => ["{$section}.*"],
            default => [$section],
        };
        $rules = isset(self::ROWS[$section]) ? [$section => ['nullable', 'array', 'max:'.self::MAX_ROWS]] : [$section => ['nullable', 'array']];

        foreach ($paths as $path) {
            $country = $section === 'address' ? data_get($data, "{$path}.country_code") : null;

            foreach (self::fields($section) as $field => $definition) {
                $rules["{$path}.{$field}"] = self::fieldRules($section, $field, $definition, is_string($country) ? $country : null);
            }
        }

        if ($section === 'previous_employment') {
            $rules['is_fresher'] = ['nullable', 'boolean'];
            $rules['previous_employment.*.to_date'][] = 'after_or_equal:previous_employment.*.from_date';
        }

        if ($section === 'education') {
            // HumIQ refuses the hand-over otherwise.
            $rules['education.*.year_started'][] = function (string $attribute, mixed $value, Closure $fail) use ($data): void {
                $completed = data_get($data, str_replace('year_started', 'year_of_completion', $attribute));

                if (is_numeric($value) && is_numeric($completed) && (int) $value > (int) $completed) {
                    $fail('The year started cannot be after the year completed.');
                }
            };
        }

        return $rules;
    }

    /**
     * The rules of one field, without where it sits: for a form component's own check.
     *
     * @param  Field  $definition
     * @return list<mixed>
     */
    public static function fieldRules(string $section, string $field, array $definition, ?string $country = null): array
    {
        $type = match ($definition['type']) {
            'date' => ['date_format:Y-m-d'],
            'number' => ['integer'],
            'checkbox' => ['boolean'],
            'email' => ['email'],
            'tel' => ['string', new MobileNumber(orLandline: true)],
            // A list of suggestions (qualifications) takes any text.
            'select' => [Rule::in(array_keys(self::options((string) $definition['options'])))],
            default => ['string'],
        };
        $postal = $section === 'address' && $field === 'postal_code'
            ? [($country ?: ClientRegion::country()) === ClientRegion::INDIA ? 'regex:/^[1-9][0-9]{5}$/' : 'regex:/^[A-Za-z0-9 \-]{2,16}$/']
            : [];

        return ['nullable', ...$type, ...($definition['rules'] ?? []), ...$postal];
    }

    /**
     * @return array<string, string> what a validation message calls each field
     */
    public static function attributes(string $section): array
    {
        $names = [];

        foreach (self::fields($section) as $field => $definition) {
            foreach ($section === 'address' ? ['address.current' => 'current address: ', 'address.permanent' => 'permanent address: '] : [isset(self::ROWS[$section]) ? "{$section}.*" : $section => ''] as $path => $prefix) {
                $names["{$path}.{$field}"] = $prefix.self::inSentence($definition['label']);
            }
        }

        return $names;
    }

    /**
     * What was entered as it is kept: text trimmed, PAN in capitals, empty values null, empty rows left out.
     *
     * @return array<array-key, mixed>
     */
    public static function tidy(string $section, mixed $value): array
    {
        $value = (array) $value;

        if ($section === 'address') {
            return array_map(fn (string $type): array => self::tidyFields($section, (array) ($value[$type] ?? [])), ['current' => 'current', 'permanent' => 'permanent']);
        }

        if (! isset(self::ROWS[$section])) {
            return self::tidyFields($section, $value);
        }

        return array_values(array_filter(array_map(fn (mixed $row): array => self::tidyFields($section, (array) $row), $value), self::entered(...)));
    }

    /**
     * Whether this is the person's first job, so that no employer and no letter from one is asked for. The tick on the
     * joining form is easily passed over, and left empty it is kept as "no": without it or an employer in the details,
     * what they said earlier counts (their information form, else their record). Nothing known: not a fresher.
     *
     * @param  array<string, mixed>  $details
     */
    public static function isFresher(Candidate $candidate, array $details): bool
    {
        return match (true) {
            (bool) ($details['is_fresher'] ?? false) => true,
            ($details['previous_employment'] ?? []) !== [] => false,
            SalaryProofs::hasWorkedBefore($candidate) => false,
            default => $candidate->total_experience !== null || $candidate->informationSheets()->exists(),
        };
    }

    /**
     * What HR still needs, by section: nothing for a section not in $required or complete.
     *
     * @param  array<string, mixed>  $details
     * @param  list<DocumentType>  $documents  the types of the candidate's documents that were not rejected
     * @param  list<string>  $required  sections
     * @return array<string, list<string>>
     */
    public static function missing(Candidate $candidate, array $details, array $documents, array $required): array
    {
        $fresher = self::isFresher($candidate, $details);
        $missing = [];

        foreach (array_intersect(array_keys(self::LABELS), $required) as $section) {
            $value = (array) ($details[$section] ?? []);
            $missing[$section] = match (true) {
                $section === self::DOCUMENTS => self::missingDocuments($documents, $fresher),
                $section === 'personal' => [...self::missingFields($section, $value),
                    ...(blank($candidate->email) ? ['Email'] : []), ...(blank($candidate->mobile) ? ['Mobile'] : [])],
                $section === 'address' => [
                    ...array_map(fn (string $label): string => 'Current address: '.self::inSentence($label), self::missingFields($section, (array) ($value['current'] ?? []))),
                    ...array_map(fn (string $label): string => 'Permanent address: '.self::inSentence($label), self::missingFields($section, (array) ($value['permanent'] ?? []))),
                ],
                $section === 'previous_employment' && $fresher => [],
                isset(self::ROWS[$section]) => self::missingRows($section, $value),
                default => self::missingFields($section, $value),
            };
        }

        return array_filter($missing);
    }

    /**
     * "Family: at least one family member" … one line per section.
     *
     * @param  array<string, list<string>>  $missing
     * @return list<string>
     */
    public static function lines(array $missing): array
    {
        return array_values(array_map(fn (array $labels, string $section): string => self::labels()[$section].': '.implode(', ', $labels).'.', $missing, array_keys($missing)));
    }

    /**
     * The details as HumIQ's contract names them (1.3 `onboarding`), without rows HumIQ would refuse as unfinished.
     *
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    public static function payload(array $details): array
    {
        $personal = (array) ($details['personal'] ?? []);
        $complete = fn (string $section, array $rows): array => array_values(array_filter($rows, fn (mixed $row): bool => self::missingFields($section, (array) $row) === []));
        $fresher = $details['is_fresher'] ?? null;
        $addresses = $complete('address', collect((array) ($details['address'] ?? []))->map(fn (array $address, string $type): array => ['type' => $type, ...self::humiqAddress($address)])->all());

        return array_filter([
            'personal' => array_filter([...array_diff_key($personal, ['date_of_birth' => true, 'gender' => true]), 'is_fresher' => $fresher], fn (mixed $value): bool => $value !== null),
            'address' => $addresses,
            'emergency_contact' => $complete('emergency_contact', (array) ($details['emergency_contact'] ?? [])),
            'family' => $complete('family', (array) ($details['family'] ?? [])),
            'education' => $complete('education', (array) ($details['education'] ?? [])),
            'previous_employment' => $fresher ? [] : $complete('previous_employment', (array) ($details['previous_employment'] ?? [])),
            'statutory' => array_filter(Arr::only((array) ($details['statutory'] ?? []), self::HUMIQ_STATUTORY), filled(...)),
        ]);
    }

    /**
     * HumIQ has a code for an Indian state only; any other state goes with the rest of the address.
     *
     * @param  array<string, mixed>  $address
     * @return array<string, mixed>
     */
    private static function humiqAddress(array $address): array
    {
        $state = $address['state'] ?? null;

        return [
            ...Arr::except($address, ['state']),
            ...(filled($state) ? ['address_line_2' => mb_substr(implode(', ', array_filter([$address['address_line_2'] ?? null, $state])), 0, 255)] : []),
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function tidyFields(string $section, array $values): array
    {
        $tidy = [];

        foreach (self::fields($section) as $field => $definition) {
            $value = $values[$field] ?? null;
            $value = is_string($value) ? trim($value) : $value;

            $tidy[$field] = match (true) {
                $definition['type'] === 'checkbox' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
                $value === null || $value === '' => null,
                $definition['type'] === 'number' && is_numeric($value) => (int) $value,
                $definition['type'] === 'text' && isset(self::NAMES[$field]) && is_string($value) => self::NAMES[$field] === 'person' ? NameCase::person($value) : NameCase::words($value),
                $definition['type'] === 'tel' && PhoneNumber::isMobile((string) $value) => PhoneNumber::stored((string) $value),
                in_array($field, ['pan', 'uan', 'aadhaar_reference'], true) && is_scalar($value) => strtoupper((string) preg_replace('/[\s\-]+/', '', (string) $value)),
                in_array($field, ['national_id', 'passport_number'], true) && is_scalar($value) => strtoupper((string) preg_replace('/\s+/', '', (string) $value)),
                default => $value,
            };
        }

        return $tidy;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function entered(array $row): bool
    {
        return array_filter($row, fn (mixed $value): bool => $value !== null && $value !== false) !== [];
    }

    /**
     * @param  array<string, mixed>  $values
     * @return list<string> labels
     */
    private static function missingFields(string $section, array $values): array
    {
        $labels = [];

        foreach (self::fields($section) as $field => $definition) {
            $abroad = $field === 'state_code' && ! in_array($values['country_code'] ?? null, [null, 'IN'], true);

            // Saved while only the last four digits were asked for: the whole number is still needed.
            $partial = $field === 'aadhaar_reference' && preg_match('/^\d{12}$/', (string) ($values[$field] ?? '')) !== 1;

            if (($definition['required'] ?? false) && ! $abroad && ($partial || blank($values[$field] ?? null))) {
                $labels[] = $definition['label'];
            }
        }

        // Outside India either of the two will do.
        if ($section === 'statutory' && ! ClientRegion::isIndia() && blank($values['national_id'] ?? null) && blank($values['passport_number'] ?? null)) {
            $labels[] = 'National ID or passport number';
        }

        return $labels;
    }

    /**
     * @param  array<array-key, mixed>  $rows
     * @return list<string>
     */
    private static function missingRows(string $section, array $rows): array
    {
        if ($rows === []) {
            return ['at least one '.self::ROWS[$section].($section === 'previous_employment' ? ', or say there is no earlier job' : '')];
        }

        $missing = [];

        foreach (array_values($rows) as $index => $row) {
            foreach (self::missingFields($section, (array) $row) as $label) {
                $missing[] = (count($rows) > 1 ? ucfirst(self::ROWS[$section]).' '.($index + 1).': ' : '').self::inSentence($label);
            }
        }

        return $missing;
    }

    /**
     * A label inside a sentence: "address line 1", but "PIN code".
     */
    private static function inSentence(string $label): string
    {
        return ctype_upper(substr($label, 0, 2)) || str_starts_with($label, 'Aadhaar') ? $label : lcfirst($label);
    }

    /**
     * The places a candidate uploads their documents to, one for each kind, so that none is filed under another: what is
     * needed first, then what they may add.
     *
     * @param  list<DocumentType>  $documents  the types of the candidate's documents that were not rejected
     * @param  bool  $isRequired  whether documents are asked for at all
     * @return list<array{type: DocumentType, types: list<DocumentType>, label: string, help: string, needed: bool, given: bool}>
     */
    public static function documentPlaces(array $documents, bool $fresher, bool $isRequired = true): array
    {
        $india = ClientRegion::isIndia();
        $places = [
            [[DocumentType::IdProof, DocumentType::PhotoId], 'ID proof', $india ? 'PAN card and Aadhaar card, both sides.' : 'Passport or national ID card, both sides.', true],
            [[DocumentType::AddressProof], 'Address proof', $india ? 'Aadhaar card, passport, voter ID, driving licence, rent agreement or a recent bill.' : 'A recent bill, a rent agreement or another paper with your address.', true],
            [[DocumentType::EducationCertificate], 'Education certificates', $india ? '10th, 12th, degree and other mark sheets or certificates.' : 'Your degree and other certificates.', true],
            ...($fresher ? [] : [
                [[DocumentType::ExperienceLetter, DocumentType::RelievingLetter], 'Experience or relieving letter', 'From your last employer; earlier ones too, if you have them.', true],
                [[DocumentType::SalarySlip], 'Salary slips', 'The last three months, if you have them.', false],
            ]),
            [[DocumentType::Resume], 'Updated resume', 'Only your resume. Every other paper has its own place above.', false],
            [[DocumentType::Other], 'Anything else', 'Only what fits nowhere above.', false],
        ];

        return array_map(fn (array $place): array => [
            'type' => $place[0][0],
            'types' => $place[0],
            'label' => $place[1],
            'help' => $place[2],
            'needed' => $isRequired && $place[3],
            'given' => array_any($place[0], fn (DocumentType $type): bool => in_array($type, $documents, true)),
        ], $places);
    }

    /**
     * KYC: who they are, where they live, what they studied; and proof of the last job unless it is their first.
     *
     * @param  list<DocumentType>  $documents
     * @return list<string>
     */
    private static function missingDocuments(array $documents, bool $fresher): array
    {
        $has = fn (DocumentType ...$types): bool => array_any($types, fn (DocumentType $type): bool => in_array($type, $documents, true));

        return array_values(array_filter([
            $has(DocumentType::IdProof, DocumentType::PhotoId) ? null : 'ID proof ('.(ClientRegion::isIndia() ? 'PAN or Aadhaar card' : 'passport or national ID card').')',
            $has(DocumentType::AddressProof) ? null : 'Address proof',
            $has(DocumentType::EducationCertificate) ? null : 'Education certificate',
            $fresher || $has(DocumentType::ExperienceLetter, DocumentType::RelievingLetter) ? null : 'Experience or relieving letter',
        ]));
    }
}
