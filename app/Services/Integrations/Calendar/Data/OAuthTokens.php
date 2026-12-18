<?php

namespace App\Services\Integrations\Calendar\Data;

use Carbon\CarbonInterface;

/**
 * Tokens from an OAuth exchange/refresh. Never logged or serialised.
 */
final readonly class OAuthTokens
{
    /**
     * @param  array<int, string>  $scopes  the scopes the account owner granted (empty: the provider did not say)
     */
    public function __construct(
        public string $accessToken,
        public ?string $refreshToken,
        public CarbonInterface $expiresAt,
        public ?string $accountEmail = null,
        public array $scopes = [],
    ) {}
}
