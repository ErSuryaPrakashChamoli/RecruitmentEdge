<?php

namespace Tests;

use App\Models\Tenant;
use App\Services\Tenancy\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Carbon;

abstract class TestCase extends BaseTestCase
{
    /**
     * SaaS-1: the tenant a database test works in (the equivalent of Tenant #1). Tests that need
     * another tenant create it and enter it with TenantContext::run() / actInTenant().
     */
    protected ?Tenant $tenant = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (($testNow = self::pinnedNow()) !== null) {
            $this->travelTo($testNow);
        }

        if (in_array(RefreshDatabase::class, class_uses_recursive($this), true)) {
            $this->tenant = Tenant::factory()->create(['slug' => 'acme', 'name' => 'Acme Hiring']);
            $this->actInTenant($this->tenant);
        }
    }

    /**
     * With TEST_NOW pinned, travelling back returns to that instant, not to the real clock.
     */
    public function travelBack(): mixed
    {
        return ($testNow = self::pinnedNow()) !== null ? $this->travelTo($testNow) : parent::travelBack();
    }

    /**
     * Opt-in: TEST_NOW=2026-12-07T20:00:00Z runs the suite at that instant, e.g. inside the
     * 18:30–24:00 UTC window where the India business date is already tomorrow.
     */
    private static function pinnedNow(): ?Carbon
    {
        $testNow = getenv('TEST_NOW');

        return is_string($testNow) && $testNow !== '' ? Carbon::parse($testNow) : null;
    }

    /**
     * Makes $tenant the current tenant for the test's own code: TenantContext (models, roles,
     * jobs, tenant route defaults) and Filament's selected tenant (resource URLs, Livewire pages).
     */
    protected function actInTenant(Tenant $tenant): void
    {
        TenantContext::current()->setTenant($tenant);
        Filament::setTenant($tenant, isQuiet: true);
    }
}
