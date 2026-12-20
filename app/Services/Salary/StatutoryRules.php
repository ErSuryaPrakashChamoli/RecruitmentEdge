<?php

namespace App\Services\Salary;

use App\Enums\StatutoryItem;
use App\Enums\StatutoryRuleCheck;
use App\Models\StatutoryRuleChange;
use App\Services\Metrics\MetricPeriod;
use DomainException;
use Illuminate\Support\Collection;

/**
 * The statutory rule in force on a date: what config statutory_rules ships, and on top of it what the client's
 * administrator recorded when a law changed (statutory_rule_changes). The latest one that has taken effect wins; of two
 * from the same date, the recorded one. A date before every rule gets the earliest.
 */
final class StatutoryRules
{
    /** The rule that says what counts as wages; it has no switch of its own. */
    public const string WAGES = 'wages';

    /** Income tax on the pay. It has no switch either: the law takes it off whatever was agreed. */
    public const string INCOME_TAX = 'income_tax';

    /** The parameter of a recorded change that says the state no longer levies it (false), or does (true). */
    public const string LEVIED = 'levied';

    public function for(StatutoryItem|string $item, ?string $state = null, ?string $on = null): ?StatutoryRule
    {
        $rules = $this->versions($item, $state);
        $on ??= MetricPeriod::now()->toDateString();

        return $rules->last(fn (StatutoryRule $rule): bool => $rule->from <= $on) ?? $rules->first();
    }

    /**
     * The rule of an item that is the same all over India.
     *
     * @throws DomainException when there is none on record
     */
    public function countryRule(StatutoryItem $item, string $on): StatutoryRule
    {
        return $this->for($item, null, $on) ?? throw new DomainException("There is no rule on record for {$item->label()}.");
    }

    /**
     * Whether a state levies professional tax or the labour welfare fund on a date. A state that does not is "not
     * applicable": nothing is taken off and nothing is missing.
     */
    public function levies(StatutoryItem $item, ?string $state, ?string $on = null): bool
    {
        $recorded = $this->for($item, $state, $on)?->parameters[self::LEVIED] ?? null;

        return $recorded !== null ? (bool) $recorded : (bool) config("statutory_rules.states.{$state}.{$item->value}", false);
    }

    /**
     * Every version of a rule, the earliest first.
     *
     * @return Collection<int, StatutoryRule>
     */
    public function versions(StatutoryItem|string $item, ?string $state = null): Collection
    {
        $code = $item instanceof StatutoryItem ? $item->value : $item;

        $shipped = collect((array) config('statutory_rules.rules'))
            ->where('code', $code)
            ->filter(fn (array $rule): bool => $rule['state'] === $state)
            ->map(fn (array $rule): StatutoryRule => new StatutoryRule(
                code: $code,
                state: $state,
                from: $rule['from'],
                parameters: $rule['parameters'],
                source: $rule['source'],
                check: StatutoryRuleCheck::from($rule['checked']),
                checkNote: $rule['check_note'] ?? null,
                outside: $rule['outside'] ?? null,
            ));

        $recorded = $this->changes()
            ->filter(fn (StatutoryRuleChange $change): bool => $change->code === $code && $change->state === $state)
            ->map(fn (StatutoryRuleChange $change): StatutoryRule => new StatutoryRule($code, $state, $change->effective_from->toDateString(), $change->parameters, $change->source, $change));

        return $shipped->concat($recorded)->sortBy([
            fn (StatutoryRule $a, StatutoryRule $b): int => $a->from <=> $b->from,
            fn (StatutoryRule $a, StatutoryRule $b): int => ($a->change->id ?? 0) <=> ($b->change->id ?? 0),
        ])->values();
    }

    /**
     * @return Collection<int, StatutoryRuleChange>
     */
    private function changes(): Collection
    {
        // One breakup asks for half a dozen rules.
        return once(fn (): Collection => StatutoryRuleChange::query()->orderBy('effective_from')->orderBy('id')->get());
    }
}
