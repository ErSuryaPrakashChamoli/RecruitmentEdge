<?php

namespace Tests\Fixtures;

use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;

/**
 * A mail server for tests: Symfony's own SMTP client talks to it, it answers with the replies it was given, in order,
 * and keeps everything the client wrote. Nothing leaves the process. Symfony's SocketStream is final: the methods the
 * SMTP transport calls on it are here, never encrypted.
 */
final class ScriptedSmtpStream extends AbstractStream
{
    public const string GREETING = "220 mail.test ESMTP ready\r\n";

    public const string EHLO_WITH_LOGIN = "250-mail.test\r\n250-AUTH LOGIN\r\n250 8BITMIME\r\n";

    public const array SIGN_IN = ["334 VXNlcm5hbWU6\r\n", "334 UGFzc3dvcmQ6\r\n", "235 2.7.0 Authentication successful\r\n"];

    public const array ACCEPT_ONE_EMAIL = ["250 2.1.0 Sender OK\r\n", "250 2.1.5 Recipient OK\r\n", "354 Go ahead\r\n", "250 2.0.0 Ok: queued as 4F2A\r\n"];

    private string $written = '';

    public bool $connected = false;

    /**
     * @param  list<string>  $replies
     */
    public function __construct(private readonly array $replies) {}

    /**
     * The smtp mailer of the application, with this server behind it: the given settings, Symfony's SMTP client.
     *
     * @param  list<string>  $replies
     */
    public static function serve(array $replies): self
    {
        $stream = new self($replies);

        Mail::extend('smtp', function (array $config) use ($stream): EsmtpTransport {
            $transport = new EsmtpTransport((string) $config['host'], (int) $config['port'], false, null, null, $stream);
            $transport->setUsername((string) ($config['username'] ?? ''));
            $transport->setPassword((string) ($config['password'] ?? ''));

            return $transport;
        });
        Mail::purge('smtp');

        return $stream;
    }

    public function initialize(): void
    {
        $this->connected = true;
        $this->out = fopen('php://memory', 'r+');
        fwrite($this->out, implode('', $this->replies));
        rewind($this->out);
        $this->in = fopen('php://memory', 'r+');
    }

    public function write(string $bytes, bool $debug = true): void
    {
        $this->written .= $bytes;

        parent::write($bytes, $debug);
    }

    /**
     * Everything the client sent, sign-in and message included.
     */
    public function written(): string
    {
        return $this->written;
    }

    public function disableTls(): static
    {
        return $this;
    }

    public function isTLS(): bool
    {
        return false;
    }

    public function setHost(string $host): static
    {
        return $this;
    }

    public function setPort(int $port): static
    {
        return $this;
    }

    protected function getReadConnectionDescription(): string
    {
        return 'mail.test';
    }
}
