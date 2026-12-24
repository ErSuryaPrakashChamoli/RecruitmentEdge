<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use Database\Factories\ConsultantCategoryFactory;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A category a person is hired in, with its target and what counts towards it (owner, 2026-12-23; for every offer,
 * employee or consultant, since 2026-12-24). The recruiter chooses one on the offer; the letter names it and can list
 * every active category. The pay is the salary structure's, so the referral fee columns are no longer filled or read.
 * Kept by whoever manages the letters, and deactivated rather than deleted, because offers name it.
 */
#[Fillable(['name', 'description', 'target', 'target_unit', 'target_period', 'qualifying_basis', 'referral_fee', 'referral_fee_basis', 'sort_order', 'is_active'])]
class ConsultantCategory extends Model
{
    /** @use HasFactory<ConsultantCategoryFactory> */
    use Auditable, BelongsToTenant, HasFactory;

    /** What a target is counted over, as the letter says it: "25 qualified leads per month". */
    public const array PERIODS = ['day' => 'Day', 'week' => 'Week', 'month' => 'Month', 'quarter' => 'Quarter', 'year' => 'Year'];

    /** The columns of the letter's table of categories (Annexure A1). The pay is the salary structure's (owner, 2026-12-24). */
    public const array LETTER_COLUMNS = ['Category', 'Target', 'Qualifying Basis'];

    /** What the table says while no category is active. */
    public const string NONE_YET = 'No category is set up yet.';

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new DomainException('Categories are deactivated, never deleted.');
        });
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'sort_order' => 'integer'];
    }

    /**
     * "25 qualified leads per month".
     */
    public function targetInWords(): string
    {
        return "{$this->target} {$this->target_unit} per {$this->target_period}";
    }

    /**
     * The rows of the letter's table of categories, in LETTER_COLUMNS: every active category in its place.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public static function letterRows(): array
    {
        return self::forLetters()->map(fn (ConsultantCategory $category): array => [
            $category->name,
            $category->targetInWords(),
            $category->qualifying_basis,
        ])->values()->all();
    }

    /**
     * The active categories in the order the letter lists them.
     *
     * @return Collection<int, ConsultantCategory>
     */
    public static function forLetters(): Collection
    {
        return static::query()->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get();
    }

    /**
     * The categories a recruiter can choose, and the one an offer already has even when it was deactivated since.
     *
     * @return array<int, string> id => name
     */
    public static function options(?int $current = null): array
    {
        return static::query()
            ->where(fn ($query) => $query->where('is_active', true)->when($current !== null, fn ($query) => $query->orWhereKey($current)))
            ->orderBy('sort_order')->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }
}
