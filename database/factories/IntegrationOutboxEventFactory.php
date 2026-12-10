<?php

namespace Database\Factories;

use App\Enums\HumiqEventType;
use App\Enums\IntegrationOutboxStatus;
use App\Models\IntegrationConnection;
use App\Models\IntegrationOutboxEvent;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A HumIQ outbox event due now, on a HumIQ connection, with a minimal offer.released body — for
 * delivery tests. Real events are written by HumiqOutbox inside the recruitment change.
 *
 * @extends Factory<IntegrationOutboxEvent>
 */
class IntegrationOutboxEventFactory extends Factory
{
    public function definition(): array
    {
        $offer = 'OFF-'.Str::upper(Str::random(6));

        return [
            'integration_connection_id' => IntegrationConnection::factory()->humiq(),
            'event_id' => (string) Str::uuid(),
            'event_type' => HumiqEventType::OfferReleased,
            'aggregate_type' => 'offer',
            'aggregate_id' => fake()->numberBetween(1, 1_000_000),
            'ordering_key' => 'candidate:'.fake()->unique()->numberBetween(1, 1_000_000),
            'candidate_reference' => 'CAN-'.Str::upper(Str::random(6)),
            'application_reference' => 'APP-'.Str::upper(Str::random(6)),
            'payload' => [
                'candidate' => ['id' => 'CAN-TEST', 'first_name' => 'Test', 'middle_name' => null, 'last_name' => 'Candidate'],
                'application_id' => 'APP-TEST',
                'requisition_id' => 'REQ-TEST',
                'offer' => ['id' => $offer, 'status' => 'released'],
                'position' => [],
                'manager' => null,
            ],
            'occurred_at' => now(),
            'status' => IntegrationOutboxStatus::Pending,
            'next_retry_at' => now(),
        ];
    }

    public function failed(string $code = 'validation_failed', int $status = 422): static
    {
        return $this->state(fn (): array => ['status' => IntegrationOutboxStatus::Failed])
            ->afterCreating(fn (IntegrationOutboxEvent $event) => $event->forceFill([
                'attempts' => 1, 'last_response_status' => $status, 'last_error_code' => $code, 'last_error_message' => 'Refused by HumIQ.', 'failed_at' => now(),
            ])->save());
    }
}
