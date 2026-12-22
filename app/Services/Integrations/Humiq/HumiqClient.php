<?php

namespace App\Services\Integrations\Humiq;

use App\Models\IntegrationConnection;
use App\Services\Integrations\Http\HostResolver;
use App\Services\Integrations\Http\OutboundUrlGuard;
use App\Services\Integrations\Http\SafeDestination;
use App\Services\Integrations\Http\UnsafeDestination;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Psr\Http\Message\StreamInterface;
use Throwable;

/**
 * The only code that calls HumIQ. A tenant chooses its HumIQ URL, so every call goes through the SSRF
 * guard (OutboundUrlGuard: https, public addresses only, save for the operator's own HumIQ hosts in
 * humiq.private_hosts), pinned to the checked address, redirects
 * off, short timeouts, at most SafeDestination::MAX_ANSWER_BYTES downloaded and only
 * humiq.delivery.response_bytes of the answer read. Called outside any
 * transaction. Nothing here logs: no key, secret, signature or body ever leaves this class except in
 * the request itself.
 *
 * Request (HumIQ connection contract): POST {base_url}{humiq.events_path} with
 * X-Api-Key, Idempotency-Key (the event id), X-HumIQ-Timestamp and X-HumIQ-Signature over
 * "timestamp.body" with the signing secret.
 *
 * Reconciliation (contract 1.1 §7): GET {base_url}{humiq.handovers_path} with the same API key and
 * the same guard, pin and limits (handoverStatus()). The lists RMS may choose from (contract 1.2 §7a):
 * GET {base_url}{humiq.masters_path}, the same way (masters()).
 */
class HumiqClient
{
    public const string TEST_EVENT_TYPE = 'connection.test';

    public function __construct(
        private readonly OutboundUrlGuard $urls,
        private readonly HostResolver $resolver,
    ) {}

    /**
     * The tenant's HumIQ URL plus humiq.events_path, the one place the endpoint is defined.
     */
    public static function eventsUrl(string $baseUrl, string $systemCode): string
    {
        $path = str_replace('{system_code}', rawurlencode(strtolower(trim($systemCode))), (string) config('humiq.events_path'));

        return rtrim(trim($baseUrl), '/').'/'.ltrim($path, '/');
    }

    /**
     * Where a hand-over stands in HumIQ: humiq.handovers_path with the integration code and RMS's
     * application code filled in.
     */
    public static function handoversUrl(string $baseUrl, string $systemCode, string $application): string
    {
        $path = str_replace(['{system_code}', '{application}'], [rawurlencode(strtolower(trim($systemCode))), rawurlencode($application)], (string) config('humiq.handovers_path'));

        return rtrim(trim($baseUrl), '/').'/'.ltrim($path, '/');
    }

    /**
     * Where HumIQ answers the lists RMS may choose from: humiq.masters_path with the integration code filled in.
     */
    public static function mastersUrl(string $baseUrl, string $systemCode): string
    {
        $path = str_replace('{system_code}', rawurlencode(strtolower(trim($systemCode))), (string) config('humiq.masters_path'));

        return rtrim(trim($baseUrl), '/').'/'.ltrim($path, '/');
    }

    /**
     * Local rehearsals only (humiq.allow_private_network): an http:// or private-network HumIQ. Never in production.
     */
    public static function allowsPrivateNetwork(): bool
    {
        return (bool) config('humiq.allow_private_network', false) && ! app()->environment('production');
    }

    /**
     * @throws UnsafeDestination
     */
    public function destination(string $url): SafeDestination
    {
        return self::allowsPrivateNetwork() ? $this->rehearsalDestination($url) : $this->urls->check($url, (array) config('humiq.private_hosts', []));
    }

    public function send(IntegrationConnection $connection, string $body, string $idempotencyKey): HumiqResponse
    {
        $config = (array) $connection->config;
        $secrets = (array) $connection->secrets;

        try {
            $destination = $this->destination(self::eventsUrl((string) ($config['base_url'] ?? ''), (string) ($config['system_code'] ?? '')));
        } catch (UnsafeDestination $e) {
            return HumiqResponse::refusedLocally('unsafe_destination', $e->getMessage());
        }

        $timestamp = (string) now()->getTimestamp();
        $started = hrtime(true);

        try {
            $response = Http::withHeaders([
                'User-Agent' => 'RecruitmentEdge-HumIQ/1',
                'Accept' => 'application/json',
                'X-Api-Key' => (string) ($secrets['api_key'] ?? ''),
                'Idempotency-Key' => $idempotencyKey,
                'X-Correlation-Id' => $idempotencyKey,
                HumiqSignature::TIMESTAMP_HEADER => $timestamp,
                HumiqSignature::SIGNATURE_HEADER => HumiqSignature::sign((string) ($secrets['signing_secret'] ?? ''), $timestamp, $body),
            ])->withOptions([
                'allow_redirects' => false,
                'connect_timeout' => (int) config('humiq.delivery.connect_timeout_seconds', 5),
                'timeout' => (int) config('humiq.delivery.timeout_seconds', 20),
                // No `stream`: Guzzle's stream handler refuses cURL options, and the pin below must stay.
                'progress' => SafeDestination::answerLimit(),
                'curl' => [CURLOPT_RESOLVE => [$destination->pin()]],
            ])->withBody($body, 'application/json')->post($destination->url);

            $stream = $response->toPsrResponse()->getBody();

            if ($stream->isSeekable()) {
                $stream->rewind();
            }

            $answer = mb_scrub($stream->read(max(1, (int) config('humiq.delivery.response_bytes', 4096))));

            return HumiqResponse::fromHttp($response->status(), $answer, strtolower((string) $response->header('Idempotent-Replayed')) === 'true', self::elapsed($started), $response->header('Retry-After'));
        } catch (Throwable $e) {
            return HumiqResponse::noAnswer(class_basename($e), self::elapsed($started));
        }
    }

    /**
     * HumIQ's status of one hand-over (`GET …/handovers/{application}`, API key only — HumIQ signs no
     * GET): its answer's `data` on 200, else HumIQ's error code. The answer is trusted only as far as
     * this call is: HTTPS to the tenant's checked, pinned HumIQ address with the connection's own key.
     */
    public function handoverStatus(IntegrationConnection $connection, string $application): HumiqResponse
    {
        $config = (array) $connection->config;

        return $this->read($connection, self::handoversUrl((string) ($config['base_url'] ?? ''), (string) ($config['system_code'] ?? ''), $application), (int) config('humiq.reconcile.response_bytes', 65536));
    }

    /**
     * The companies, locations, departments, designations, grades, levels, employment types and salary structures HumIQ
     * lets this connection choose from (`GET …/masters`, contract 1.2 §7a). An older HumIQ answers 404.
     */
    public function masters(IntegrationConnection $connection): HumiqResponse
    {
        $config = (array) $connection->config;

        return $this->read($connection, self::mastersUrl((string) ($config['base_url'] ?? ''), (string) ($config['system_code'] ?? '')), SafeDestination::MAX_ANSWER_BYTES);
    }

    /**
     * A GET with the connection's API key; at most $bytes of the answer are read.
     */
    private function read(IntegrationConnection $connection, string $url, int $bytes): HumiqResponse
    {
        try {
            $destination = $this->destination($url);
        } catch (UnsafeDestination $e) {
            return HumiqResponse::refusedLocally('unsafe_destination', $e->getMessage());
        }

        $started = hrtime(true);

        try {
            $response = Http::withHeaders([
                'User-Agent' => 'RecruitmentEdge-HumIQ/1',
                'Accept' => 'application/json',
                'X-Api-Key' => (string) (((array) $connection->secrets)['api_key'] ?? ''),
                'X-Correlation-Id' => (string) Str::uuid(),
            ])->withOptions([
                'allow_redirects' => false,
                'connect_timeout' => (int) config('humiq.delivery.connect_timeout_seconds', 5),
                'timeout' => (int) config('humiq.delivery.timeout_seconds', 20),
                'progress' => SafeDestination::answerLimit(),
                'curl' => [CURLOPT_RESOLVE => [$destination->pin()]],
            ])->get($destination->url);

            $stream = $response->toPsrResponse()->getBody();

            if ($stream->isSeekable()) {
                $stream->rewind();
            }

            return HumiqResponse::fromHttp($response->status(), mb_scrub(self::upTo($stream, max(1, $bytes))), false, self::elapsed($started));
        } catch (Throwable $e) {
            return HumiqResponse::noAnswer(class_basename($e), self::elapsed($started));
        }
    }

    private static function upTo(StreamInterface $stream, int $bytes): string
    {
        $answer = '';

        while (strlen($answer) < $bytes && ! $stream->eof()) {
            $part = $stream->read($bytes - strlen($answer));

            if ($part === '') {
                break;
            }

            $answer .= $part;
        }

        return $answer;
    }

    /**
     * Test connection: a signed event of a type HumIQ has no handler for. HumIQ checks the key, the
     * integration, the signature and the timestamp before anything else and stores nothing for an
     * unsupported type, so `422 unsupported_event_type` proves the connection works and writes nothing.
     *
     * @return array{ok: bool, message: string}
     */
    public function probe(IntegrationConnection $connection): array
    {
        $eventId = (string) Str::uuid();
        $body = (string) json_encode(['event_id' => $eventId, 'event_type' => self::TEST_EVENT_TYPE, 'occurred_at' => now()->toIso8601String(), 'data' => ['source' => 'rms']], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $response = $this->send($connection, $body, $eventId);

        return match (true) {
            $response->accepted(), $response->status === 422 && $response->code === 'unsupported_event_type' => [
                'ok' => true,
                'message' => 'Connected: HumIQ accepted the API key, the integration code and the signature.',
            ],
            default => [
                'ok' => false,
                'message' => 'Not connected: '.($response->status !== null ? "HumIQ answered {$response->status}" : 'no answer').' ('.$response->code.') — '.$response->message,
            ],
        };
    }

    /**
     * A rehearsal URL: http or https, any port, any address — still resolved once and pinned, with
     * redirects off, so the call goes exactly where the URL says.
     *
     * @throws UnsafeDestination
     */
    private function rehearsalDestination(string $url): SafeDestination
    {
        $parts = parse_url(trim($url));

        if ($parts === false || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true) || blank($parts['host'] ?? null)) {
            throw new UnsafeDestination('Use an http:// or https:// URL with a host name.');
        }

        $host = strtolower(trim((string) $parts['host'], '[]'));
        $port = (int) ($parts['port'] ?? (strtolower((string) $parts['scheme']) === 'https' ? 443 : 80));
        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : $this->resolver->resolve($host);

        if ($addresses === []) {
            throw new UnsafeDestination('The host name does not resolve.');
        }

        return new SafeDestination(trim($url), $host, $port, $addresses[0]);
    }

    private static function elapsed(int $started): int
    {
        return (int) max(0, round((hrtime(true) - $started) / 1_000_000));
    }
}
