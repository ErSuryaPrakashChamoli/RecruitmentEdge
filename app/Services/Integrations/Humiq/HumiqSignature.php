<?php

namespace App\Services\Integrations\Humiq;

/**
 * HumIQ's one HMAC scheme (its Integration Hub `Support\Signature`), for events RMS sends and the
 * webhooks HumIQ sends back:
 *
 *   X-HumIQ-Timestamp: <unix seconds>
 *   X-HumIQ-Signature: sha256=<hex HMAC-SHA256(secret, "<timestamp>.<raw body>")>
 *
 * Kept apart from the application's own WebhookSignature (t=…,v1=…): this is HumIQ's wire format,
 * not ours. Verification refuses a timestamp outside the tolerance and compares every candidate
 * signature with every accepted secret in constant time (no early exit). During a HumIQ secret
 * rotation the same body is also signed with the previous secret (X-HumIQ-Signature-Previous).
 */
final class HumiqSignature
{
    public const string TIMESTAMP_HEADER = 'X-HumIQ-Timestamp';

    public const string SIGNATURE_HEADER = 'X-HumIQ-Signature';

    public const string PREVIOUS_SIGNATURE_HEADER = 'X-HumIQ-Signature-Previous';

    public static function sign(string $secret, string $timestamp, string $body): string
    {
        return 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    /**
     * @param  list<string>  $secrets  every secret accepted now
     * @param  list<string|null>  $signatures  the signature header values received
     */
    public static function verify(array $secrets, ?string $timestamp, string $body, array $signatures, int $toleranceSeconds, ?int $now = null): bool
    {
        if ($timestamp === null || preg_match('/^\d{1,12}$/', $timestamp) !== 1) {
            return false;
        }

        if (abs(($now ?? time()) - (int) $timestamp) > $toleranceSeconds) {
            return false;
        }

        $received = array_values(array_filter($signatures, fn (?string $signature): bool => is_string($signature) && preg_match('/^sha256=[a-f0-9]{64}$/', $signature) === 1));
        $valid = false;

        foreach (array_filter($secrets, fn (string $secret): bool => $secret !== '') as $secret) {
            $expected = self::sign($secret, $timestamp, $body);

            foreach ($received as $signature) {
                $valid = hash_equals($expected, $signature) || $valid;
            }
        }

        return $valid;
    }
}
