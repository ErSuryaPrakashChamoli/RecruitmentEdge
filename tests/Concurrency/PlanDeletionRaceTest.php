<?php

use App\Enums\PlanStatus;
use App\Enums\PlatformRole;
use App\Models\Plan;
use App\Models\PlanVersion;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Platform\Commercial\PlanCatalog;
use App\Services\Platform\Commercial\PlanCatalogService;
use App\Services\Platform\PlatformAccess;
use App\Services\Platform\TenantCommercialService;
use App\Services\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concurrency\Race;

/*
 * Plan catalog fix: deleting an unused plan while a tenant is being given it, under real
 * two-transaction concurrency (MySQL 8.4). Whichever commits first wins: an assignment made first
 * makes the deletion refuse; a deletion made first makes the assignment fail on the RESTRICT foreign
 * key. Never an orphaned assignment, never a half-deleted plan. vendor/bin/pest -c phpunit.concurrency.xml
 */
beforeEach(function (): void {
    Race::prepareDatabase();
    Storage::fake('local');
    Mail::fake();
    app(PlanCatalogService::class)->sync();

    $this->tenant = Tenant::factory()->onPlan('growth')->create(['slug' => 'pdel-'.Str::lower(Str::random(10))]);
    $this->administrator = TenantContext::current()->runWithoutTenant(fn () => User::factory()->create(['email' => 'op.'.Str::lower(Str::random(10)).'@plan-deletion-race.test']));
    app(PlatformAccess::class)->grant($this->administrator, PlatformRole::Administrator, 'Race rota');
    $this->code = 'pilot-'.Str::lower(Str::random(8));
    $this->versionId = app(TenantCommercialService::class)->createPlan($this->code, 'Pilot', null, PlanStatus::Internal, PlanCatalog::definitions()['starter']['versions'][1], null, $this->administrator)->id;
});

afterEach(function (): void {
    TenantContext::current()->setTenant(Tenant::query()->where('slug', 'concurrency')->firstOrFail());
});

function planDeletionRaceAssign(int $tenantId, string $code, int $operatorId): void
{
    app(TenantCommercialService::class)->assignPlan(Tenant::query()->findOrFail($tenantId), $code, 'Pilot for this customer', User::query()->findOrFail($operatorId), allowInternal: true);
}

test('a tenant given the plan while it is being deleted: the deletion waits, then refuses; the plan and the assignment stay', function (): void {
    $race = Race::run(
        holder: fn () => planDeletionRaceAssign($this->tenant->id, $this->code, $this->administrator->id),
        contender: fn () => app(TenantCommercialService::class)->deletePlan($this->code, $this->code, 'Unused', User::query()->findOrFail($this->administrator->id)),
    );

    expect($race['blocked'])->toBeTrue()
        ->and($race['exception'])->toBe(DomainException::class)
        ->and($race['message'])->toContain('assigned to 1 tenant(s)')
        ->and(Plan::query()->where('code', $this->code)->exists())->toBeTrue()
        ->and(DB::table('tenant_plan_assignments')->where('plan_version_id', $this->versionId)->where('tenant_id', $this->tenant->id)->exists())->toBeTrue();
});

test('the plan deleted while a tenant is being given it: the assignment fails on the foreign key; nothing is orphaned', function (): void {
    $race = Race::run(
        holder: fn () => app(TenantCommercialService::class)->deletePlan($this->code, $this->code, 'Unused', $this->administrator),
        contender: fn () => planDeletionRaceAssign($this->tenant->id, $this->code, $this->administrator->id),
    );

    expect($race['blocked'])->toBeTrue()
        ->and($race['completed'])->toBeFalse()
        ->and($race['exception'])->not->toBeNull()
        ->and(Plan::query()->where('code', $this->code)->exists())->toBeFalse()
        ->and(PlanVersion::query()->whereKey($this->versionId)->exists())->toBeFalse()
        ->and(DB::table('tenant_plan_assignments')->where('plan_version_id', $this->versionId)->where('tenant_id', $this->tenant->id)->exists())->toBeFalse();
});
