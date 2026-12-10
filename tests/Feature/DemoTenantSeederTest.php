<?php

use App\Enums\CandidateStage;
use App\Enums\TenantStatus;
use App\Models\CandidateApplication;
use App\Models\RecruitmentRequisition;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Tenancy\TenantContext;
use Database\Seeders\DemoTenantSeeder;
use Illuminate\Support\Facades\Hash;

/*
 * Programme Phase 3 (PB-024): the internal demo / QA tenant — synthetic people for each kind of user
 * and a small recruitment story, through the product's own services; never in production; a second
 * run adds nothing.
 */
beforeEach(function (): void {
    config(['platform.demo' => ['slug' => 'demo', 'password' => 'Demo-Pass-2026!', 'email_domain' => 'demo.invalid']]);
});

function demoTenantIn(Closure $callback): mixed
{
    return TenantContext::current()->run(Tenant::query()->where('slug', 'demo')->firstOrFail(), $callback);
}

test('it builds a usable demo tenant with a team per role and a pipeline story', function (): void {
    $this->seed(DemoTenantSeeder::class);

    $tenant = Tenant::query()->where('slug', 'demo')->sole();
    $people = collect(['owner', 'hrhead', 'manager', 'recruiter', 'recruiter2', 'interviewer', 'viewer'])->mapWithKeys(fn (string $local): array => [$local => User::query()->whereEmailIs("{$local}@demo.invalid")->sole()]);

    expect($tenant->status)->toBe(TenantStatus::Active)
        ->and($people->every(fn (User $user): bool => $user->canAccessTenant($tenant) && Hash::check('Demo-Pass-2026!', $user->password)))->toBeTrue()
        ->and(demoTenantIn(fn (): array => [
            $people['owner']->fresh()->hasRole('chro'),
            $people['hrhead']->fresh()->hasRole('vp_hr'),
            $people['manager']->fresh()->hasRole('manager'),
            $people['recruiter']->fresh()->hasRole('recruiter'),
            $people['viewer']->fresh()->can('requisitions.create'),
        ]))->toBe([true, true, true, true, false])
        ->and(demoTenantIn(fn (): int => RecruitmentRequisition::query()->count()))->toBe(3)
        ->and(demoTenantIn(fn (): array => CandidateApplication::query()->orderBy('id')->pluck('current_stage')->map(fn (CandidateStage $stage): string => $stage->value)->all()))
        ->toBe(['sourced', 'connected', 'screened', 'shortlisted', 'interested', 'shortlisted', 'sourced']);
});

test('a second run adds nothing', function (): void {
    $this->seed(DemoTenantSeeder::class);
    $counts = fn (): array => [User::query()->count(), demoTenantIn(fn (): int => CandidateApplication::query()->count()), demoTenantIn(fn (): int => RecruitmentRequisition::query()->count())];
    $before = $counts();

    $this->seed(DemoTenantSeeder::class);

    expect($counts())->toBe($before);
});

test('it is refused in production, and without an acceptable shared password', function (): void {
    config(['platform.demo.password' => 'short']);
    expect(fn () => $this->seed(DemoTenantSeeder::class))->toThrow(DomainException::class, 'DEMO_PASSWORD');

    app()['env'] = 'production';
    config(['platform.demo.password' => 'Demo-Pass-2026!']);
    // Called directly: db:seed in production would first ask for confirmation (--force skips it).
    expect(fn () => app(DemoTenantSeeder::class)->run())->toThrow(RuntimeException::class, 'never seeded in production')
        ->and(Tenant::query()->where('slug', 'demo')->exists())->toBeFalse();
});
