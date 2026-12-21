<?php

namespace App\Models;

use App\Enums\FeedbackRecommendation;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\GuardsLifecycleAttributes;
use App\Services\ClientCurrency;
use Database\Factories\InterviewFeedbackFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * @phpstan-import-type Factor from InterviewScorecard
 * @phpstan-import-type Snapshot from InterviewScorecard
 */
#[Fillable(['interview_id', 'interviewer_id', 'score', 'ratings', 'scorecard_id', 'scorecard_snapshot', 'score_percent', 'recommendation', 'feedback', 'proposed_net_salary', 'submitted_by', 'version', 'is_current', 'supersedes_id', 'correction_reason', 'locked_at'])]
class InterviewFeedback extends Model
{
    /** @use HasFactory<InterviewFeedbackFactory> */
    use BelongsToTenant, GuardsLifecycleAttributes, HasFactory;

    /**
     * Phase 8.3: feedback is written only by InterviewFeedbackService — submitted by the assigned
     * interviewer only, locked by the interview decision, and corrected by them only as a new
     * version with a reason.
     *
     * @return array<int, string>
     */
    public function lifecycleAttributes(): array
    {
        return ['interview_id', 'interviewer_id', 'score', 'ratings', 'scorecard_id', 'scorecard_snapshot', 'score_percent', 'recommendation', 'feedback', 'proposed_net_salary', 'submitted_by', 'version', 'is_current', 'supersedes_id', 'correction_reason', 'locked_at'];
    }

    public function lifecycleOwner(): string
    {
        return 'InterviewFeedbackService';
    }

    public const int RATING_MAX = 5;

    /**
     * What each rating means, shown beside the number wherever a rating is chosen.
     *
     * @var array<int, string>
     */
    public const array RATING_LABELS = [
        1 => 'Poor',
        2 => 'Below Average',
        3 => 'Average',
        4 => 'Good',
        5 => 'Excellent',
    ];

    /**
     * `score_percent` is the round's rating: each factor's rating by its weightage. `score` is the same figure out of
     * 10, as reports and the Copilot read it. Feedback from before round types existed may hold a score somebody typed;
     * that one stands.
     */
    protected static function booted(): void
    {
        static::saving(function (self $feedback): void {
            $feedback->ratings = self::normalizeRatings($feedback->ratings, $feedback->factors());

            if ($feedback->score === null && $feedback->ratings !== null) {
                $feedback->score_percent = self::percentFrom($feedback->factors(), $feedback->ratings);
                $feedback->score = round((float) $feedback->score_percent / 10, 1);
            }

            if ($feedback->score_percent === null && $feedback->score !== null) {
                $feedback->score_percent = (float) $feedback->score * 10;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'recommendation' => FeedbackRecommendation::class,
            'score' => 'decimal:1',
            'ratings' => 'array',
            'scorecard_snapshot' => 'array',
            'score_percent' => 'decimal:2',
            'proposed_net_salary' => 'decimal:2',
            'is_current' => 'boolean',
            'locked_at' => 'datetime',
        ];
    }

    /**
     * The round type, factors and weightage the ratings were given under.
     *
     * @return Snapshot
     */
    public function scorecardSnapshot(): array
    {
        return $this->scorecard_snapshot ?? [
            'name' => $this->interview?->round_name ?? 'General Interview',
            'weight' => InterviewScorecard::DEFAULT_WEIGHT,
            'pass_percent' => null,
            'factors' => InterviewScorecard::GENERAL_FACTORS,
        ];
    }

    /**
     * @return list<Factor>
     */
    public function factors(): array
    {
        return $this->scorecard_snapshot['factors'] ?? InterviewScorecard::GENERAL_FACTORS;
    }

    /**
     * Each rated factor with its rating in words and the points it adds to the round's rating.
     *
     * @return Collection<int, array{key: string, name: string, weight: int, rating: int, label: string, points: float}>
     */
    public function factorRatings(): Collection
    {
        $rated = collect($this->factors())->filter(fn (array $factor): bool => isset($this->ratings[$factor['key']]))->values();
        $totalWeight = $rated->sum('weight');

        return $rated->map(fn (array $factor): array => [
            'key' => $factor['key'],
            'name' => $factor['name'],
            'weight' => $factor['weight'],
            'rating' => $this->ratings[$factor['key']],
            'label' => self::ratingOptions()[$this->ratings[$factor['key']]],
            'points' => $this->ratings[$factor['key']] / self::RATING_MAX * $factor['weight'] / $totalWeight * 100,
        ]);
    }

    /**
     * Keeps only the given factors with a whole rating within 1..RATING_MAX; null when none remain.
     *
     * @param  array<string, mixed>|null  $ratings
     * @param  list<Factor>  $factors
     * @return array<string, int>|null
     */
    public static function normalizeRatings(?array $ratings, array $factors): ?array
    {
        $normalized = collect($ratings ?? [])
            ->only(array_column($factors, 'key'))
            ->filter(fn (mixed $rating): bool => is_numeric($rating) && (int) $rating >= 1 && (int) $rating <= self::RATING_MAX)
            ->map(fn (mixed $rating): int => (int) $rating)
            ->all();

        return $normalized === [] ? null : $normalized;
    }

    /**
     * The choices for a rating field, e.g. 1 => "1 – Poor".
     *
     * @return array<int, string>
     */
    public static function ratingOptions(): array
    {
        return collect(self::RATING_LABELS)
            ->map(fn (string $label, int $rating): string => "{$rating} – {$label}")
            ->all();
    }

    /**
     * The ratings by weightage as a percentage: 5 on every factor is 100%. Null while nothing is rated; until every
     * factor is, the rated ones share the weightage.
     *
     * @param  list<Factor>  $factors
     * @param  array<string, mixed>|null  $ratings
     */
    public static function percentFrom(array $factors, ?array $ratings): ?float
    {
        $ratings = self::normalizeRatings($ratings, $factors);

        if ($ratings === null) {
            return null;
        }

        $rated = collect($factors)->filter(fn (array $factor): bool => isset($ratings[$factor['key']]));

        return round($rated->sum(fn (array $factor): int => $ratings[$factor['key']] * $factor['weight']) / ($rated->sum('weight') * self::RATING_MAX) * 100, 2);
    }

    /**
     * A compact human-readable summary, e.g. "Technical 4/5 · Communication 3/5".
     */
    public function ratingsSummary(): ?string
    {
        if (blank($this->ratings)) {
            return null;
        }

        return $this->factorRatings()
            ->map(fn (array $factor): string => "{$factor['name']} {$factor['rating']}/".self::RATING_MAX)
            ->implode(' · ');
    }

    /**
     * "₹45,000 a month": the net pay the interviewer of the final round proposes, a reference for HR that sets nothing.
     * It is pay: show it only to somebody who may viewProposedPay() of the interview.
     */
    public function proposedPay(): ?string
    {
        return $this->proposed_net_salary !== null ? ClientCurrency::format($this->proposed_net_salary, 0).' a month' : null;
    }

    /**
     * @return BelongsTo<Interview, $this>
     */
    public function interview(): BelongsTo
    {
        return $this->belongsTo(Interview::class);
    }

    public function isLocked(): bool
    {
        return $this->locked_at !== null;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /**
     * @return BelongsTo<InterviewFeedback, $this>
     */
    public function supersedes(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_id');
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function interviewer(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'interviewer_id');
    }
}
