<?php

use App\Enums\BillingInterval;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use App\Enums\PlatformRole;
use App\Enums\SubscriptionSource;
use App\Models\AuditLog;
use App\Models\BillingInvoice;
use App\Models\BillingPayment;
use App\Models\BillingPrice;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Billing\Money;
use App\Services\Billing\PaymentService;
use App\Services\Billing\PriceCatalogService;
use App\Services\Billing\SubscriptionService;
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
 * Platform commercial UI: the panel's whole-balance payment and whole-remainder refund under real
 * two-transaction concurrency (MySQL 8.4, REPEATABLE READ) — a double submission from two tabs or
 * a retried request. TenantCommercialService takes the amount from the stored record; PaymentService
 * decides under the tenant, invoice and payment locks, so the second submission waits and settles on
 * the committed outcome. vendor/bin/pest -c phpunit.concurrency.xml
 */
beforeEach(function (): void {
    Race::prepareDatabase();
    Storage::fake('local');
    Mail::fake();
    config(['billing.provider' => 'fake', 'billing.providers.fake.webhook_secret' => 'whsec_race']);
    app(PlanCatalogService::class)->sync();

    $price = app(PriceCatalogService::class)->publish(app(PlanAssignmentService::class)->latestVersion('growth'), Money::parse('4999.00', 'INR'), BillingInterval::Month);
    $this->tenant = Tenant::factory()->onPlan('growth')->create(['slug' => 'pcom-'.Str::lower(Str::random(10))]);
    $this->administrator = TenantContext::current()->runWithoutTenant(fn () => User::factory()->create(['email' => 'op.'.Str::lower(Str::random(10)).'@platform-commercial-race.test']));
    app(PlatformAccess::class)->grant($this->administrator, PlatformRole::Administrator, 'Race rota');

    app(SubscriptionService::class)->subscribe(Tenant::query()->findOrFail($this->tenant->id), SubscriptionSource::Manual, 'Contract signed', price: BillingPrice::query()->findOrFail($price->id));
    $this->invoiceId = platformCommercialRaceIn($this->tenant, fn (): int => BillingInvoice::query()->latest('id')->firstOrFail()->id);
});

afterEach(function (): void {
    TenantContext::current()->setTenant(Tenant::query()->where('slug', 'concurrency')->firstOrFail());
});

function platformCommercialRaceIn(Tenant $tenant, Closure $callback): mixed
{
    return TenantContext::current()->run(Tenant::query()->findOrFail($tenant->id), $callback);
}

function platformCommercialRaceAudits(Tenant $tenant, string $action): int
{
    return platformCommercialRaceIn($tenant, fn (): int => AuditLog::query()->where('action', $action)->count());
}

test('two whole-balance payments recorded from the panel at once: one payment, the invoice is paid once, the second is refused', function (): void {
    // Both submissions read the same balance before either commits; each reloads the tenant and
    // the operator, as a new request would.
    $pay = fn () => app(TenantCommercialService::class)->recordFullPayment(Tenant::query()->findOrFail($this->tenant->id), $this->invoiceId, 'NEFT UTR 1', 'Bank transfer', User::query()->findOrFail($this->administrator->id));

    $race = Race::run(holder: $pay, contender: $pay);

    $invoice = platformCommercialRaceIn($this->tenant, fn (): BillingInvoice => BillingInvoice::query()->findOrFail($this->invoiceId));

    expect($race['blocked'])->toBeTrue()
        ->and($race['completed'])->toBeFalse()
        ->and($race['exception'])->toBe(DomainException::class)
        ->and($race['message'])->toBe('The invoice is not due.')
        ->and(platformCommercialRaceIn($this->tenant, fn (): int => BillingPayment::query()->where('billing_invoice_id', $this->invoiceId)->count()))->toBe(1)
        ->and($invoice->status)->toBe(InvoiceStatus::Paid)
        ->and($invoice->amount_paid_minor)->toBe($invoice->total_minor)
        ->and(platformCommercialRaceAudits($this->tenant, 'payment_recorded_manually'))->toBe(1);
});

test('two whole-remainder refunds from the panel at once: the payment is refunded once', function (): void {
    $invoice = platformCommercialRaceIn($this->tenant, fn (): BillingInvoice => BillingInvoice::query()->findOrFail($this->invoiceId));
    $paymentId = app(PaymentService::class)->recordManualPayment($invoice, $invoice->amountDue(), 'NEFT UTR 1', 'Bank transfer')->id;
    $refund = fn () => app(TenantCommercialService::class)->refundRemaining(Tenant::query()->findOrFail($this->tenant->id), $paymentId, 'Goodwill', User::query()->findOrFail($this->administrator->id));

    $race = Race::run(holder: $refund, contender: $refund);

    $payment = platformCommercialRaceIn($this->tenant, fn (): BillingPayment => BillingPayment::query()->findOrFail($paymentId));

    // Billing Reliability (G2): the second operator is told nothing was refunded, and only the
    // applied refund is audited as requested.
    expect($race['blocked'])->toBeTrue()
        ->and($race['completed'])->toBeFalse()
        ->and($race['exception'])->toBe(DomainException::class)
        ->and($payment->status)->toBe(PaymentStatus::Refunded)
        ->and($payment->amount_refunded_minor)->toBe($payment->amount_minor)
        ->and(platformCommercialRaceAudits($this->tenant, 'payment_refunded'))->toBe(1)
        ->and(platformCommercialRaceAudits($this->tenant, 'payment_refund_requested'))->toBe(1);
});

/**
 * The amounts recorded on payment_refund_requested audits, in order.
 *
 * @return list<string>
 */
function platformCommercialRaceRefundAmounts(Tenant $tenant): array
{
    return platformCommercialRaceIn($tenant, fn (): array => AuditLog::query()->where('action', 'payment_refund_requested')->orderBy('id')->get()->map(fn (AuditLog $audit): string => (string) $audit->changes['amount'])->all());
}

test('a whole-balance payment from the panel racing a part payment from the command line pays exactly what remains', function (): void {
    // Billing Reliability (G3): the panel reads the balance before the part payment commits; the
    // balance it pays must be decided under the invoice lock, after the part payment.
    $part = fn () => app(PaymentService::class)->recordManualPayment(platformCommercialRaceIn($this->tenant, fn (): BillingInvoice => BillingInvoice::query()->findOrFail($this->invoiceId)), Money::parse('1000.00', 'INR'), 'NEFT UTR part', 'Part payment');
    $whole = fn () => app(TenantCommercialService::class)->recordFullPayment(Tenant::query()->findOrFail($this->tenant->id), $this->invoiceId, 'NEFT UTR rest', 'Balance', User::query()->findOrFail($this->administrator->id));

    $race = Race::run(holder: $part, contender: $whole);

    $invoice = platformCommercialRaceIn($this->tenant, fn (): BillingInvoice => BillingInvoice::query()->findOrFail($this->invoiceId));
    $paid = platformCommercialRaceIn($this->tenant, fn (): int => (int) BillingPayment::query()->where('billing_invoice_id', $this->invoiceId)->sum('amount_minor'));

    expect($race['blocked'])->toBeTrue()
        ->and($race['completed'])->toBeTrue()
        ->and($paid)->toBe($invoice->total_minor)
        ->and($invoice->status)->toBe(InvoiceStatus::Paid)
        ->and($invoice->amount_paid_minor)->toBe($invoice->total_minor)
        ->and(platformCommercialRaceAudits($this->tenant, 'billing_overpayment'))->toBe(0);
});

test('a whole-remainder refund from the panel racing a part refund from the command line refunds only what remains', function (): void {
    $invoice = platformCommercialRaceIn($this->tenant, fn (): BillingInvoice => BillingInvoice::query()->findOrFail($this->invoiceId));
    $paymentId = app(PaymentService::class)->recordManualPayment($invoice, $invoice->amountDue(), 'NEFT UTR 1', 'Bank transfer')->id;
    $part = fn () => app(PaymentService::class)->refund(platformCommercialRaceIn($this->tenant, fn (): BillingPayment => BillingPayment::query()->findOrFail($paymentId)), Money::parse('1000.00', 'INR'), 'Part refund');
    $rest = fn () => app(TenantCommercialService::class)->refundRemaining(Tenant::query()->findOrFail($this->tenant->id), $paymentId, 'Refund the rest', User::query()->findOrFail($this->administrator->id));

    $race = Race::run(holder: $part, contender: $rest);

    $payment = platformCommercialRaceIn($this->tenant, fn (): BillingPayment => BillingPayment::query()->findOrFail($paymentId));

    expect($race['blocked'])->toBeTrue()
        ->and($race['completed'])->toBeTrue()
        ->and($payment->status)->toBe(PaymentStatus::Refunded)
        ->and($payment->amount_refunded_minor)->toBe($payment->amount_minor)
        ->and(platformCommercialRaceRefundAmounts($this->tenant))->toBe(['1000.00', $payment->amount()->minus(Money::parse('1000.00', 'INR'))->decimal()]);
});

test('two part refunds at once that together exceed the payment: the second is refused', function (): void {
    $invoice = platformCommercialRaceIn($this->tenant, fn (): BillingInvoice => BillingInvoice::query()->findOrFail($this->invoiceId));
    $paymentId = app(PaymentService::class)->recordManualPayment($invoice, $invoice->amountDue(), 'NEFT UTR 1', 'Bank transfer')->id;
    $refund = fn () => app(PaymentService::class)->refund(platformCommercialRaceIn($this->tenant, fn (): BillingPayment => BillingPayment::query()->findOrFail($paymentId)), Money::parse('3000.00', 'INR'), 'Part refund');

    $race = Race::run(holder: $refund, contender: $refund);

    $payment = platformCommercialRaceIn($this->tenant, fn (): BillingPayment => BillingPayment::query()->findOrFail($paymentId));

    expect($race['blocked'])->toBeTrue()
        ->and($race['completed'])->toBeFalse()
        ->and($race['exception'])->toBe(DomainException::class)
        ->and($race['message'])->toContain('Only up to')
        ->and($payment->amount_refunded_minor)->toBe(300000)
        ->and($payment->status)->toBe(PaymentStatus::PartiallyRefunded)
        ->and(platformCommercialRaceRefundAmounts($this->tenant))->toBe(['3000.00']);
});
