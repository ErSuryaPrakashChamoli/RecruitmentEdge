<?php

namespace Database\Factories;

use App\Enums\WebsiteEnquiryStatus;
use App\Models\WebsiteEnquiry;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WebsiteEnquiry>
 */
class WebsiteEnquiryFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->userName().'@example.com',
            'company' => fake()->company(),
            'job_title' => 'Head of Talent Acquisition',
            'team_size' => '51-200',
            'message' => fake()->sentence(12),
            'source_path' => '/contact',
            'status' => WebsiteEnquiryStatus::New,
        ];
    }
}
