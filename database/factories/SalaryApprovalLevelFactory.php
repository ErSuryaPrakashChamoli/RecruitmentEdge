<?php

namespace Database\Factories;

use App\Enums\SalaryApprover;
use App\Models\SalaryApprovalLevel;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SalaryApprovalLevel>
 */
class SalaryApprovalLevelFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'position' => fn (): int => (int) SalaryApprovalLevel::query()->max('position') + 1,
            'name' => ucfirst(fake()->words(2, true)),
            'approver' => SalaryApprover::Manager,
        ];
    }

    public function people(User ...$people): static
    {
        return $this->state(['approver' => SalaryApprover::People, 'user_ids' => array_map(fn (User $user): int => $user->id, $people)]);
    }

    public function role(string $key): static
    {
        return $this->state(['approver' => SalaryApprover::Role, 'role_key' => $key]);
    }
}
