<?php

namespace Database\Factories;

use App\Models\InterviewScorecard;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<InterviewScorecard>
 */
class InterviewScorecardFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Panel Round',
            'code' => strtoupper(fake()->unique()->bothify('RND-???###')),
            'factors' => InterviewScorecard::GENERAL_FACTORS,
            'weight' => InterviewScorecard::DEFAULT_WEIGHT,
            'is_active' => true,
        ];
    }

    /**
     * @param  array<string, int>  $factors  factor name => weightage
     */
    public function rating(array $factors): static
    {
        return $this->state(['factors' => collect($factors)
            ->map(fn (int $weight, string $name): array => ['key' => Str::slug($name, '_'), 'name' => $name, 'weight' => $weight, 'description' => null])
            ->values()
            ->all()]);
    }

    public function default(): static
    {
        return $this->state(['is_default' => true]);
    }
}
