<?php

namespace Database\Factories;

use App\Models\Offer;
use App\Models\OfferAcceptance;
use App\Models\OfferLetter;
use App\Services\OfferResponseService;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<OfferAcceptance>
 */
class OfferAcceptanceFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'offer_id' => Offer::factory(),
            'offer_letter_id' => fn (array $attributes): int => OfferLetter::factory()->create(['offer_id' => $attributes['offer_id']])->id,
            'revision' => 1,
            'consent' => OfferResponseService::CONSENT,
            'signature_path' => OfferAcceptance::DIRECTORY.'/'.Str::uuid().'.png',
            'signature_sha256' => hash('sha256', 'png'),
            'proved_by' => 'emailed link',
            'signed_at' => now(),
            'signed_letter_status' => OfferAcceptance::PENDING,
        ];
    }
}
