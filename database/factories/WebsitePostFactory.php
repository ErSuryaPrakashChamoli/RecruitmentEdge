<?php

namespace Database\Factories;

use App\Enums\WebsitePostStatus;
use App\Models\WebsitePost;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<WebsitePost>
 */
class WebsitePostFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $title = rtrim(fake()->sentence(5), '.');

        return [
            'slug' => Str::slug($title).'-'.Str::lower(Str::random(5)),
            'title' => $title,
            'excerpt' => fake()->sentence(14),
            'body' => '## '.fake()->sentence(4)."\n\n".fake()->paragraph(6),
            'category' => 'Hiring',
            'status' => WebsitePostStatus::Draft,
        ];
    }

    public function published(): static
    {
        return $this->state(fn (): array => ['status' => WebsitePostStatus::Published, 'published_at' => now()->subDay()]);
    }
}
