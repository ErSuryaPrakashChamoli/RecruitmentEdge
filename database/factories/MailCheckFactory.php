<?php

namespace Database\Factories;

use App\Enums\MailCheckKind;
use App\Enums\MailCheckOutcome;
use App\Models\MailCheck;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MailCheck>
 */
class MailCheckFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kind' => MailCheckKind::ConnectionTest,
            'outcome' => MailCheckOutcome::Passed,
            'mailer' => 'smtp',
            'host' => 'smtp.example.com',
            'port' => 587,
            'encryption' => 'STARTTLS',
            'username' => fake()->safeEmail(),
            'from_address' => fake()->safeEmail(),
            'message' => 'Connected and signed in.',
            'duration_ms' => fake()->numberBetween(80, 900),
        ];
    }

    public function failed(string $message = 'Connection could not be established with host "smtp.example.com:587": Connection refused'): static
    {
        return $this->state(['outcome' => MailCheckOutcome::Failed, 'message' => $message]);
    }

    public function deliveryError(string $message = 'Expected response code "250" but got code "550".'): static
    {
        return $this->state(['kind' => MailCheckKind::DeliveryError, 'outcome' => MailCheckOutcome::Failed, 'message' => $message, 'last_seen_at' => now()]);
    }
}
