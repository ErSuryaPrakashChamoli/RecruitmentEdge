<?php

namespace Database\Factories;

use App\Models\Candidate;
use App\Models\CandidateInformationSheet;
use App\Models\Employee;
use App\Services\InformationSheets\InformationSheetFields;
use App\Services\InformationSheets\InformationSheetLinks;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A sheet sent to somebody who has not filled it in yet.
 *
 * @extends Factory<CandidateInformationSheet>
 */
class CandidateInformationSheetFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'recruiter_id' => Employee::factory(),
            'full_name' => fake()->name(),
            'mobile' => fake()->unique()->numerify('98########'),
            'email' => fake()->unique()->safeEmail(),
            'sent_at' => now(),
            'expires_at' => now()->addHours(InformationSheetLinks::VALID_HOURS),
        ];
    }

    public function expired(): static
    {
        return $this->state(['sent_at' => now()->subDays(2), 'expires_at' => now()->subDay()]);
    }

    /**
     * Filled in, and the recruiter's candidate now.
     */
    public function received(): static
    {
        return $this->filledIn()->state(['candidate_id' => Candidate::factory()]);
    }

    /**
     * Filled in with the contact details of somebody who is already a candidate.
     */
    public function needsCheck(): static
    {
        return $this->filledIn()->state(['matched_candidate_id' => Candidate::factory()]);
    }

    /**
     * Filled in, and sent back to the candidate. After received() or needsCheck().
     *
     * @param  list<string>  $parts
     */
    public function changesAsked(array $parts = ['photo'], ?string $note = null): static
    {
        return $this->state(['changes_requested' => $parts, 'changes_note' => $note, 'changes_requested_at' => now()]);
    }

    private function filledIn(): static
    {
        return $this->state(fn (array $attributes): array => [
            'details_encrypted' => self::details($attributes['full_name'], $attributes['mobile'], $attributes['email']),
            'photo_path' => 'information-sheets/photo.jpg',
            'signature_path' => 'information-sheets/signature.png',
            'submission_key' => (string) Str::uuid(),
            'submitted_at' => now(),
        ]);
    }

    /**
     * A complete sheet of somebody with two jobs, with made-up values.
     *
     * @return array<string, mixed>
     */
    public static function details(string $name, string $mobile, string $email): array
    {
        $address = ['line' => '12 Residency Road', 'city' => 'Bengaluru', 'state' => 'Karnataka', 'pin' => '560025'];

        return InformationSheetFields::tidy([
            'full_name' => $name,
            'aadhaar' => '999941057058',
            'mobile' => $mobile,
            'email' => $email,
            'date_of_birth' => '1996-04-18',
            'marital_status' => 'Single',
            'living_with' => 'Family',
            'position_title' => 'Travel Consultant, Bengaluru',
            'expected_salary' => 42000,
            'experience' => 'experienced',
            'notice_period_days' => 30,
            'jobs' => [
                ['company' => 'Example Travels', 'designation' => 'Travel Consultant', 'from' => '2023-01', 'current' => true, 'reason' => 'Better opportunity', 'salary' => 35000],
                ['company' => 'Sample Tours', 'designation' => 'Trainee', 'from' => '2021-06', 'to' => '2022-11', 'reason' => 'Better salary', 'salary' => 22000],
            ],
            'references' => [['name' => 'Meera Nair', 'relationship' => 'Reporting manager', 'company' => 'Example Travels', 'mobile' => '9810000012']],
            'qualification' => 'Graduate',
            'education' => [
                '10th' => ['institute' => 'Example High School', 'marks' => '82', 'year' => 2012],
                '12th' => ['course' => 'Commerce', 'institute' => 'Example High School', 'marks' => '76.5', 'year' => 2014],
                'Graduation' => ['course' => 'B.Com', 'institute' => 'Example College', 'marks' => '7.8', 'year' => 2017],
            ],
            'family' => [
                'father' => ['name' => 'Ramesh Verma', 'occupation' => 'Retired'],
                'mother' => ['name' => 'Sunita Verma', 'occupation' => 'Homemaker'],
            ],
            'address' => ['present' => $address],
            'same_address' => true,
        ]);
    }
}
