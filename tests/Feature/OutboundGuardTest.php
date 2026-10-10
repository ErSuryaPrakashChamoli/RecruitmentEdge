<?php

use App\Enums\CommunicationChannel;
use App\Models\CandidateCommunication;
use App\Services\Communication\SendTimeGuard;
use App\Services\Operations\ProductionPreflight;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;

/*
 * Programme Phase 3 (PB-016, decision PD-07): outside production nothing reaches a real person by
 * default — mail is redirected to the test inbox or not sent, SMS and WhatsApp go only to allowed
 * numbers, and a blocked candidate message says why. Production must not run with the guard on,
 * staging must not run with it off.
 */
beforeEach(function (): void {
    config(['communications.outbound_guard' => ['enabled' => true, 'allow_emails' => ['qa@hire.test', '@sandbox.hire.test'], 'allow_phones' => ['+91 98765 43210'], 'redirect_mail_to' => null]]);
});

/**
 * @return list<Email>
 */
function outboundGuardSentMail(): array
{
    return collect(Mail::mailer('array')->getSymfonyTransport()->messages())->map(fn ($sent) => $sent->getOriginalMessage())->all();
}

test('mail to an allowed address or domain goes out; mail to anyone else is not sent', function (): void {
    Mail::mailer('array')->raw('Allowed', fn ($message) => $message->to('qa@hire.test')->subject('One'));
    Mail::mailer('array')->raw('Allowed domain', fn ($message) => $message->to('Lead@Sandbox.Hire.test')->subject('Two'));
    Mail::mailer('array')->raw('A real candidate', fn ($message) => $message->to('priya@example.com')->subject('Three'));

    expect(collect(outboundGuardSentMail())->map(fn ($email) => $email->getSubject())->all())->toBe(['One', 'Two']);
});

test('with a test inbox, mail to anyone else is redirected there and keeps its original recipients in a header', function (): void {
    config(['communications.outbound_guard.redirect_mail_to' => 'inbox@qa.hire.test']);

    Mail::mailer('array')->raw('Interview invite', fn ($message) => $message->to('priya@example.com')->cc('manager@client.example')->subject('Invite'));

    $sent = outboundGuardSentMail()[0];
    expect(array_map(fn ($address) => $address->getAddress(), $sent->getTo()))->toBe(['inbox@qa.hire.test'])
        ->and($sent->getCc())->toBe([])
        ->and($sent->getHeaders()->get('X-Outbound-Guard-Original-To')->getBodyAsString())->toBe('priya@example.com, manager@client.example');
});

test('with the guard off (production) mail goes to its recipients', function (): void {
    config(['communications.outbound_guard.enabled' => false]);

    Mail::mailer('array')->raw('Hello', fn ($message) => $message->to('priya@example.com')->subject('Real'));

    expect(array_map(fn ($address) => $address->getAddress(), outboundGuardSentMail()[0]->getTo()))->toBe(['priya@example.com']);
});

test('a candidate SMS to a number not on the allow-list is blocked with the reason; an allowed number is not', function (): void {
    $guard = app(SendTimeGuard::class);
    $blocked = CandidateCommunication::factory()->create(['channel' => CommunicationChannel::Sms, 'recipient' => '+44 7700 900123']);
    $allowed = CandidateCommunication::factory()->create(['channel' => CommunicationChannel::Sms, 'recipient' => '+919876543210']);
    $email = CandidateCommunication::factory()->create(['channel' => CommunicationChannel::Email, 'recipient' => 'priya@example.com']);

    // A fragment of an allowed number is not that number.
    $fragment = CandidateCommunication::factory()->create(['channel' => CommunicationChannel::Sms, 'recipient' => '43210']);

    expect($guard->suppressionReason($blocked))->toContain('Outbound guard')
        ->and($guard->suppressionReason($fragment))->toContain('Outbound guard')
        ->and((string) $guard->suppressionReason($allowed))->not->toContain('Outbound guard')
        ->and($guard->suppressionReason($email))->toContain('Outbound guard');

    // An email that will be redirected to the test inbox may go on.
    config(['communications.outbound_guard.redirect_mail_to' => 'inbox@qa.hire.test']);
    expect((string) $guard->suppressionReason($email))->not->toContain('Outbound guard');
});

test('staging refuses to start with the guard off; development is warned', function (): void {
    config(['communications.outbound_guard.enabled' => false]);
    $level = fn (): ?string => collect(app(ProductionPreflight::class)->problems())->firstWhere('check', 'outbound_guard_off')['level'] ?? null;

    expect($level())->toBe('warning');

    app()['env'] = 'staging';
    expect($level())->toBe('blocker');

    config(['communications.outbound_guard.enabled' => true]);
    expect($level())->toBeNull();
});
