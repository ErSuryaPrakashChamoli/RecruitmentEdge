<?php

namespace App\Services\InterviewRatings;

use App\Models\InterviewScorecard;
use App\Models\User;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The only writer of round types (InterviewScorecard), so no path can save factors whose weightage does not add up.
 * Deactivating and archiving go through MasterDataLifecycleService like other master data.
 *
 * @phpstan-import-type Factor from InterviewScorecard
 */
class InterviewScorecardService
{
    public const int MAX_FACTORS = 15;

    /**
     * @param  array{name?: string, description?: ?string, weight?: int|string|null, pass_percent?: int|string|null, factors?: array<int|string, array<string, mixed>>}  $data
     */
    public function create(User $actor, array $data): InterviewScorecard
    {
        $this->authorize($actor);

        return DB::transaction(function () use ($data): InterviewScorecard {
            $attributes = $this->attributes($data);

            return InterviewScorecard::query()->create([
                ...$attributes,
                'code' => $this->freeCode($attributes['name']),
                'sort_order' => (int) InterviewScorecard::withTrashed()->max('sort_order') + 1,
                'is_default' => InterviewScorecard::query()->where('is_default', true)->doesntExist(),
                'is_active' => true,
            ]);
        });
    }

    /**
     * @param  array{name?: string, description?: ?string, weight?: int|string|null, pass_percent?: int|string|null, factors?: array<int|string, array<string, mixed>>}  $data
     */
    public function update(User $actor, InterviewScorecard $scorecard, array $data): InterviewScorecard
    {
        $this->authorize($actor);
        $scorecard->update($this->attributes($data, $scorecard));

        return $scorecard;
    }

    /**
     * The round type an interview is rated on when nobody chose one.
     */
    public function makeDefault(User $actor, InterviewScorecard $scorecard): void
    {
        $this->authorize($actor);

        if (! $scorecard->is_active || $scorecard->trashed()) {
            throw new DomainException('Only an active round type can be the default.');
        }

        DB::transaction(function () use ($scorecard): void {
            InterviewScorecard::withTrashed()->where('is_default', true)->whereKeyNot($scorecard->id)->get()
                ->each(fn (InterviewScorecard $previous) => $previous->update(['is_default' => false]));

            $scorecard->update(['is_default' => true]);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{name: string, description: ?string, weight: int, pass_percent: ?int, factors: list<Factor>}
     */
    private function attributes(array $data, ?InterviewScorecard $scorecard = null): array
    {
        $name = Str::squish((string) ($data['name'] ?? ''));

        if ($name === '') {
            throw new DomainException('Give the round type a name.');
        }

        $taken = InterviewScorecard::withTrashed()->when($scorecard !== null, fn ($query) => $query->whereKeyNot($scorecard->id))->pluck('name')
            ->contains(fn (string $other): bool => Str::lower($other) === Str::lower($name));

        if ($taken) {
            throw new DomainException("There is already a round type called \"{$name}\". An archived one can be restored.");
        }

        $passPercent = filled($data['pass_percent'] ?? null) ? $this->percent($data['pass_percent'], 'The minimum for this round') : null;

        return [
            'name' => $name,
            'description' => filled($data['description'] ?? null) ? trim((string) $data['description']) : null,
            'weight' => $this->percent($data['weight'] ?? null, 'The weightage in the final rating'),
            'pass_percent' => $passPercent,
            'factors' => $this->factors($data['factors'] ?? [], collect($scorecard?->factors)->pluck('key')),
        ];
    }

    /**
     * @param  array<int|string, array<string, mixed>>  $rows
     * @param  Collection<int, string>  $existingKeys  a renamed factor keeps its key, so it stays the same factor
     * @return list<Factor>
     */
    private function factors(array $rows, Collection $existingKeys): array
    {
        $rows = collect($rows)->values();

        if ($rows->isEmpty() || $rows->count() > self::MAX_FACTORS) {
            throw new DomainException('A round type needs between 1 and '.self::MAX_FACTORS.' rating factors.');
        }

        $names = $rows->map(fn (array $row): string => Str::squish((string) ($row['name'] ?? '')));

        if ($names->contains('')) {
            throw new DomainException('Every rating factor needs a name.');
        }

        if ($names->map(fn (string $name): string => Str::lower($name))->duplicates()->isNotEmpty()) {
            throw new DomainException('Each rating factor can be listed only once.');
        }

        $used = [];
        $factors = $rows->map(function (array $row, int $position) use ($names, $existingKeys, &$used): array {
            $key = (string) ($row['key'] ?? '');

            if (! $existingKeys->contains($key) || in_array($key, $used, true)) {
                $key = $this->freeKey($names[$position], [...$existingKeys->all(), ...$used]);
            }

            $used[] = $key;

            // In the order MySQL returns JSON keys, so saving without a change is not recorded as one.
            return [
                'key' => $key,
                'name' => $names[$position],
                'weight' => $this->percent($row['weight'] ?? null, "The weightage of \"{$names[$position]}\""),
                'description' => filled($row['description'] ?? null) ? trim((string) $row['description']) : null,
            ];
        })->all();

        $total = array_sum(array_column($factors, 'weight'));

        if ($total !== 100) {
            throw new DomainException("The weightage of the factors adds up to {$total}%. It must be exactly 100%.");
        }

        return $factors;
    }

    private function percent(mixed $value, string $what): int
    {
        $percent = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);

        if ($percent === false) {
            throw new DomainException("{$what} must be a whole number from 1 to 100.");
        }

        return $percent;
    }

    /**
     * @param  list<string>  $taken
     */
    private function freeKey(string $name, array $taken): string
    {
        $base = Str::limit(Str::slug($name, '_'), 60, '') ?: 'factor';
        $key = $base;

        for ($number = 2; in_array($key, $taken, true); $number++) {
            $key = "{$base}_{$number}";
        }

        return $key;
    }

    private function freeCode(string $name): string
    {
        $base = Str::upper(Str::limit(Str::slug($name), 56, '')) ?: 'ROUND';
        $code = $base;

        for ($number = 2; InterviewScorecard::withTrashed()->where('code', $code)->exists(); $number++) {
            $code = "{$base}-{$number}";
        }

        return $code;
    }

    private function authorize(User $actor): void
    {
        if (! $actor->can('settings.manage')) {
            throw new AuthorizationException('Changing interview ratings requires settings.manage.');
        }
    }
}
