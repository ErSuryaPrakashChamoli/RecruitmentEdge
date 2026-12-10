<?php

use App\Models\Candidate;
use App\Models\IntegrationConnection;
use App\Models\WebhookDelivery;
use App\Services\Integrations\Http\SafeDestination;
use App\Services\Integrations\Humiq\HumiqClient;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\RequestOptions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Api\ApiWorld;
use Tests\Feature\Api\FakeHostResolver;

/*
 * Outbound calls must get past Guzzle's own handlers, not only a faked client. Guzzle 8 refuses some
 * request options before it connects: a `stream` call is served by the stream handler, which refuses
 * the cURL address pin, so every HumIQ call and every webhook once failed before leaving RMS, while
 * Http::fake() (which never checks options) kept the other tests green. Nothing here leaves the
 * machine: the calls go to a local port nobody listens on.
 */

function closedLocalPort(): int
{
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
    fclose($probe);

    return $port;
}

/**
 * Sends a service's request options through Guzzle's cURL handler and its default handler stack.
 * Only the network may stop the call (a refused connection); an option Guzzle refuses throws here.
 *
 * @param  array<string, mixed>  $options
 */
function sentThroughGuzzle(array $options): int
{
    $options = array_intersect_key($options, array_flip((new ReflectionClass(RequestOptions::class))->getConstants()));
    $port = closedLocalPort();
    $reachedNetwork = 0;

    foreach ([new CurlHandler, null] as $handler) {
        try {
            (new Client(['handler' => HandlerStack::create($handler)]))->post("http://127.0.0.1:{$port}/", ['connect_timeout' => 2, 'timeout' => 2] + $options);
        } catch (TransferException) {
            $reachedNetwork++;
        }
    }

    return $reachedNetwork;
}

test('a call to HumIQ leaves RMS through Guzzle\'s real handlers', function (): void {
    // A local address is possible only in a rehearsal; the port is closed, so the network refuses it.
    config(['humiq.allow_private_network' => true]);
    $connection = IntegrationConnection::factory()->humiq()->create();
    $connection->forceFill(['config' => ['base_url' => 'http://127.0.0.1:'.closedLocalPort()] + $connection->config])->save();

    $answer = app(HumiqClient::class)->send($connection->fresh(), '{"id":"evt_transport"}', 'evt_transport');

    expect($answer->code)->toBe('network_error')
        ->and($answer->message)->toContain('ConnectionException')->not->toContain('InvalidArgumentException');
});

test('the options of an outbound webhook are ones Guzzle\'s real handlers accept', function (): void {
    ApiWorld::build($this->tenant);
    FakeHostResolver::install();
    $seen = null;
    Http::fake(function (Request $request, array $options) use (&$seen) {
        $seen = $options;

        return Http::response('ok', 200);
    });
    IntegrationConnection::factory()->create();

    Candidate::factory()->create();

    expect(WebhookDelivery::query()->count())->toBe(1)
        ->and($seen)->toBeArray()->not->toHaveKey('stream')->toHaveKey('progress')
        ->and($seen['curl'])->toHaveKey(CURLOPT_RESOLVE)
        ->and(sentThroughGuzzle($seen))->toBe(2);
});

test('a call stops once its answer announces or passes the size limit', function (): void {
    $limit = SafeDestination::answerLimit();
    $max = SafeDestination::MAX_ANSWER_BYTES;

    expect($limit(0, 512))->toBeFalse()
        ->and($limit($max, $max))->toBeFalse()
        ->and($limit($max + 1, 0))->toBeTrue()  // a length over the limit: stopped before the body
        ->and($limit(0, $max + 1))->toBeTrue(); // no length given, and the body grew past the limit
});
