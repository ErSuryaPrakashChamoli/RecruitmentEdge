<?php

namespace Database\Factories;

use App\Enums\ShiftType;
use App\Models\Shift;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Shift>
 */
class ShiftFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->randomElement(['General', 'Morning', 'Evening']),
            'code' => strtoupper(fake()->unique()->bothify('SFT-???###')),
            'type' => ShiftType::Fixed,
            'start_time' => '09:00:00',
            'end_time' => '18:00:00',
            'full_day_minutes' => 480,
            'break_minutes' => 60,
            'is_active' => true,
        ];
    }

    public function night(): static
    {
        return $this->state(['name' => 'Night', 'start_time' => '22:00:00', 'end_time' => '07:00:00']);
    }

    public function flexible(): static
    {
        return $this->state(['name' => 'Flexible', 'type' => ShiftType::Flexible, 'start_time' => null, 'end_time' => null]);
    }
}
