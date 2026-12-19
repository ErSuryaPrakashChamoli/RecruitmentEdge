<?php

namespace Database\Factories;

use App\Models\WebsiteMedia;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<WebsiteMedia>
 */
class WebsiteMediaFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $key = Str::lower(Str::random(24)).'.png';

        return [
            'key' => $key,
            'title' => ucfirst(fake()->words(2, true)),
            'alt' => fake()->sentence(4),
            'original_name' => 'picture.png',
            'mime' => 'image/png',
            'bytes' => 2048,
            'width' => 1200,
            'height' => 630,
            'path' => 'website/'.$key,
        ];
    }
}
