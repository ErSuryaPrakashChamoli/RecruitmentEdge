<?php

namespace App\Services\Salary;

use App\Enums\StatutoryRuleCheck;
use App\Models\StatutoryRuleChange;

/**
 * One statutory rule as it stands from a date: shipped with the release, or recorded by the client's administrator
 * (`change`). `code` is a StatutoryItem, 'wages' (what counts as wages under the Labour Codes) or 'income_tax'.
 */
final readonly class StatutoryRule
{
    /**
     * @param  array<string, mixed>  $parameters
     * @param  StatutoryRuleCheck|null  $check  how a shipped rule was checked; null for one the client recorded
     * @param  string|null  $outside  the people it is not due from, whom nothing in an offer tells apart
     */
    public function __construct(
        public string $code,
        public ?string $state,
        public string $from,
        public array $parameters,
        public string $source,
        public ?StatutoryRuleChange $change = null,
        public ?StatutoryRuleCheck $check = null,
        public ?string $checkNote = null,
        public ?string $outside = null,
    ) {}

    public function number(string $parameter, float $default = 0.0): float
    {
        $value = $this->parameters[$parameter] ?? null;

        return is_numeric($value) ? (float) $value : $default;
    }
}
