<?php

namespace App\Models\Concerns;

use App\Enums\EmploymentType;
use App\Models\Casts\StoredJson;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Location;
use App\Services\OfferPosition;
use Closure;
use Illuminate\Support\Collection;

/**
 * Something the administrator makes for certain positions (an offer letter, a salary structure), chosen for an offer by
 * itself: the active one whose every filled-in criterion fits the position, and of several the one that names most of
 * them, then the older one. One without criteria is never chosen this way; it is the default, or picked by hand.
 */
trait ForPositions
{
    /**
     * Criterion => the property of OfferPosition it is compared with.
     *
     * @var array<string, string>
     */
    public const array POSITION_CRITERIA = [
        'employment_types' => 'employmentType',
        'department_ids' => 'departmentId',
        'designation_ids' => 'designationId',
        'location_ids' => 'locationId',
    ];

    public function initializeForPositions(): void
    {
        $this->mergeCasts(['applies_to' => StoredJson::class]);
    }

    /**
     * Kept without empty criteria, and null when none is left.
     */
    protected static function bootForPositions(): void
    {
        static::saving(function (self $model): void {
            $kept = [];

            foreach (array_keys(self::POSITION_CRITERIA) as $criterion) {
                $chosen = array_values(array_filter((array) ($model->applies_to[$criterion] ?? []), filled(...)));

                if ($chosen !== []) {
                    $kept[$criterion] = $criterion === 'employment_types'
                        ? array_map(fn (mixed $type): string => $type instanceof EmploymentType ? $type->value : (string) $type, $chosen)
                        : array_map(intval(...), $chosen);
                }
            }

            $model->applies_to = $kept === [] ? null : $kept;
        });
    }

    /**
     * @param  (Closure(static): bool)|null  $alsoMust  what the one chosen has to be besides fitting the position
     */
    public static function bestFor(OfferPosition $position, ?Closure $alsoMust = null): ?static
    {
        return static::query()->where('is_active', true)->whereNotNull('applies_to')->orderBy('id')->get()
            ->filter(fn (self $candidate): bool => $candidate->fits($position) && ($alsoMust === null || $alsoMust($candidate)))
            ->sortByDesc(fn (self $candidate): int => count($candidate->applies_to ?? []))
            ->first();
    }

    public function fits(OfferPosition $position): bool
    {
        return filled($this->applies_to)
            && array_all($this->applies_to, fn (array $chosen, string $criterion): bool => in_array($position->{self::POSITION_CRITERIA[$criterion]}, $chosen, true));
    }

    /**
     * "Internship · Sales, Marketing · Mumbai", or null when it names no position.
     */
    public function positionsLabel(): ?string
    {
        $names = fn (string $model, array $ids): string => $this->namesOf($model)->only($ids)->implode(', ');

        $parts = collect($this->applies_to ?? [])->map(fn (array $chosen, string $criterion): string => match ($criterion) {
            'employment_types' => collect($chosen)->map(fn (string $type): string => EmploymentType::tryFrom($type)?->label() ?? $type)->implode(', '),
            'department_ids' => $names(Department::class, $chosen),
            'designation_ids' => $names(Designation::class, $chosen),
            default => $names(Location::class, $chosen),
        })->filter();

        return $parts->isEmpty() ? null : $parts->implode(' · ');
    }

    /**
     * @param  class-string<Department|Designation|Location>  $model
     * @return Collection<int, string>
     */
    private function namesOf(string $model): Collection
    {
        // A list shows one line per record; the names are read once per request.
        return once(fn (): Collection => $model::withTrashed()->pluck('name', 'id'));
    }
}
