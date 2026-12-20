<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\GovernedMasterData;
use Database\Factories\InterviewScorecardFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * A kind of interview round ("HR Round", "Hiring Manager Round") and what it is rated on: its factors with their
 * weightage (together 100%), how much the round counts in a candidate's final rating, and the minimum it needs on its
 * own. Written by InterviewScorecardService. Feedback keeps a copy (snapshot()) of what it was rated under, so a change
 * here applies to feedback given from then on.
 *
 * @phpstan-type Factor array{key: string, name: string, weight: int, description: ?string}
 * @phpstan-type Snapshot array{name: string, weight: int, pass_percent: ?int, factors: list<Factor>}
 */
#[Fillable(['name', 'code', 'description', 'factors', 'weight', 'pass_percent', 'is_default', 'sort_order', 'is_active'])]
class InterviewScorecard extends Model
{
    /** @use HasFactory<InterviewScorecardFactory> */
    use Auditable, BelongsToTenant, GovernedMasterData, HasFactory, SoftDeletes;

    public const int DEFAULT_WEIGHT = 50;

    /**
     * What a round without a round type is rated on when the organisation has no default one, and what feedback given
     * before round types existed was rated on.
     *
     * @var list<Factor>
     */
    public const array GENERAL_FACTORS = [
        ['key' => 'technical', 'name' => 'Technical', 'weight' => 25, 'description' => null],
        ['key' => 'communication', 'name' => 'Communication', 'weight' => 25, 'description' => null],
        ['key' => 'problem_solving', 'name' => 'Problem Solving', 'weight' => 25, 'description' => null],
        ['key' => 'culture_fit', 'name' => 'Culture Fit', 'weight' => 25, 'description' => null],
    ];

    /**
     * The round types a new organisation starts with, by code: name, then each factor's weightage.
     *
     * @var array<string, array{name: string, factors: array<string, int>}>
     */
    public const array STARTERS = [
        'GENERAL' => ['name' => 'General Interview', 'factors' => ['Technical' => 25, 'Communication' => 25, 'Problem Solving' => 25, 'Culture Fit' => 25]],
        'HR-ROUND' => ['name' => 'HR Round', 'factors' => ['Communication' => 30, 'Attitude and Motivation' => 25, 'Culture Fit' => 25, 'Salary and Notice Period Fit' => 20]],
        'HIRING-MANAGER-ROUND' => ['name' => 'Hiring Manager Round', 'factors' => ['Job Knowledge' => 35, 'Relevant Experience' => 25, 'Problem Solving' => 25, 'Ownership' => 15]],
        'SALES-ROUND' => ['name' => 'Sales Round', 'factors' => ['Selling Skills' => 35, 'Communication' => 25, 'Customer Handling' => 25, 'Product Knowledge' => 15]],
        'OPERATIONS-ROUND' => ['name' => 'Operations Round', 'factors' => ['Process Knowledge' => 35, 'Problem Solving' => 25, 'Planning' => 25, 'Teamwork' => 15]],
        'FINAL-ROUND' => ['name' => 'Final Round', 'factors' => ['Overall Suitability' => 40, 'Growth Potential' => 30, 'Culture Fit' => 30]],
    ];

    protected function casts(): array
    {
        return [
            'factors' => 'array',
            'weight' => 'integer',
            'pass_percent' => 'integer',
            'is_default' => 'boolean',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @param  Builder<InterviewScorecard>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('is_active', true)->orderBy('sort_order')->orderBy('name');
    }

    /**
     * The round type used when an interview has none: the organisation's default, or the general factors.
     */
    public static function fallback(): self
    {
        return self::query()->active()->where('is_default', true)->first()
            ?? new self(['name' => 'General Interview', 'factors' => self::GENERAL_FACTORS, 'weight' => self::DEFAULT_WEIGHT]);
    }

    /**
     * The round types to choose from; $keep stays offered although it is no longer active.
     *
     * @return array<int, string>
     */
    public static function options(?int $keep = null): array
    {
        $kept = $keep !== null ? self::withTrashed()->find($keep) : null;

        return ($kept !== null ? [$kept->id => $kept->displayName()] : []) + self::query()->active()->pluck('name', 'id')->all();
    }

    /**
     * The active round type a name typed elsewhere (a scheduling link, the Copilot) stands for.
     */
    public static function findByName(?string $name): ?self
    {
        $wanted = Str::lower(Str::squish((string) $name));

        return $wanted === '' ? null : self::query()->active()->get()->first(fn (self $scorecard): bool => Str::lower($scorecard->name) === $wanted);
    }

    /**
     * What feedback keeps: the rules its ratings were given under.
     *
     * @return Snapshot
     */
    public function snapshot(): array
    {
        return [
            'name' => (string) $this->name,
            'weight' => (int) $this->weight,
            'pass_percent' => $this->pass_percent,
            'factors' => $this->factors,
        ];
    }

    /**
     * "Communication 30% · Attitude and Motivation 25% · …"
     */
    public function factorSummary(): string
    {
        return collect($this->factors)->map(fn (array $factor): string => "{$factor['name']} {$factor['weight']}%")->implode(' · ');
    }
}
