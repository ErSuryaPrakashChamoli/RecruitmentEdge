<?php

namespace Database\Factories;

use App\Models\Candidate;
use App\Models\CandidateOnboardingDetail;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CandidateOnboardingDetail>
 */
class CandidateOnboardingDetailFactory extends Factory
{
    /**
     * Every section filled, with made-up values.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'candidate_id' => Candidate::factory(),
            'details_encrypted' => self::complete(),
        ];
    }

    public function requested(): static
    {
        return $this->state(['requested_at' => now()]);
    }

    public function blank(): static
    {
        return $this->state(['details_encrypted' => null]);
    }

    /**
     * @param  array<string, mixed>  $change  sections to replace
     */
    public function with(array $change): static
    {
        return $this->state(['details_encrypted' => [...self::complete(), ...$change]]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function complete(): array
    {
        $address = ['address_line_1' => '12 Residency Road', 'address_line_2' => null, 'city' => 'Bengaluru', 'state_code' => 'KA', 'postal_code' => '560025', 'country_code' => 'IN'];

        return [
            'personal' => ['salutation' => 'ms', 'date_of_birth' => '1996-04-18', 'gender' => 'female', 'marital_status' => 'single', 'nationality' => 'Indian', 'blood_group' => 'O+'],
            'address' => ['current' => $address, 'permanent' => $address],
            'family' => [['name' => 'Ramesh Verma', 'relation' => 'father', 'date_of_birth' => '1965-02-11', 'gender' => 'male', 'phone' => '9810000011', 'is_dependent' => true, 'occupation' => 'Retired']],
            'emergency_contact' => [['name' => 'Ramesh Verma', 'relation' => 'Father', 'phone' => '9810000011', 'alternate_phone' => null, 'email' => null]],
            'education' => [['qualification' => 'B.Tech', 'specialisation' => 'Computer Science', 'institution' => 'Example Institute of Technology', 'board_or_university' => 'Example University', 'year_started' => 2014, 'year_of_completion' => 2018, 'grade_or_score' => '8.4 CGPA', 'mode' => 'full_time', 'is_highest' => true]],
            'is_fresher' => false,
            'previous_employment' => [['employer' => 'Example Systems Pvt Ltd', 'designation' => 'Software Engineer', 'from_date' => '2018-07-02', 'to_date' => '2026-11-30', 'location' => 'Bengaluru', 'reason_for_leaving' => 'Better role']],
            'statutory' => ['pan' => 'ABCPV1234F', 'aadhaar_reference' => '123412341234', 'uan' => '100200300400', 'pf_number' => null, 'esic_number' => null],
        ];
    }
}
