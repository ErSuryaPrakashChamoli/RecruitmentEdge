<?php

namespace Database\Factories;

use App\Models\SalaryStructure;
use App\Services\Salary\SalaryStructureDefinition;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SalaryStructure>
 */
class SalaryStructureFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => ucfirst(fake()->unique()->words(2, true)).' structure',
            ...self::preset('standard'),
            'is_default' => false,
            'is_active' => true,
        ];
    }

    /**
     * The structure offers get when none is made for their position.
     */
    public function default(): static
    {
        return $this->state(['is_default' => true]);
    }

    /**
     * Basic is half of the CTC but at least ₹25,000, HRA half of Basic.
     */
    public function minimumBasic(): static
    {
        return $this->state(self::preset('minimum_basic'));
    }

    /**
     * @return array{components: array<int, array<string, mixed>>, statutory: array<string, array<string, mixed>>}
     */
    private static function preset(string $preset): array
    {
        ['components' => $components, 'statutory' => $statutory] = SalaryStructureDefinition::presets()[$preset];

        return ['components' => $components, 'statutory' => $statutory];
    }
}
