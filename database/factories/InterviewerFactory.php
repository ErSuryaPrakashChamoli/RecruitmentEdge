<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\Interviewer;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Interviewer>
 */
class InterviewerFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(),
            'is_active' => true,
        ];
    }

    /**
     * An interviewer can sign in: only they can give the feedback, so nobody without a login is given an interview.
     */
    public function configure(): static
    {
        return $this->afterCreating(function (Interviewer $interviewer): void {
            if ($interviewer->employee->user === null) {
                User::factory()->create(['employee_id' => $interviewer->employee_id]);
                $interviewer->unsetRelation('employee');
            }
        });
    }

    public function withoutLogin(): static
    {
        return $this->withoutAfterCreating();
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => ['is_active' => false]);
    }
}
