<?php

use App\Enums\PlatformRole;
use App\Enums\WebsiteEnquiryStatus;
use App\Mail\WebsiteEnquiryMail;
use App\Models\AuditLog;
use App\Models\WebsiteEnquiry;
use App\Services\Website\WebsiteEnquiryService;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Platform\PlatformWorld;

/*
 * The "talk to sales" form: what is stored, what is refused, how bots and floods are stopped, and that nobody is
 * e-mailed unless the server names an address.
 */
beforeEach(function (): void {
    $this->withoutVite();
    Mail::fake();
});

/**
 * @param  array<string, mixed>  $changes
 */
function websiteEnquirySend(array $changes = []): TestResponse
{
    return test()->from('/contact')->post('/enquiry', $changes + [
        'name' => 'Asha Verma', 'email' => 'asha@northwind.test', 'company' => 'Northwind', 'job_title' => 'Head of talent',
        'phone' => '+91 98765 43210', 'team_size' => '51-200', 'message' => 'We hire across four cities.',
        'attribution' => json_encode(['utm_source' => 'linkedin', 'utm_campaign' => 'launch', 'landing' => '/', 'is_admin' => 'yes']),
    ]);
}

test('a message is stored with where it came from, and the visitor is thanked', function (): void {
    websiteEnquirySend()->assertRedirect(url('/contact').'#contact')->assertSessionHas('website.enquiry_sent', true);

    $enquiry = WebsiteEnquiry::query()->sole();

    expect($enquiry->only(['name', 'email', 'company', 'team_size', 'interest', 'source_path']))->toBe([
        'name' => 'Asha Verma', 'email' => 'asha@northwind.test', 'company' => 'Northwind', 'team_size' => '51-200', 'interest' => 'Demo', 'source_path' => '/contact',
    ])
        ->and($enquiry->status)->toBe(WebsiteEnquiryStatus::New)
        ->and($enquiry->attribution)->toBeJsonEquivalent(['utm_source' => 'linkedin', 'utm_campaign' => 'launch', 'landing' => '/'])
        ->and($enquiry->getAttributes())->not->toContain('127.0.0.1');

    Mail::assertNothingOutgoing();
    $this->get('/contact')->assertOk()->assertSee('Message received')->assertSee('data-ps-lead', false);
});

test('the configured address is told about a new enquiry, by a queued message', function (): void {
    config(['website.enquiries.notify' => 'sales@markedge.test']);

    websiteEnquirySend();

    Mail::assertQueued(WebsiteEnquiryMail::class, fn (WebsiteEnquiryMail $mail): bool => $mail->hasTo('sales@markedge.test'));
});

test('missing and invalid details come back to the form with what was typed', function (array $changes, string $field): void {
    // Read the errors off the page, not the session: asserting on the session here would use them up before the page does.
    websiteEnquirySend($changes)->assertRedirect('/contact');

    expect(WebsiteEnquiry::query()->count())->toBe(0);
    $this->get('/contact')->assertOk()->assertSee('id="enq-'.$field.'-error"', false)->assertSee('We hire across four cities.');
})->with([
    'no name' => [['name' => ''], 'name'],
    'no company' => [['company' => ''], 'company'],
    'not an address' => [['email' => 'asha'], 'email'],
    'a personal address' => [['email' => 'asha@gmail.com'], 'email'],
    'a personal address in another country' => [['email' => 'asha@yahoo.co.in'], 'email'],
    'a phone of words' => [['phone' => 'call me'], 'phone'],
]);

test('a bot that fills the hidden field is thanked and ignored', function (): void {
    websiteEnquirySend(['website' => 'https://spam.test'])->assertSessionHas('website.enquiry_sent', true);

    expect(WebsiteEnquiry::query()->count())->toBe(0);
});

test('a flood from one connection is stopped with a message on the form', function (): void {
    config(['website.enquiries.per_minute' => 2]);

    websiteEnquirySend();
    websiteEnquirySend();
    websiteEnquirySend()->assertRedirect(url('/contact').'#contact')->assertSessionHasErrors(['email' => 'Too many messages from your connection. Please try again later.'], null, 'enquiry');

    expect(WebsiteEnquiry::query()->count())->toBe(2);
});

test('erasing an enquiry leaves no personal details behind in the audit trail', function (): void {
    $sales = PlatformWorld::operator('sales@platform.test', PlatformRole::Sales);
    websiteEnquirySend();
    $enquiry = WebsiteEnquiry::query()->sole();

    app(WebsiteEnquiryService::class)->setStatus($enquiry, WebsiteEnquiryStatus::Contacted, $sales, 'Called back');
    app(WebsiteEnquiryService::class)->erase($enquiry, 'Asked for deletion', $sales);

    $rows = AuditLog::query()->withoutTenancy()->where('action', 'like', 'website_enquiry%')->orderBy('id')->get();

    expect(WebsiteEnquiry::query()->count())->toBe(0)
        ->and($rows->pluck('action')->all())->toBe(['website_enquiry_status_changed', 'website_enquiry_erased'])
        ->and($rows->pluck('tenant_id')->filter()->all())->toBe([])
        ->and($rows->toJson())->not->toContain('asha@northwind.test');
});

test('an export guards spreadsheet formulas', function (): void {
    $sales = PlatformWorld::operator('sales@platform.test', PlatformRole::Sales);
    websiteEnquirySend(['company' => '=HYPERLINK("https://evil.test")']);

    $export = app(WebsiteEnquiryService::class)->export(null, $sales);

    expect($export['rows'])->toHaveCount(1)
        ->and(collect($export['rows'][0])->filter(fn (mixed $cell): bool => is_string($cell) && str_starts_with($cell, '='))->all())->toBe([]);
});
