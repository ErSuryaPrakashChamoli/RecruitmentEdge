<?php

namespace App\Services\Integrations\Http;

use Closure;

/**
 * SaaS-6: a checked outbound URL and the address the connection must be made to (pinned, so a DNS
 * answer that changes between the check and the call cannot redirect it).
 */
final readonly class SafeDestination
{
    /**
     * The most of an answer a call downloads before it is stopped (answerLimit()). Callers read only a
     * short excerpt; the limit keeps a receiver from sending an endless answer. It replaces the
     * `stream` request option: Guzzle serves a streamed call with its stream handler, which refuses
     * the CURLOPT_RESOLVE pin, so every pinned call failed before it left RMS. (Guzzle 8 allows no
     * cURL size option either, so the limit is Guzzle's own `progress` callback.)
     */
    public const int MAX_ANSWER_BYTES = 1_048_576;

    /**
     * Guzzle's `progress` option: stops the call once the answer announces or passes MAX_ANSWER_BYTES.
     */
    public static function answerLimit(): Closure
    {
        return static fn (int $downloadTotal, int $downloaded): bool => $downloadTotal > self::MAX_ANSWER_BYTES || $downloaded > self::MAX_ANSWER_BYTES;
    }

    public function __construct(
        public string $url,
        public string $host,
        public int $port,
        public string $address,
    ) {}

    /**
     * curl's CURLOPT_RESOLVE entry pinning host:port to the checked address.
     */
    public function pin(): string
    {
        $address = str_contains($this->address, ':') ? '['.$this->address.']' : $this->address;

        return $this->host.':'.$this->port.':'.$address;
    }
}
