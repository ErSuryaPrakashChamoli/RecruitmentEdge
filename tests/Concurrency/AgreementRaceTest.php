<?php

use App\Enums\AgreementRenewal;
use App\Enums\AgreementStatus;
use App\Enums\PlatformRole;
use App\Models\AuditLog;
use App\Models\BillingAgreement;
use App\Models\BillingSubscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Platform\Commercial\PlanAssignmentService;
use App\Services\Platform\Commercial\PlanCatalogService;
use App\Services\Platform\PlatformAccess;
use App\Services\Platform\TenantCommercialService;
use App\Services\Tenancy\TenantContext;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concurrency\Race;

/*
 * Programme PB-006: commercial agreements under real two-transaction concurrency (MySQL 8.4) — two
 * approvers on the same proposal, two proposals for one tenant. AgreementService decides under the
 * tenant lock, then the agreement's: one wins, the other is refused, and the tenant ends with one
 * subscription billing one agreement. vendor/bin/pest -c phpunit.concurrency.xml
 */
beforeEach(function (): void {
    Race::prepareDatabase();
    Storage::fake('local');
    Mail::fake();
    app(PlanCatalogService::class)->sync();

    $this->tenant = Tenant::factory()->onPlan('growth')->create(['slug' => 'agr-'.Str::lower(Str::random(10))]);
    $operator = fn (PlatformRole $role): User => tap(TenantContext::current()->runWithoutTenant(fn () => User::factory()->create(['email' => $role->value.'.'.Str::lower(Str::random(10)).'@agreement-race.test'])), fn (User $user) => app(PlatformAccess::class)->grant($user, $role, 'Race rota'));
    $this->sales = $operator(PlatformRole::Sales);
    $this->finance = $operator(PlatformRole::Finance);
    $this->secondFinance = $operator(PlatformRole::Finance);
    $this->versionId = app(PlanAssignmentService::class)->latestVersion('growth')->id;
});

afterEach(function (): void {
    TenantContext::current()->setTenant(Tenant::query()->where('slug', 'concurrency')->firstOrFail());
});

function agreementRaceTerms(int $versionId, string $reference): array
{
    return ['reference' => $reference, 'plan_version_id' => $versionId, 'currency' => 'INR', 'interval' => 'month', 'amount' => '3000.00', 'starts_on' => today()->toDateString(), 'renewal' => AgreementRenewal::AutoRenew->value, 'payment_terms_days' => 30];
}

function agreementRaceIn(Tenant $tenant, Closure $callback): mixed
{
    return TenantContext::current()->run(Tenant::query()->findOrFail($tenant->id), $callback);
}

test('two approvers approve the same proposal at once: it is activated once, the second is refused', function (): void {
    $agreementId = app(TenantCommercialService::class)->proposeAgreement(Tenant::query()->findOrFail($this->tenant->id), agreementRaceTerms($this->versionId, 'MSA-R1'), 'Signed', $this->sales)->id;
    $approve = fn (int $userId) => fn () => app(TenantCommercialService::class)->approveAgreement(Tenant::query()->findOrFail($this->tenant->id), $agreementId, 'Checked', User::query()->findOrFail($userId));

    $race = Race::run(holder: $approve($this->finance->id), contender: $approve($this->secondFinance->id));

    expect($race['blocked'])->toBeTrue()
        ->and($race['exception'])->toBe(DomainException::class)
        ->and($race['message'])->toContain('only a proposal can be approved')
        ->and(agreementRaceIn($this->tenant, fn () => BillingAgreement::query()->findOrFail($agreementId)->status))->toBe(AgreementStatus::Active)
        ->and(agreementRaceIn($this->tenant, fn (): int => BillingSubscription::query()->count()))->toBe(1)
        ->and(agreementRaceIn($this->tenant, fn (): int => AuditLog::query()->where('action', 'agreement_activated')->count()))->toBe(1);
});

test('two proposals for one tenant at once: one waits for a decision, the other is refused', function (): void {
    $propose = fn (string $reference) => fn () => app(TenantCommercialService::class)->proposeAgreement(Tenant::query()->findOrFail($this->tenant->id), agreementRaceTerms($this->versionId, $reference), 'Signed', User::query()->findOrFail($this->sales->id));

    $race = Race::run(holder: $propose('MSA-A'), contender: $propose('MSA-B'));

    expect($race['blocked'])->toBeTrue()
        ->and($race['exception'])->toBe(DomainException::class)
        ->and($race['message'])->toContain('withdraw it before')
        ->and(agreementRaceIn($this->tenant, fn (): int => BillingAgreement::query()->where('status', AgreementStatus::Proposed->value)->count()))->toBe(1);
});
