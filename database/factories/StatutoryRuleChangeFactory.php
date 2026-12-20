<?php

namespace Database\Factories;

use App\Enums\StatutoryItem;
use App\Models\StatutoryRuleChange;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StatutoryRuleChange>
 */
class StatutoryRuleChangeFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => StatutoryItem::ProfessionalTax->value,
            'state' => 'MH',
            'effective_from' => now()->subDay()->toDateString(),
            'parameters' => ['slabs' => [[10000, 0], [null, 250]]],
            'source' => 'State gazette',
        ];
    }
}
