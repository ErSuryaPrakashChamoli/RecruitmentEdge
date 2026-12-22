<?php

namespace App\Models;

use App\Enums\EmploymentType;
use App\Enums\IncentivePayoutType;
use App\Enums\IncentiveSlabUpgradeMode;
use App\Enums\IncentiveTriggerEvent;
use App\Enums\TargetMetric;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\ReferencesActiveMasterData;
use Database\Factories\RecruitmentIncentiveRuleFactory;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Section 24: incentive rules are scoped by any combination of recruiter/department/designation/
 * location/employment type (all nullable — omit a scope to apply it broadly) and fire on a
 * configurable trigger event. `payout_type` decides the amount per occurrence: a `fixed_amount`, or
 * the RecruitmentIncentiveSlab band matching the recruiter's occurrence count / achievement on
 * `achievement_metric` for the month, with `slab_upgrade_mode` deciding whether a higher band also
 * re-prices the month's earlier occurrences. `retention_days`, when set, delays a calculation's move
 * out of Calculated until that many days after the triggering fact (Section 26).
 *
 * Retention and attrition (owner, 2026-12-22): a hire who leaves before the retention period is over earns nothing,
 * and `attrition_clauses` take a share back from a hire who leaves later, even once paid ("leaves before completing
 * 180 days: 50% back"). See recoveryFor(); IncentiveAttritionService applies it when the separation is confirmed.
 */
#[Fillable([
    'name',
    'trigger_event',
    'achievement_metric',
    'payout_type',
    'fixed_amount',
    'slab_upgrade_mode',
    'employee_id',
    'department_id',
    'designation_id',
    'location_id',
    'employment_type',
    'retention_days',
    'attrition_clauses',
    'effective_from',
    'effective_to',
    'is_active',
    'created_by',
])]
class RecruitmentIncentiveRule extends Model
{
    /** @use HasFactory<RecruitmentIncentiveRuleFactory> */
    use Auditable, BelongsToTenant, HasFactory, ReferencesActiveMasterData;

    /**
     * Phase 8.6 (D8.6-015): what a rule pays, for what and to whom. Once the rule has priced any
     * incentive these are locked — new terms are a new rule (end this one with effective_to).
     *
     * @var array<int, string>
     */
    public const array PRICING_ATTRIBUTES = [
        'trigger_event', 'achievement_metric', 'payout_type', 'fixed_amount', 'slab_upgrade_mode', 'retention_days',
        'attrition_clauses', 'employee_id', 'department_id', 'designation_id', 'location_id', 'employment_type', 'effective_from',
    ];

    protected static function booted(): void
    {
        static::saving(function (RecruitmentIncentiveRule $rule): void {
            if ($rule->payout_type === IncentivePayoutType::Fixed && (float) $rule->fixed_amount <= 0) {
                throw new DomainException('A fixed-rate incentive rule needs an amount greater than zero.');
            }

            // Phase 8.6 (D8.6-016): an effective range must run forwards.
            if ($rule->effective_from !== null && $rule->effective_to !== null && $rule->effective_to->lt($rule->effective_from)) {
                throw new DomainException('The effective-to date cannot be before the effective-from date.');
            }

            // Only when given: re-encoding untouched clauses could make a locked rule look changed.
            if ($rule->isDirty('attrition_clauses')) {
                $violation = self::attritionClauseViolation($rule->retention_days !== null ? (int) $rule->retention_days : null, $rule->attrition_clauses);

                if ($violation !== null) {
                    throw new DomainException($violation);
                }

                $rule->attrition_clauses = self::normaliseAttritionClauses($rule->attrition_clauses);
            }

            if ($rule->exists && $rule->isDirty(self::PRICING_ATTRIBUTES) && $rule->isUsed()) {
                throw new DomainException('This rule has already priced incentives, so its terms are locked. End it (set an effective-to date) and create a new rule for the new terms.');
            }
        });

        static::deleting(function (RecruitmentIncentiveRule $rule): void {
            if ($rule->isUsed()) {
                throw new DomainException('This rule has already priced incentives and cannot be deleted — end it with an effective-to date instead.');
            }
        });
    }

    /**
     * Whether any calculation (in any status) was priced by this rule (D8.6-015).
     */
    public function isUsed(): bool
    {
        return $this->exists && RecruiterIncentiveCalculation::query()->where('incentive_rule_id', $this->getKey())->exists();
    }

    protected function casts(): array
    {
        return [
            'trigger_event' => IncentiveTriggerEvent::class,
            'achievement_metric' => TargetMetric::class,
            'payout_type' => IncentivePayoutType::class,
            'fixed_amount' => 'decimal:2',
            'slab_upgrade_mode' => IncentiveSlabUpgradeMode::class,
            'employment_type' => EmploymentType::class,
            'attrition_clauses' => 'array',
            'effective_from' => 'date',
            'effective_to' => 'date',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * @return BelongsTo<Department, $this>
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Designation, $this>
     */
    public function designation(): BelongsTo
    {
        return $this->belongsTo(Designation::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'created_by');
    }

    /**
     * @return HasMany<RecruitmentIncentiveSlab, $this>
     */
    public function slabs(): HasMany
    {
        return $this->hasMany(RecruitmentIncentiveSlab::class, 'incentive_rule_id')->orderBy('achievement_min');
    }

    /**
     * Whether this rule applies to the given recruiter, based on its configured scope columns —
     * an unset scope column matches everyone.
     */
    public function appliesTo(Employee $recruiter): bool
    {
        return ($this->employee_id === null || $this->employee_id === $recruiter->id)
            && ($this->department_id === null || $this->department_id === $recruiter->department_id)
            && ($this->designation_id === null || $this->designation_id === $recruiter->designation_id)
            && ($this->location_id === null || $this->location_id === $recruiter->location_id);
    }

    /**
     * The attrition clauses, shortest period first: the hire leaves before completing `days` days, so `percent` % of
     * the incentive is taken back.
     *
     * @return list<array{days: int, percent: float}>
     */
    public function attritionClauses(): array
    {
        return self::normaliseAttritionClauses($this->attrition_clauses) ?? [];
    }

    /**
     * What this rule takes back from an incentive whose hire left after $daysServed days: all of it when the hire left
     * before the retention period was over, else the share of the first attrition clause whose period the hire did not
     * complete. Null when the hire stayed long enough, or the rule has neither.
     *
     * @return array{percent: float, terms: string}|null
     */
    public function recoveryFor(int $daysServed): ?array
    {
        if ($this->retention_days !== null && $daysServed < (int) $this->retention_days) {
            return ['percent' => 100.0, 'terms' => "before the {$this->retention_days}-day retention period was over"];
        }

        foreach ($this->attritionClauses() as $clause) {
            if ($daysServed < $clause['days']) {
                return ['percent' => $clause['percent'], 'terms' => "before completing {$clause['days']} days"];
            }
        }

        return null;
    }

    /**
     * The retention period and attrition clauses in a line, e.g. "90-day retention · 50% back if the hire leaves before
     * 180 days". Null when the rule has neither.
     */
    public function retentionSummary(): ?string
    {
        $parts = $this->retention_days !== null ? ["{$this->retention_days}-day retention"] : [];

        foreach ($this->attritionClauses() as $clause) {
            $parts[] = self::formatPercent($clause['percent'])."% back if the hire leaves before {$clause['days']} days";
        }

        return $parts !== [] ? implode(' · ', $parts) : null;
    }

    /**
     * Why these attrition clauses cannot be saved, or null. The one check, used by the form and by the saving guard.
     */
    public static function attritionClauseViolation(?int $retentionDays, mixed $clauses): ?string
    {
        $seen = [];

        foreach (is_array($clauses) ? $clauses : [] as $clause) {
            $days = is_array($clause) ? ($clause['days'] ?? null) : null;
            $percent = is_array($clause) ? ($clause['percent'] ?? null) : null;

            if (blank($days) && blank($percent)) {
                continue;
            }

            if (! is_numeric($days) || (float) $days !== floor((float) $days) || (int) $days < 1 || (int) $days > 3650) {
                return 'Each attrition clause needs a whole number of days, from 1 to 3650.';
            }

            if (! is_numeric($percent) || (float) $percent <= 0 || (float) $percent > 100) {
                return 'Each attrition clause takes back more than 0% and at most 100% of the incentive.';
            }

            if (isset($seen[(int) $days])) {
                return 'Two attrition clauses have the same period ('.(int) $days.' days).';
            }

            if ($retentionDays !== null && (int) $days <= $retentionDays) {
                return "An attrition clause must be longer than the {$retentionDays}-day retention period: a hire who leaves inside it already earns nothing.";
            }

            $seen[(int) $days] = true;
        }

        return null;
    }

    /**
     * The clauses as stored: whole days, shares to two places, shortest period first; null when there are none.
     *
     * @return list<array{days: int, percent: float}>|null
     */
    public static function normaliseAttritionClauses(mixed $clauses): ?array
    {
        $normalised = collect(is_array($clauses) ? $clauses : [])
            ->filter(fn (mixed $clause): bool => is_array($clause) && is_numeric($clause['days'] ?? null) && is_numeric($clause['percent'] ?? null))
            ->map(fn (array $clause): array => ['days' => (int) $clause['days'], 'percent' => round((float) $clause['percent'], 2)])
            ->sortBy('days')
            ->values()
            ->all();

        return $normalised !== [] ? $normalised : null;
    }

    /**
     * 50 → "50", 33.5 → "33.5".
     */
    public static function formatPercent(float $percent): string
    {
        return rtrim(rtrim(number_format($percent, 2, '.', ''), '0'), '.');
    }

    /**
     * A slab-basis value in this rule's unit: "4 joinings" for Slab by count, "80.0%" otherwise.
     */
    public function formatSlabBasis(float $value): string
    {
        return $this->payout_type === IncentivePayoutType::SlabByCount
            ? number_format($value).' '.$this->trigger_event->countNoun()
            : number_format($value, 1).'%';
    }

    /**
     * Phase 8.6 (D8.6-005): master data taken up by this record must be in service.
     *
     * @return array<string, class-string<Model>>
     */
    public function activeMasterDataReferences(): array
    {
        return [
            'department_id' => Department::class,
            'designation_id' => Designation::class,
            'location_id' => Location::class,
        ];
    }
}
