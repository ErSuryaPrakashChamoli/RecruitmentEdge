<?php

namespace Database\Factories;

use App\Enums\EmploymentType;
use App\Enums\PayBasis;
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
     * A consultant's: referral fees less TDS, nothing statutory, for the employment type Consultant. On commission, the
     * referral fees are the business typed on the offer times the commission percent typed there.
     */
    public function consultant(PayBasis $basis = PayBasis::Fixed): static
    {
        return $this->state([
            ...self::preset($basis === PayBasis::Commission ? 'consultant_commission' : 'consultant_fixed'),
            'pay_basis' => $basis,
            'applies_to' => ['employment_types' => [EmploymentType::Consultant->value]],
        ]);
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
