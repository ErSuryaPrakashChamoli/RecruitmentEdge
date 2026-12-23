<?php

namespace Database\Factories;

use App\Enums\AssetRequestStatus;
use App\Enums\JoinerAsset;
use App\Models\CandidateJoining;
use App\Models\JoiningAssetRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<JoiningAssetRequest>
 */
class JoiningAssetRequestFactory extends Factory
{
    /**
     * Define the model's default state: a request the asset team has not answered yet.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'candidate_joining_id' => CandidateJoining::factory(),
            'status' => AssetRequestStatus::Requested,
            'items' => [
                ['asset' => JoinerAsset::Laptop->value, 'details' => null],
                ['asset' => JoinerAsset::EmailAccount->value, 'details' => null],
            ],
            'requested_at' => now(),
        ];
    }

    public function ready(): static
    {
        return $this->state(fn (): array => [
            'status' => AssetRequestStatus::Ready,
            'answered_at' => now(),
        ]);
    }

    public function notReady(): static
    {
        return $this->state(fn (): array => [
            'status' => AssetRequestStatus::NotReady,
            'not_ready_reason' => 'The laptop is still on its way.',
            'ready_expected_on' => now()->addDays(3)->toDateString(),
            'answered_at' => now(),
        ]);
    }
}
