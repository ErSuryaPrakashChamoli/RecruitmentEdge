<?php

use App\Services\Integrations\Humiq\HumiqSignature;

/*
 * HumIQ's signature scheme: `sha256=` + hex HMAC-SHA256(secret, "<timestamp>.<raw body>"), checked
 * against a sample computed outside the application, so both sides agree byte for byte.
 */
const HUMIQ_SAMPLE_BODY = '{"event_id":"6f1c2b9e-0000-4000-8000-000000000001","event_type":"offer.released"}';

test('a body is signed exactly as HumIQ signs it', function (): void {
    expect(HumiqSignature::sign('humiq-shared-secret-for-sample', '1765000000', HUMIQ_SAMPLE_BODY))
        ->toBe('sha256=69734f2eec3c4a505d6b8694b2be74b48dfa15f88d6afe47853b7d59d8eac81c');
});

test('a signature verifies only with an accepted secret, the same body and a timestamp within the tolerance', function (array $secrets, string $body, int $now, bool $expected): void {
    $signature = 'sha256=69734f2eec3c4a505d6b8694b2be74b48dfa15f88d6afe47853b7d59d8eac81c';

    expect(HumiqSignature::verify($secrets, '1765000000', $body, [null, $signature], 300, $now))->toBe($expected);
})->with([
    'the secret, on time' => [['humiq-shared-secret-for-sample'], HUMIQ_SAMPLE_BODY, 1765000000, true],
    'the previous secret during a rotation' => [['a-new-secret-0123456789', 'humiq-shared-secret-for-sample'], HUMIQ_SAMPLE_BODY, 1765000120, true],
    'another secret' => [['a-new-secret-0123456789'], HUMIQ_SAMPLE_BODY, 1765000000, false],
    'a changed body' => [['humiq-shared-secret-for-sample'], str_replace('released', 'accepted', HUMIQ_SAMPLE_BODY), 1765000000, false],
    'too old' => [['humiq-shared-secret-for-sample'], HUMIQ_SAMPLE_BODY, 1765000301, false],
]);
