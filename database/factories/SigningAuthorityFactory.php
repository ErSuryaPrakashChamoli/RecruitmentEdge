<?php

namespace Database\Factories;

use App\Models\SigningAuthority;
use App\Services\Tenancy\TenantStorage;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * @extends Factory<SigningAuthority>
 */
class SigningAuthorityFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'designation' => fake()->jobTitle(),
            'signature_path' => null,
            'is_active' => true,
        ];
    }

    /**
     * With a signature of their own on the private disk; fake that disk first.
     */
    public function signed(): static
    {
        return $this->state(function (): array {
            $path = TenantStorage::path(SigningAuthority::FILE_DIRECTORY).'/'.Str::uuid().'.png';
            Storage::disk('local')->put($path, UploadedFile::fake()->image('signature.png', fake()->unique()->numberBetween(200, 400), 100)->getContent());

            return ['signature_path' => $path];
        });
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => ['is_active' => false]);
    }
}
