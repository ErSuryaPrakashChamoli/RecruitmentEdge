<?php

namespace App\Services\Integrations\Humiq;

/**
 * HumIQ's answer to one request, classified by RMS's delivery rules:
 *
 * - accepted: 200, 201 or 202 (a 200 with `duplicate` or `Idempotent-Replayed: true` is HumIQ
 *   replaying its stored outcome for the same event id — also done);
 * - retryable: no answer (network error, timeout), 429 (not before its Retry-After) or 5xx — and
 *   409 `integration_inactive`, HumIQ's answer while its side of the connection is paused (it refuses
 *   before storing anything);
 * - anything else is a permanent refusal (401, 403, 404, 409 `idempotency_conflict`, 422 …): never
 *   retried automatically.
 *
 * HumIQ's error envelope is `{message, code}`; its receipt is `{data: {id, event_id, status, duplicate}}`.
 */
final readonly class HumiqResponse
{
    /**
     * HumIQ's error code while its side of the connection is paused.
     */
    public const string RECEIVER_PAUSED = 'integration_inactive';

    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public ?int $status,
        public ?string $code,
        public ?string $message,
        public array $data = [],
        public bool $replayed = false,
        public int $durationMs = 0,
        public ?int $retryAfterSeconds = null,
    ) {}

    public static function fromHttp(int $status, string $body, bool $replayedHeader, int $durationMs, ?string $retryAfter = null): self
    {
        $decoded = json_decode($body, true);
        $decoded = is_array($decoded) ? $decoded : [];
        $data = is_array($decoded['data'] ?? null) ? $decoded['data'] : [];
        $accepted = in_array($status, [200, 201, 202], true);

        return new self(
            status: $status,
            code: $accepted ? null : self::text($decoded['code'] ?? null, 60) ?? 'http_'.$status,
            message: $accepted ? null : self::text($decoded['message'] ?? null, 255) ?? "HumIQ answered {$status}.",
            data: $data,
            replayed: $replayedHeader || ($data['duplicate'] ?? false) === true,
            durationMs: $durationMs,
            retryAfterSeconds: $status === 429 ? self::retryAfter($retryAfter) : null,
        );
    }

    /**
     * Retry-After as seconds from now: delta-seconds or an HTTP date; null when absent or unreadable.
     */
    private static function retryAfter(?string $value): ?int
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        if (preg_match('/^\d{1,9}$/', $value) === 1) {
            return (int) $value;
        }

        $at = strtotime($value);

        return $at !== false ? max(0, $at - now()->getTimestamp()) : null;
    }

    public static function noAnswer(string $reason, int $durationMs): self
    {
        return new self(null, 'network_error', "Could not reach HumIQ ({$reason}).", durationMs: $durationMs);
    }

    public static function refusedLocally(string $code, string $message): self
    {
        return new self(null, $code, mb_substr($message, 0, 255));
    }

    public function accepted(): bool
    {
        return in_array($this->status, [200, 201, 202], true);
    }

    public function retryable(): bool
    {
        if ($this->status === null) {
            return $this->code === 'network_error';
        }

        return $this->status === 429 || $this->status >= 500 || $this->receiverPaused();
    }

    /**
     * HumIQ refused the event only because its side of the connection is paused: nothing was stored,
     * and the same event goes through unchanged once HumIQ resumes the connection.
     */
    public function receiverPaused(): bool
    {
        return $this->status === 409 && $this->code === self::RECEIVER_PAUSED;
    }

    /**
     * HumIQ's own id for the stored event (its inbound event id).
     */
    public function humiqEventId(): ?string
    {
        return self::text($this->data['id'] ?? null, 64);
    }

    public function humiqStatus(): ?string
    {
        return self::text($this->data['status'] ?? null, 30);
    }

    private static function text(mixed $value, int $limit): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? mb_substr(trim((string) $value), 0, $limit) : null;
    }
}
