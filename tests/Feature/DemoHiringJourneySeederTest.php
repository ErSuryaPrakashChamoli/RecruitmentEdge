<?php

use App\Enums\ApplicationStatus;
use App\Enums\JoiningStatus;
use App\Enums\OfferStatus;
use App\Models\CandidateApplication;
use App\Models\CandidateJoining;
use App\Models\Interview;
use App\Models\Offer;
use App\Models\Tenant;
use App\Services\Tenancy\TenantContext;
use Database\Seeders\DemoHiringJourneySeeder;
use Database\Seeders\DemoTenantSeeder;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('local');
    config(['platform.demo' => ['slug' => 'demo', 'password' => 'Demo-Pass-2026!', 'email_domain' => 'demo.invalid']]);
});

test('it adds a candidate at each later step of hiring, once', function (): void {
    $this->seed([DemoTenantSeeder::class, DemoHiringJourneySeeder::class]);
    $this->seed(DemoHiringJourneySeeder::class);

    TenantContext::current()->run(Tenant::query()->where('slug', 'demo')->sole(), function (): void {
        expect(Interview::query()->count())->toBe(7)
            ->and(CandidateApplication::query()->where('status', ApplicationStatus::Rejected)->count())->toBe(1)
            ->and(Offer::query()->orderBy('id')->get()->pluck('status')->all())->toBe([OfferStatus::Released, OfferStatus::Accepted, OfferStatus::Accepted])
            ->and(CandidateJoining::query()->orderBy('id')->get()->pluck('status')->all())->toBe([JoiningStatus::Expected, JoiningStatus::Joined]);
    });
});

test('it needs the demo tenant, and is refused in production', function (): void {
    expect(fn () => app(DemoHiringJourneySeeder::class)->run())->toThrow(RuntimeException::class, 'run DemoTenantSeeder first');

    app()['env'] = 'production';
    expect(fn () => app(DemoHiringJourneySeeder::class)->run())->toThrow(RuntimeException::class, 'never seeded in production');
});
