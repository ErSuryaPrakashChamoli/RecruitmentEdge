<?php

namespace App\Services\Salary;

use App\Enums\StatutoryItem;
use App\Models\StatutoryRuleChange;
use App\Models\User;
use App\Services\Metrics\MetricPeriod;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Str;

/**
 * Records that a law changed, from a date, for this client. The earlier rule stays in force until that date, and offers
 * already released keep their breakup.
 */
final class StatutoryRuleChanges
{
    /**
     * What a rule needs to be worked out: code => parameters that must be a number.
     *
     * @var array<string, array<int, string>>
     */
    private const array NEEDED = [
        'pf' => ['employee_rate', 'employer_rate', 'wage_ceiling'],
        'esi' => ['employee_rate', 'employer_rate', 'wage_ceiling'],
        'gratuity' => ['rate'],
        'bonus' => ['eligibility_ceiling', 'calculation_ceiling', 'minimum_rate'],
        StatutoryRules::WAGES => ['share'],
        StatutoryRules::INCOME_TAX => ['standard_deduction', 'rebate_upto', 'rebate_max', 'cess_rate'],
    ];

    public function __construct(private readonly StatutoryRules $rules) {}

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function record(string $code, ?string $state, string $effectiveFrom, array $parameters, string $source, User $actor): StatutoryRuleChange
    {
        if (! $actor->can('create', StatutoryRuleChange::class)) {
            throw new DomainException('Only an administrator can change a statutory rule.');
        }

        $item = StatutoryItem::tryFrom($code);

        if (($item === null && ! in_array($code, [StatutoryRules::WAGES, StatutoryRules::INCOME_TAX], true)) || ($item?->isByState() ?? false) !== ($state !== null) || ($state !== null && IndianStates::name($state) === null)) {
            throw new DomainException('There is no such statutory rule.');
        }

        if (Str::squish($source) === '') {
            throw new DomainException('Say where the change comes from: the notification, gazette or circular.');
        }

        $this->check($code, $parameters);

        $from = CarbonImmutable::parse($effectiveFrom)->toDateString();
        $inForce = $this->rules->for($code, $state)?->from;

        if ($inForce !== null && $inForce <= MetricPeriod::now()->toDateString() && $from < $inForce) {
            throw new DomainException('The rule in force started on '.CarbonImmutable::parse($inForce)->format('j M Y').', so an earlier one would never apply. Enter a later date.');
        }

        return StatutoryRuleChange::query()->create([
            'code' => $code,
            'state' => $state,
            'effective_from' => $from,
            'parameters' => $parameters,
            'source' => Str::limit(Str::squish($source), 500, ''),
            'created_by' => $actor->employee_id,
        ]);
    }

    /**
     * Takes back a change recorded by mistake: the rule before it applies again.
     */
    public function remove(StatutoryRuleChange $change, User $actor): void
    {
        if (! $actor->can('delete', $change)) {
            throw new DomainException('Only an administrator can change a statutory rule.');
        }

        $change->delete();
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function check(string $code, array $parameters): void
    {
        foreach (self::NEEDED[$code] ?? [] as $parameter) {
            if (! is_numeric($parameters[$parameter] ?? null) || $parameters[$parameter] < 0) {
                throw new DomainException('Fill in every rate and limit of the rule.');
            }
        }

        foreach ($parameters as $parameter => $value) {
            if ((str_ends_with($parameter, 'rate') || $parameter === 'share') && is_numeric($value) && ($value < 0 || $value > 1)) {
                throw new DomainException('A rate is between 0% and 100%.');
            }
        }

        if (($parameters[StatutoryRules::LEVIED] ?? true) === false) {
            return;
        }

        if ($code === StatutoryRules::INCOME_TAX) {
            $this->checkSlabs($parameters['slabs'] ?? null);

            if (array_filter(array_column((array) $parameters['slabs'], 1), fn (mixed $rate): bool => $rate < 0 || $rate > 1) !== []) {
                throw new DomainException('A rate is between 0% and 100%.');
            }
        }

        if ($code === StatutoryItem::ProfessionalTax->value) {
            $this->checkSlabs($parameters['slabs'] ?? null);

            foreach ((array) ($parameters['month_slabs'] ?? []) as $slabs) {
                $this->checkSlabs($slabs);
            }
        }

        if ($code === StatutoryItem::LabourWelfareFund->value) {
            if (blank($parameters['months'] ?? null) || (! isset($parameters['employee_rate']) && ! isset($parameters['slabs']) && ! is_numeric($parameters['employer_amount'] ?? null))) {
                throw new DomainException('Say in which months the fund is paid, and how much.');
            }

            if (isset($parameters['slabs'])) {
                $this->checkSlabs($parameters['slabs']);
            }
        }

        if ($code === StatutoryItem::StatutoryBonus->value && ($parameters['maximum_rate'] ?? 1) < $parameters['minimum_rate']) {
            throw new DomainException('The highest bonus cannot be lower than the lowest.');
        }
    }

    /**
     * Slabs go up, and the last one has no upper end, so every income falls in one.
     */
    private function checkSlabs(mixed $slabs): void
    {
        $slabs = array_values((array) $slabs);
        $ends = array_column($slabs, 0);
        $last = array_pop($ends);

        if ($slabs === [] || $last !== null || in_array(null, $ends, true)) {
            throw new DomainException('The last slab, and only that one, has no upper end ("and above").');
        }

        $ascending = $ends;
        sort($ascending);

        if ($ascending !== $ends || count(array_unique($ends)) !== count($ends)) {
            throw new DomainException('The slabs have to go up, from the lowest pay to the highest.');
        }
    }
}
