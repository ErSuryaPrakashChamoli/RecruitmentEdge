<?php

namespace Database\Factories;

use App\Enums\WebsiteRevisionStatus;
use App\Models\WebsiteRevision;
use App\Services\Website\SiteDefaults;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WebsiteRevision>
 */
class WebsiteRevisionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'status' => WebsiteRevisionStatus::Draft,
            'content' => SiteDefaults::content(),
        ];
    }

    public function published(): static
    {
        return $this->state(fn (): array => ['status' => WebsiteRevisionStatus::Published, 'published_at' => now()]);
    }
}
