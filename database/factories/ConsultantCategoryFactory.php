<?php

namespace Database\Factories;

use App\Models\ConsultantCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ConsultantCategory>
 */
class ConsultantCategoryFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Category '.fake()->unique()->bothify('??-###'),
            'description' => 'Individual lead partner',
            'target' => (string) fake()->numberBetween(5, 50),
            'target_unit' => 'qualified leads',
            'target_period' => 'month',
            'qualifying_basis' => 'Leads logged in and passing the first check',
            'referral_fee' => (string) fake()->numberBetween(2, 20).'00',
            'referral_fee_basis' => 'per disbursed loan',
            'sort_order' => 0,
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => ['is_active' => false]);
    }
}
