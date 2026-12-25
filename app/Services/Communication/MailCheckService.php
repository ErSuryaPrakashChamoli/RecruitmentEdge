<?php

namespace App\Services\Communication;

use App\Enums\MailCheckKind;
use App\Enums\MailCheckOutcome;
use App\Logging\SensitiveDataRedactor;
use App\Mail\MailCheckTestMail;
use App\Models\AuditLog;
use App\Models\MailCheck;
use App\Models\User;
use App\Services\Metrics\MetricPeriod;
use App\Services\Tenancy\TenantContext;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Throwable;

/**
 * The email (SMTP) check of the staff panel (owner's request, 2026-12-22): are the mail settings in the server's .env
 * right, and does mail go out?
 *
 * - testConnection() opens a fresh connection to the mail server with the settings in use: greeting, EHLO, encryption
 *   and sign-in, then QUIT. Nothing is sent.
 * - sendTestEmail() sends one short email, at once (not queued), to an address the administrator gives. The outbound
 *   guard applies as to every email: outside production it goes to the test inbox, or not at all.
 * - recordDeliveryError() keeps the mail errors the application runs into while sending its own email (reported
 *   transport exceptions, failed candidate emails), redacted, one row per error with a count while it repeats.
 *
 * Every row carries the settings it was run with, never the password. The SMTP conversation is kept with the sign-in
 * lines masked: Symfony writes the username and password into it in base64.
 */
class MailCheckService
{
    public const int KEEP_DAYS = 90;

    /**
     * An error seen again within this many minutes is counted on its row instead of written again.
     */
    public const int REPEAT_MINUTES = 60;

    private const int MAX_LOG_LENGTH = 20000;

    private const array SMTP_VERBS = ['EHLO', 'HELO', 'STARTTLS', 'MAIL', 'RCPT', 'DATA', 'QUIT', 'RSET', 'NOOP', 'VRFY', 'BDAT', '.'];

    public function __construct(private readonly OutboundGuard $guard) {}

    /**
     * The mail settings this install sends with, as the page shows them. The password only as set or not.
     *
     * @return array{mailer: string, transport: string, host: string|null, port: int|null, encryption: string, username: string|null, password_set: bool, from_address: string|null, from_name: string|null, timeout: int|null, sends_email: bool, config_cached: bool, guard_active: bool, guard_redirect_to: string|null, environment: string}
     */
    public function settings(): array
    {
        $mailer = (string) config('mail.default');
        $config = $this->mailerConfig();
        $transport = (string) ($config['transport'] ?? $mailer);
        $isSmtp = $transport === 'smtp';

        return [
            'mailer' => $mailer,
            'transport' => $transport,
            'host' => $isSmtp ? self::filledString($config['host'] ?? null) : null,
            'port' => $isSmtp && filled($config['port'] ?? null) ? (int) $config['port'] : null,
            'encryption' => $isSmtp ? self::encryption($config) : '—',
            'username' => $isSmtp ? self::filledString($config['username'] ?? null) : null,
            'password_set' => $isSmtp && filled($config['password'] ?? null),
            'from_address' => self::filledString(config('mail.from.address')),
            'from_name' => self::filledString(config('mail.from.name')),
            'timeout' => $isSmtp && filled($config['timeout'] ?? null) ? (int) $config['timeout'] : null,
            'sends_email' => ! in_array($transport, ['log', 'array'], true),
            'config_cached' => app()->configurationIsCached(),
            'guard_active' => $this->guard->active(),
            'guard_redirect_to' => $this->guard->redirectAddress(),
            'environment' => (string) app()->environment(),
        ];
    }

    /**
     * Whether the settings in use can take an email to this address, or at least to the test inbox: a mailer that sends,
     * an SMTP server other than the placeholder of .env.example, and no outbound guard in the way. Nothing is connected
     * to, so a wrong password or a server that is down still counts as set up.
     */
    public function canReach(string $address): bool
    {
        $settings = $this->settings();
        $isPlaceholder = $settings['transport'] === 'smtp' && blank(config('mail.mailers.'.$settings['mailer'].'.url'))
            && ($settings['host'] === null || (in_array($settings['host'], ['127.0.0.1', 'localhost'], true) && $settings['port'] === 2525));

        return $settings['sends_email'] && ! $isPlaceholder
            && (! $settings['guard_active'] || $settings['guard_redirect_to'] !== null || $this->guard->allowsEmail($address));
    }

    /**
     * Connects to the SMTP server and signs in with the settings in use, then hangs up. Nothing is sent.
     */
    public function testConnection(User $by): MailCheck
    {
        $settings = $this->settings();

        if (! $settings['sends_email']) {
            return $this->recordCheck($by, MailCheckKind::ConnectionTest, MailCheckOutcome::Failed, self::notSendingMessage($settings['mailer']), 'Set MAIL_MAILER=smtp and the MAIL_HOST, MAIL_PORT, MAIL_USERNAME and MAIL_PASSWORD of your mail server in .env.');
        }

        if ($settings['transport'] !== 'smtp') {
            return $this->recordCheck($by, MailCheckKind::ConnectionTest, MailCheckOutcome::Failed, 'MAIL_MAILER is "'.$settings['mailer'].'" ('.$settings['transport'].'): there is no SMTP connection to test.', 'Use "Send test email" to check this mailer.');
        }

        $started = hrtime(true);
        $transport = null;

        try {
            $transport = Mail::createSymfonyTransport($this->mailerConfig());

            if (! $transport instanceof SmtpTransport) {
                return $this->recordCheck($by, MailCheckKind::ConnectionTest, MailCheckOutcome::Failed, 'The mailer did not give an SMTP connection.', null);
            }

            $transport->start();
            $conversation = $transport->getStream()->getDebug();
            $transport->stop();
            $conversation .= $transport->getStream()->getDebug();
        } catch (Throwable $e) {
            $conversation = ($e instanceof TransportExceptionInterface ? $e->getDebug() : '').($transport instanceof SmtpTransport ? $transport->getStream()->getDebug() : '');

            return $this->recordCheck($by, MailCheckKind::ConnectionTest, MailCheckOutcome::Failed, $e->getMessage(), self::hint($e->getMessage()), $conversation, self::elapsed($started));
        }

        $signedIn = preg_match('/^\[[^\]]*\] > AUTH /mi', $conversation) === 1;
        $encrypted = $settings['encryption'] === 'SSL/TLS (smtps)' || preg_match('/^\[[^\]]*\] > STARTTLS/mi', $conversation) === 1;
        $where = $settings['host'].':'.$settings['port'];

        $message = match (true) {
            $signedIn => "Connected to {$where} and signed in as {$settings['username']}.",
            filled($settings['username']) => "Connected to {$where}, but the server did not ask for a sign-in, so the username and password were not checked.",
            default => "Connected to {$where} without signing in (no MAIL_USERNAME).",
        };

        $hint = match (true) {
            ! $encrypted => 'The connection is not encrypted. Use port 587 with MAIL_SCHEME=smtp (STARTTLS) or port 465 with MAIL_SCHEME=smtps where your mail server offers it.',
            ! $signedIn && filled($settings['username']) => 'Send a test email to be sure the server accepts mail from this install.',
            default => 'Send a test email to check that mail arrives.',
        };

        return $this->recordCheck($by, MailCheckKind::ConnectionTest, MailCheckOutcome::Passed, $message, $hint, $conversation, self::elapsed($started));
    }

    /**
     * Sends one short email at once to $to through the mailer in use, and records what the mail server answered.
     */
    public function sendTestEmail(User $by, string $to): MailCheck
    {
        $to = mb_strtolower(trim($to));
        $settings = $this->settings();

        if (! $settings['sends_email']) {
            return $this->recordCheck($by, MailCheckKind::TestEmail, MailCheckOutcome::Failed, self::notSendingMessage($settings['mailer']), 'Set MAIL_MAILER=smtp and the MAIL_HOST, MAIL_PORT, MAIL_USERNAME and MAIL_PASSWORD of your mail server in .env.', recipient: $to);
        }

        $blocked = $this->guard->active() && ! $this->guard->allowsEmail($to);
        $redirectTo = $blocked ? $this->guard->redirectAddress() : null;

        if ($blocked && $redirectTo === null) {
            return $this->recordCheck($by, MailCheckKind::TestEmail, MailCheckOutcome::NotSent,
                "Not sent: this install runs as \"{$settings['environment']}\", not production, and {$to} is not an allowed address of the outbound guard.",
                'Add the address to OUTBOUND_ALLOW_EMAILS, or set OUTBOUND_REDIRECT_MAIL_TO to a test inbox. In production the guard is off.', recipient: $to);
        }

        $via = $settings['transport'] === 'smtp' ? $settings['host'].':'.$settings['port'] : 'the '.$settings['mailer'].' mailer';
        $started = hrtime(true);

        try {
            $sent = Mail::to($to)->send(new MailCheckTestMail($by->name, $via, now(MetricPeriod::timezone())->format('j M Y, g:i A T')));
        } catch (Throwable $e) {
            $conversation = $e instanceof TransportExceptionInterface ? $e->getDebug() : '';

            return $this->recordCheck($by, MailCheckKind::TestEmail, MailCheckOutcome::Failed, $e->getMessage(), self::hint($e->getMessage()), $conversation, self::elapsed($started), $to);
        }

        if ($sent === null) {
            return $this->recordCheck($by, MailCheckKind::TestEmail, MailCheckOutcome::NotSent, 'Not sent: the application stopped the email before it reached the mail server.', 'Outside production the outbound guard decides who may receive email (OUTBOUND_ALLOW_EMAILS, OUTBOUND_REDIRECT_MAIL_TO).', null, self::elapsed($started), $to);
        }

        if ($redirectTo !== null) {
            return $this->recordCheck($by, MailCheckKind::TestEmail, MailCheckOutcome::Redirected,
                "Accepted by {$via}, and sent to the test inbox {$redirectTo} instead of {$to}: this install runs as \"{$settings['environment']}\", not production.",
                'Look for it in '.$redirectTo.' (and its spam folder).', $sent->getDebug(), self::elapsed($started), $to);
        }

        return $this->recordCheck($by, MailCheckKind::TestEmail, MailCheckOutcome::Passed,
            "Accepted by {$via} for delivery to {$to}.",
            'Check that inbox, and its spam folder. If it does not arrive, the mail server took it but could not deliver it: its own logs (or a bounce sent to '.($settings['from_address'] ?? 'the sender').') say why.',
            $sent->getDebug(), self::elapsed($started), $to);
    }

    /**
     * A mail error of the application's own email (exception reporting, failed candidate emails). Kept only inside a
     * client, redacted; an error that repeats is counted on its row. Never throws: it runs while an error is reported.
     */
    public function recordDeliveryError(Throwable $e): void
    {
        if (! $e instanceof TransportExceptionInterface || ! TenantContext::current()->hasTenant()) {
            return;
        }

        try {
            $message = (string) SensitiveDataRedactor::text(mb_substr($e->getMessage(), 0, 2000));
            $fingerprint = sha1($e::class.'|'.$message);

            $repeat = MailCheck::query()
                ->where('kind', MailCheckKind::DeliveryError)
                ->where('fingerprint', $fingerprint)
                ->where('last_seen_at', '>=', now()->subMinutes(self::REPEAT_MINUTES))
                ->latest('id')
                ->first();

            if ($repeat !== null) {
                $repeat->increment('occurrences', 1, ['last_seen_at' => now()]);

                return;
            }

            $this->store([
                'kind' => MailCheckKind::DeliveryError,
                'outcome' => MailCheckOutcome::Failed,
                'message' => $message,
                'hint' => self::hint($message),
                'smtp_log' => SensitiveDataRedactor::text(self::maskConversation($e->getDebug())),
                'fingerprint' => $fingerprint,
                'last_seen_at' => now(),
            ]);
        } catch (Throwable $failure) {
            Log::warning('mail_check.record_failed', ['exception' => $failure::class]);
        }
    }

    /**
     * The SMTP conversation as Symfony writes it, with what the client sent to sign in masked: AUTH arguments and the
     * lines that answer the server's 334 challenges (base64 username and password).
     */
    public static function maskConversation(string $conversation): string
    {
        $lines = preg_split('/\R/', $conversation) ?: [];

        $masked = array_map(function (string $line): string {
            if (preg_match('/^(\[[^\]]*\] > )(.*)$/', $line, $parts) !== 1) {
                return $line;
            }

            [, $prefix, $command] = $parts;
            $verb = strtoupper(strtok($command, ' :') ?: '');

            if ($verb === 'AUTH') {
                $words = explode(' ', $command, 3);

                return $prefix.'AUTH '.($words[1] ?? '').(isset($words[2]) ? ' ********' : '');
            }

            return in_array($verb, self::SMTP_VERBS, true) || trim($command) === '' ? $line : $prefix.'********';
        }, $lines);

        return mb_substr(implode("\n", $masked), 0, self::MAX_LOG_LENGTH);
    }

    /**
     * What to check for a mail error, in plain words; null when the error is not one of the usual ones.
     */
    public static function hint(string $error): ?string
    {
        $text = mb_strtolower($error);

        return match (true) {
            str_contains($text, 'scheme is not supported') => 'MAIL_SCHEME must be "smtp" (port 587 or 25, STARTTLS) or "smtps" (port 465). Older settings used "tls" or "ssl", which no longer work.',
            str_contains($text, 'getaddrinfo') || str_contains($text, 'name or service not known') || str_contains($text, 'no such host') || str_contains($text, 'temporary failure in name resolution') => 'The mail server\'s name could not be found. Check MAIL_HOST for a typing mistake, and that this server can look up names on the internet.',
            str_contains($text, 'connection refused') => 'Nothing answers on that host and port. Check MAIL_HOST and MAIL_PORT (usually 587, or 465 for smtps).',
            str_contains($text, 'timed out') => 'The mail server did not answer in time. A firewall or the hosting provider may block the port: try 587 or 465, or ask the host to open it.',
            str_contains($text, 'failed to authenticate') || preg_match('/\b53[45]\b/', $text) === 1 => 'The mail server refused the username or password. Check MAIL_USERNAME and MAIL_PASSWORD (Gmail and Microsoft 365 need an app password, or SMTP sign-in switched on for the mailbox).',
            str_contains($text, 'certificate') || str_contains($text, 'ssl') || str_contains($text, 'tls') || str_contains($text, 'crypto') => 'The secure connection failed. Port 465 needs MAIL_SCHEME=smtps, port 587 needs MAIL_SCHEME=smtp. The certificate must also match MAIL_HOST: use the server\'s own name, not its IP address.',
            preg_match('/\b530\b/', $text) === 1 => 'The mail server wants a sign-in first. Set MAIL_USERNAME and MAIL_PASSWORD.',
            preg_match('/\b55[0-4]\b/', $text) === 1 => 'The mail server refused the sender or the recipient. MAIL_FROM_ADDRESS usually has to be the mailbox you sign in with (MAIL_USERNAME) or an address of a domain the server sends for.',
            str_contains($text, 'closed unexpectedly') => 'The mail server hung up. Often the port and MAIL_SCHEME do not match (465 needs smtps), or the server refuses this server\'s IP address.',
            default => null,
        };
    }

    private function recordCheck(User $by, MailCheckKind $kind, MailCheckOutcome $outcome, string $message, ?string $hint, ?string $conversation = null, ?int $durationMs = null, ?string $recipient = null): MailCheck
    {
        $check = $this->store([
            'kind' => $kind,
            'outcome' => $outcome,
            'recipient' => $recipient,
            'message' => mb_substr($message, 0, 5000),
            'hint' => $hint,
            'smtp_log' => filled($conversation) ? self::maskConversation((string) $conversation) : null,
            'duration_ms' => $durationMs,
            'checked_by' => $by->id,
        ]);

        AuditLog::record($check, 'mail_checked', null, ['kind' => $kind->value, 'outcome' => $outcome->value]);

        return $check;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function store(array $attributes): MailCheck
    {
        $settings = $this->settings();

        MailCheck::query()->where('created_at', '<', now()->subDays(self::KEEP_DAYS))->delete();

        return MailCheck::query()->create([
            'mailer' => mb_substr($settings['mailer'], 0, 40),
            'host' => $settings['host'],
            'port' => $settings['port'],
            'encryption' => $settings['transport'] === 'smtp' ? mb_substr($settings['encryption'], 0, 60) : null,
            'username' => $settings['username'],
            'from_address' => $settings['from_address'],
            ...$attributes,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function mailerConfig(): array
    {
        return (array) config('mail.mailers.'.config('mail.default'), []);
    }

    /**
     * How Laravel opens the connection: smtps (encrypted from the start) for that scheme or, without one, for port 465;
     * otherwise plain smtp, which Symfony upgrades with STARTTLS whenever the server offers it.
     *
     * @param  array<string, mixed>  $config
     */
    private static function encryption(array $config): string
    {
        $scheme = $config['scheme'] ?? null;

        if (blank($scheme)) {
            return (int) ($config['port'] ?? 0) === 465 ? 'SSL/TLS (smtps)' : 'STARTTLS when offered (smtp)';
        }

        return match ((string) $scheme) {
            'smtps' => 'SSL/TLS (smtps)',
            'smtp' => 'STARTTLS when offered (smtp)',
            default => 'Unknown scheme "'.$scheme.'"',
        };
    }

    private static function notSendingMessage(string $mailer): string
    {
        return "MAIL_MAILER is \"{$mailer}\": email is not sent to anyone, it is ".($mailer === 'log' ? 'written to the log file' : 'kept in memory').' only.';
    }

    private static function filledString(mixed $value): ?string
    {
        return filled($value) ? (string) $value : null;
    }

    private static function elapsed(int|float $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
