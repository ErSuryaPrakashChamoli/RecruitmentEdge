<?php

use App\Enums\CommunicationChannel;
use App\Enums\MailCheckKind;
use App\Enums\MailCheckOutcome;
use App\Filament\Pages\EmailServerCheck;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\MailCheck;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Communication\Data\OutboundMessage;
use App\Services\Communication\Providers\LaravelMailEmailProvider;
use App\Services\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Fixtures\ScriptedSmtpStream;

use function Pest\Laravel\actingAs;

/**
 * The email (SMTP) check (owner's request, 2026-12-22): an administrator sees the mail settings in use, tests the
 * connection, sends a test email, and reads every check and the application's own mail errors in one log — never the
 * password, which Symfony writes into the SMTP conversation in base64.
 */
beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('chro');
    $this->recruiter = User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('recruiter');

    config([
        'mail.default' => 'smtp',
        'mail.mailers.smtp.host' => 'mail.test',
        'mail.mailers.smtp.port' => 587,
        'mail.mailers.smtp.scheme' => 'smtp',
        'mail.mailers.smtp.username' => 'noreply@client.test',
        'mail.mailers.smtp.password' => 'S3cret-Pass!',
        'mail.from.address' => 'noreply@client.test',
    ]);
});

test('only holders of settings.manage open the email check, and it shows the settings without the password', function (): void {
    actingAs($this->recruiter)->get(EmailServerCheck::getUrl())->assertForbidden();

    actingAs($this->admin)->get(EmailServerCheck::getUrl())
        ->assertOk()
        ->assertSee('mail.test')
        ->assertSee('noreply@client.test')
        ->assertSee('Set (never shown)')
        ->assertDontSee('S3cret-Pass!');
});

test('a connection test signs in to the mail server and keeps the conversation without the sign-in', function (string $ehlo, array $signIn, string $secret): void {
    $server = ScriptedSmtpStream::serve([ScriptedSmtpStream::GREETING, $ehlo, ...$signIn, "221 2.0.0 Bye\r\n"]);
    actingAs($this->admin);

    Livewire::test(EmailServerCheck::class)
        ->callAction('testConnection')
        ->assertNotified('Connection works');

    $check = MailCheck::query()->sole();

    expect($check->kind)->toBe(MailCheckKind::ConnectionTest)
        ->and($check->outcome)->toBe(MailCheckOutcome::Passed)
        ->and($check->message)->toBe('Connected to mail.test:587 and signed in as noreply@client.test.')
        ->and($check->hint)->toContain('not encrypted')
        ->and($check->checked_by)->toBe($this->admin->id)
        ->and($check->smtp_log)->toContain('> EHLO', '235 2.7.0 Authentication successful', '> QUIT')
        ->and(str_contains($server->written(), $secret))->toBeTrue('the client did not sign in with the password')
        ->and(str_contains($check->smtp_log, $secret))->toBeFalse('the password was kept in the conversation')
        ->and(AuditLog::query()->where('action', 'mail_checked')->sole()->user_id)->toBe($this->admin->id);

    Livewire::test(EmailServerCheck::class)
        ->mountAction(TestAction::make('details')->table($check))
        ->assertMountedActionModalSee(['Conversation with the mail server (sign-in hidden)', '235 2.7.0 Authentication successful', 'username noreply@client.test'])
        ->assertMountedActionModalDontSee($secret);
})->with([
    'LOGIN' => [ScriptedSmtpStream::EHLO_WITH_LOGIN, ScriptedSmtpStream::SIGN_IN, base64_encode('S3cret-Pass!')],
    'PLAIN' => ["250-mail.test\r\n250 AUTH PLAIN\r\n", ["235 2.7.0 Authentication successful\r\n"], base64_encode("noreply@client.test\0noreply@client.test\0S3cret-Pass!")],
]);

test('a refused password is recorded with what to check', function (): void {
    ScriptedSmtpStream::serve([
        ScriptedSmtpStream::GREETING, ScriptedSmtpStream::EHLO_WITH_LOGIN, ScriptedSmtpStream::SIGN_IN[0], ScriptedSmtpStream::SIGN_IN[1],
        "535 5.7.8 Authentication credentials invalid\r\n", "250 2.0.0 Reset\r\n",
    ]);
    actingAs($this->admin);

    Livewire::test(EmailServerCheck::class)
        ->callAction('testConnection')
        ->assertNotified('Connection failed');

    $check = MailCheck::query()->sole();

    expect($check->outcome)->toBe(MailCheckOutcome::Failed)
        ->and($check->message)->toContain('535 5.7.8 Authentication credentials invalid')
        ->and($check->hint)->toContain('Check MAIL_USERNAME and MAIL_PASSWORD')
        ->and($check->smtp_log)->toContain('> AUTH LOGIN')
        ->and(str_contains($check->smtp_log, base64_encode('S3cret-Pass!')))->toBeFalse('the password was kept in the conversation');
});

test('a test email is sent at once to the address given, and the mail server\'s answer is kept', function (): void {
    $server = ScriptedSmtpStream::serve([ScriptedSmtpStream::GREETING, ScriptedSmtpStream::EHLO_WITH_LOGIN, ...ScriptedSmtpStream::SIGN_IN, ...ScriptedSmtpStream::ACCEPT_ONE_EMAIL]);
    actingAs($this->admin);

    Livewire::test(EmailServerCheck::class)
        ->callAction('sendTestEmail', ['recipient' => 'Owner@Client.test'])
        ->assertHasNoActionErrors()
        ->assertNotified('Test email sent');

    $check = MailCheck::query()->sole();

    expect($check->kind)->toBe(MailCheckKind::TestEmail)
        ->and($check->outcome)->toBe(MailCheckOutcome::Passed)
        ->and($check->recipient)->toBe('owner@client.test')
        ->and($check->message)->toBe('Accepted by mail.test:587 for delivery to owner@client.test.')
        ->and($check->smtp_log)->toContain('RCPT TO:<owner@client.test>', 'queued as 4F2A')
        ->and($server->written())->toContain('Subject: Test email from '.config('app.name'));
});

test('a test email needs a valid address', function (): void {
    actingAs($this->admin);

    Livewire::test(EmailServerCheck::class)
        ->callAction('sendTestEmail', ['recipient' => 'not-an-address'])
        ->assertHasActionErrors(['recipient' => 'email']);

    expect(MailCheck::query()->count())->toBe(0);
});

test('outside production a test email to an address that is not allowed is not sent', function (): void {
    config(['communications.outbound_guard.enabled' => true, 'communications.outbound_guard.allow_emails' => ['@client.test'], 'communications.outbound_guard.redirect_mail_to' => null]);
    $server = ScriptedSmtpStream::serve([]);
    actingAs($this->admin);

    Livewire::test(EmailServerCheck::class)
        ->callAction('sendTestEmail', ['recipient' => 'someone@elsewhere.test'])
        ->assertNotified('Test email not sent');

    expect(MailCheck::query()->sole()->outcome)->toBe(MailCheckOutcome::NotSent)
        ->and($server->connected)->toBeFalse();
});

test('outside production a test email to an address that is not allowed goes to the test inbox', function (): void {
    config(['communications.outbound_guard.enabled' => true, 'communications.outbound_guard.allow_emails' => [], 'communications.outbound_guard.redirect_mail_to' => 'qa@client.test']);
    $server = ScriptedSmtpStream::serve([ScriptedSmtpStream::GREETING, ScriptedSmtpStream::EHLO_WITH_LOGIN, ...ScriptedSmtpStream::SIGN_IN, ...ScriptedSmtpStream::ACCEPT_ONE_EMAIL]);
    actingAs($this->admin);

    Livewire::test(EmailServerCheck::class)
        ->callAction('sendTestEmail', ['recipient' => 'someone@elsewhere.test'])
        ->assertNotified('Test email sent to the test inbox');

    expect(MailCheck::query()->sole()->outcome)->toBe(MailCheckOutcome::Redirected)
        ->and($server->written())->toContain('RCPT TO:<qa@client.test>')
        ->and($server->written())->not->toContain('RCPT TO:<someone@elsewhere.test>');
});

test('with the log mailer the page says email is not sent, and a check records why', function (): void {
    config(['mail.default' => 'log']);
    actingAs($this->admin);

    Livewire::test(EmailServerCheck::class)
        ->assertSee('Email is not sent from this install')
        ->callAction('testConnection')
        ->assertNotified('Connection failed');

    expect(MailCheck::query()->sole()->message)->toContain('MAIL_MAILER is "log"');
});

test('a person runs at most ten checks in ten minutes', function (): void {
    config(['mail.default' => 'log']);
    actingAs($this->admin);
    $page = Livewire::test(EmailServerCheck::class);

    for ($checks = 0; $checks < EmailServerCheck::CHECKS_PER_WINDOW; $checks++) {
        $page->callAction('testConnection');
    }

    $page->callAction('testConnection')->assertNotified('Too many checks');

    expect(MailCheck::query()->count())->toBe(EmailServerCheck::CHECKS_PER_WINDOW);
});

test('the application\'s own mail errors are listed once with a count, without addresses, and only in their client', function (): void {
    $refusal = 'Expected response code "250/251/252" but got code "550", with message "550 5.1.1 <priya@candidate.test>: Recipient address rejected".';

    report(new TransportException($refusal));
    report(new TransportException($refusal));
    TenantContext::current()->runWithoutTenant(fn () => report(new TransportException($refusal)));

    $error = MailCheck::query()->sole();

    expect($error->kind)->toBe(MailCheckKind::DeliveryError)
        ->and($error->occurrences)->toBe(2)
        ->and($error->message)->not->toContain('priya@candidate.test')
        ->and($error->hint)->toContain('refused the sender or the recipient')
        ->and($error->checked_by)->toBeNull();

    $elsewhere = TenantContext::current()->run(Tenant::factory()->create(), fn (): MailCheck => MailCheck::factory()->failed()->create());
    actingAs($this->admin);

    Livewire::test(EmailServerCheck::class)
        ->assertCanSeeTableRecords([$error])
        ->assertCanNotSeeTableRecords([$elsewhere])
        ->assertSee('2 times');
});

test('a candidate email the mail server refuses is listed as a mail error', function (): void {
    ScriptedSmtpStream::serve([
        ScriptedSmtpStream::GREETING, ScriptedSmtpStream::EHLO_WITH_LOGIN, ...ScriptedSmtpStream::SIGN_IN,
        "250 2.1.0 Sender OK\r\n", "550 5.1.1 Recipient address rejected\r\n", "250 2.0.0 Reset\r\n",
    ]);

    $result = app(LaravelMailEmailProvider::class)->send(new OutboundMessage(CommunicationChannel::Email, 'asha@candidate.test', 'Your interview is on Monday.', 'COM-1', 'Interview'));

    $error = MailCheck::query()->sole();

    expect($result->accepted)->toBeFalse()
        ->and($error->kind)->toBe(MailCheckKind::DeliveryError)
        ->and($error->message)->toContain('550 5.1.1 Recipient address rejected');
});
