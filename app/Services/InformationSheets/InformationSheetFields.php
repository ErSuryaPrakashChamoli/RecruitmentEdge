<?php

namespace App\Services\InformationSheets;

use App\Enums\SalaryBasis;
use App\Services\ExperienceDuration;
use App\Services\Metrics\MetricPeriod;
use Carbon\CarbonImmutable;

/**
 * What the candidate's information sheet asks, in one place: the choices on the form, what is kept of the answers and
 * the figures worked out from them. The form (portal/form), its validation (SubmitInformationSheetRequest), the staff
 * page and the candidate record all read this class.
 *
 * Kept as: personal, job, is_fresher, notice_period_days, employment rows, references, education rows, family rows and
 * address (present, permanent). Choices are kept as the words the candidate chose. Months are dates as YYYY-MM.
 */
final class InformationSheetFields
{
    public const array MARITAL_STATUSES = ['Single', 'Married', 'Divorced', 'Widowed'];

    public const array LIVING_WITH = ['Family', 'Friends', 'PG or hostel', 'Alone'];

    public const array LEAVING_REASONS = ['Better opportunity', 'Better salary', 'Career change', 'Moved to another city', 'Family or personal reasons', 'Health', 'Higher studies', 'Contract ended', 'Company closed or job cut', 'Other'];

    public const array REFERENCE_RELATIONS = ['Reporting manager', 'Team leader', 'HR', 'Colleague', 'Client', 'Other'];

    public const array OCCUPATIONS = ['Private job', 'Government job', 'Business', 'Self-employed', 'Farmer', 'Homemaker', 'Student', 'Retired', 'Not working', 'Passed away'];

    /** Relatives a candidate may add besides father, mother and (when married) husband or wife. */
    public const array OTHER_RELATIONS = ['Brother', 'Sister', 'Son', 'Daughter'];

    public const int MAX_JOBS = 4;

    public const int MAX_REFERENCES = 4;

    public const int MAX_RELATIVES = 3;

    /** The highest qualification => the rows of the education table it needs. */
    public const array QUALIFICATIONS = [
        'Below 10th' => [],
        '10th' => ['10th'],
        '12th' => ['10th', '12th'],
        'Diploma or ITI' => ['10th', 'Diploma'],
        'Graduate' => ['10th', '12th', 'Graduation'],
        'Post graduate' => ['10th', '12th', 'Graduation', 'Post graduation'],
    ];

    /** The courses offered for a row of the education table; a row without any asks for none. */
    public const array COURSES = [
        '12th' => ['Science', 'Commerce', 'Arts', 'Vocational', 'Diploma instead of 12th'],
        'Diploma' => ['ITI', 'Polytechnic Diploma', 'Diploma in Engineering', 'Diploma in Hotel Management', 'Diploma in Travel & Tourism', 'Diploma in Aviation', 'D.Pharm', 'GNM', 'ANM', 'DMLT', self::OTHER_COURSE],
        'Graduation' => ['B.A.', 'B.Com', 'B.Sc', 'BBA', 'BCA', 'B.Tech', 'B.E.', 'B.Ed', 'B.Pharm', 'BHM', 'BMS', 'BSW', 'BJMC', 'LLB', 'BA LLB', 'B.Arch', 'B.Des', 'B.Sc Nursing', 'BPT', 'MBBS', 'BDS', self::OTHER_COURSE],
        'Post graduation' => ['MBA', 'PGDM', 'M.A.', 'M.Com', 'M.Sc', 'MCA', 'M.Tech', 'M.E.', 'M.Ed', 'M.Pharm', 'MSW', 'MHM', 'MJMC', 'LLM', 'CA', 'CS', 'CMA', 'M.Phil', 'Ph.D', self::OTHER_COURSE],
    ];

    public const string OTHER_COURSE = 'Other';

    /** What a candidate writes for "position" when it is not on the list. */
    public const string OTHER_POSITION = 'other';

    /**
     * The rows of the education table a highest qualification needs.
     *
     * @return list<string>
     */
    public static function educationRows(?string $qualification): array
    {
        return self::QUALIFICATIONS[$qualification] ?? [];
    }

    /**
     * Months worked from one month to another, both counted: January to March is 3. A job without an end runs until now.
     */
    public static function months(string $from, ?string $to): int
    {
        return max(0, self::index($to ?? self::currentMonth()) - self::index($from) + 1);
    }

    /**
     * Months of experience over all jobs; a month worked in two jobs counts once.
     *
     * @param  list<array<string, mixed>>  $jobs
     */
    public static function totalMonths(array $jobs): int
    {
        $worked = [];

        foreach ($jobs as $job) {
            $start = self::index($job['from']);

            foreach (range($start, $start + self::months($job['from'], $job['to'] ?? null) - 1) as $month) {
                $worked[$month] = true;
            }
        }

        return count($worked);
    }

    /**
     * "16 months (1 yr 4 mos)"; under a year only the months.
     */
    public static function monthsLabel(int $months): string
    {
        $label = $months.' '.str('month')->plural($months);

        return $months < 12 ? $label : "{$label} (".ExperienceDuration::label($months / 12).')';
    }

    /**
     * A percentage, or a CGPA when it is 10 or less.
     */
    public static function marksLabel(float|int|string|null $marks): string
    {
        if ($marks === null || $marks === '') {
            return '—';
        }

        $figure = rtrim(rtrim(number_format((float) $marks, 2, '.', ''), '0'), '.');

        return (float) $marks <= 10 ? "{$figure} CGPA" : "{$figure}%";
    }

    /**
     * "Mar 2024", or "Present" for a job not left.
     */
    public static function monthLabel(?string $month): string
    {
        return $month === null ? 'Present' : CarbonImmutable::createFromFormat('!Y-m', $month)->format('M Y');
    }

    public static function currentMonth(): string
    {
        return MetricPeriod::now()->format('Y-m');
    }

    /**
     * The validated answers as they are kept: jobs latest first, nothing that does not apply (a fresher's jobs, a
     * single person's husband or wife, rows above the highest qualification).
     *
     * @param  array<string, mixed>  $answers  SubmitInformationSheetRequest::answers()
     * @return array<string, mixed>
     */
    public static function tidy(array $answers): array
    {
        $fresher = $answers['experience'] === 'fresher';
        $married = $answers['marital_status'] === 'Married';
        $family = (array) $answers['family'];
        $present = self::address($answers['address']['present']);

        $jobs = $fresher ? [] : array_map(fn (array $job): array => [
            'company' => $job['company'],
            'designation' => $job['designation'],
            'from' => $job['from'],
            'to' => ($job['current'] ?? false) ? null : $job['to'],
            'reason' => $job['reason'],
            'salary' => (int) $job['salary'],
        ], array_values((array) $answers['jobs']));
        usort($jobs, fn (array $a, array $b): int => [$b['to'] ?? '9999-12', $b['from']] <=> [$a['to'] ?? '9999-12', $a['from']]);

        return [
            'personal' => [
                'full_name' => $answers['full_name'],
                'mobile' => $answers['mobile'],
                'mobile_verified_at' => $answers['mobile_verified_at'] ?? null,
                'alternate_mobile' => $answers['alternate_mobile'] ?? null,
                'email' => $answers['email'],
                'date_of_birth' => $answers['date_of_birth'],
                'marital_status' => $answers['marital_status'],
                'living_with' => $answers['living_with'],
            ],
            'job' => [
                'position' => $answers['position_title'] ?? null,
                'expected_salary' => (int) $answers['expected_salary'],
            ],
            'is_fresher' => $fresher,
            'notice_period_days' => $fresher ? 0 : (int) $answers['notice_period_days'],
            'employment' => $jobs,
            'references' => $fresher ? [] : array_map(fn (array $reference): array => [
                'name' => $reference['name'],
                'relationship' => $reference['relationship'],
                'company' => $reference['company'],
                'mobile' => $reference['mobile'],
            ], array_values((array) $answers['references'])),
            'highest_qualification' => $answers['qualification'],
            'education' => array_map(fn (string $level): array => [
                'level' => $level,
                'course' => $answers['education'][$level]['course'] ?? null,
                'institute' => $answers['education'][$level]['institute'],
                'marks' => ($answers['education'][$level]['marks'] ?? null) === null ? null : (float) $answers['education'][$level]['marks'],
                'year' => (int) $answers['education'][$level]['year'],
            ], self::educationRows($answers['qualification'])),
            'family' => [
                ['relation' => 'Father', 'name' => $family['father']['name'], 'occupation' => $family['father']['occupation']],
                ['relation' => 'Mother', 'name' => $family['mother']['name'], 'occupation' => $family['mother']['occupation']],
                ...($married ? [['relation' => 'Husband or wife', 'name' => $family['spouse']['name'], 'occupation' => $family['spouse']['occupation']]] : []),
                ...array_map(fn (array $relative): array => ['relation' => $relative['relation'], 'name' => $relative['name'], 'occupation' => $relative['occupation']], array_values((array) ($answers['relatives'] ?? []))),
            ],
            'address' => [
                'present' => $present,
                'permanent' => ($answers['same_address'] ?? false) ? $present : self::address($answers['address']['permanent']),
            ],
        ];
    }

    /**
     * What the sheet says about the candidate's profile, as the candidate record holds it. Name, mobile and email are
     * left out: they say who the candidate is, so only a new record takes them (InformationSheetService).
     *
     * @param  array<string, mixed>  $details  as tidy() keeps them
     * @return array<string, mixed>
     */
    public static function profile(array $details): array
    {
        $latest = $details['employment'][0] ?? null;

        return [
            'alternate_mobile' => $details['personal']['alternate_mobile'],
            'current_city' => $details['address']['present']['city'],
            'qualification' => self::qualification($details),
            'total_experience' => ExperienceDuration::toYears(0, self::totalMonths($details['employment'])),
            'current_company' => $latest['company'] ?? 'Fresher',
            'current_designation' => $latest['designation'] ?? 'Fresher',
            // Both are asked as gross pay per month, which the candidate record calls the monthly CTC.
            'current_salary' => $latest['salary'] ?? null,
            'current_salary_basis' => $latest === null ? null : SalaryBasis::MonthlyCtc,
            'expected_salary' => $details['job']['expected_salary'],
            'expected_salary_basis' => SalaryBasis::MonthlyCtc,
            'notice_period_days' => $details['notice_period_days'],
        ];
    }

    /**
     * The highest qualification in the words of the candidate form's list.
     *
     * @param  array<string, mixed>  $details
     */
    private static function qualification(array $details): string
    {
        $course = $details['education'] === [] ? null : $details['education'][array_key_last($details['education'])]['course'];

        return match ($details['highest_qualification']) {
            'Below 10th' => 'Below 10th',
            '10th' => '10th Pass',
            '12th' => '12th Pass',
            'Diploma or ITI' => $course === self::OTHER_COURSE ? 'Diploma' : (string) $course,
            'Graduate' => $course === self::OTHER_COURSE ? 'Any Graduate' : (string) $course,
            default => $course === self::OTHER_COURSE ? 'Any Post Graduate' : (string) $course,
        };
    }

    /**
     * @param  array<string, mixed>  $address
     * @return array{line: string, city: string, state: string, pin: string}
     */
    private static function address(array $address): array
    {
        return ['line' => $address['line'], 'city' => $address['city'], 'state' => $address['state'], 'pin' => $address['pin']];
    }

    private static function index(string $month): int
    {
        [$year, $number] = array_map(intval(...), explode('-', $month));

        return $year * 12 + $number;
    }
}
