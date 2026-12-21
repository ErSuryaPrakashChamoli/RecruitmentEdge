<?php

namespace App\Filament\Support;

use App\Enums\EmploymentType;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Location;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Section;

/**
 * "Who gets it": the positions an offer letter or a salary structure is for (App\Models\Concerns\ForPositions).
 */
class PositionFields
{
    public static function section(string $heading, string $what): Section
    {
        return Section::make($heading)
            ->description("An offer gets this {$what} by itself when its position fits everything chosen here. Leave all empty to pick it by hand only, or to keep it as the default.")
            ->columns(['default' => 1, 'md' => 2, 'xl' => 4])
            ->columnSpanFull()
            ->schema([
                self::select('employment_types', 'Employment types', fn (): array => collect(EmploymentType::cases())->mapWithKeys(fn (EmploymentType $type): array => [$type->value => $type->label()])->all()),
                self::select('department_ids', 'Departments', fn (): array => Department::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all()),
                self::select('designation_ids', 'Designations', fn (): array => Designation::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all()),
                self::select('location_ids', 'Locations', fn (): array => Location::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all()),
            ]);
    }

    /**
     * @param  Closure(): array<int|string, string>  $options
     */
    private static function select(string $criterion, string $label, Closure $options): Select
    {
        return Select::make("applies_to.{$criterion}")
            ->label($label)
            ->multiple()
            ->searchable()
            ->preload()
            ->placeholder('Any')
            ->options($options)
            // One archived since stays chosen without being offered again.
            ->getOptionLabelsUsing(fn (array $values): array => match ($criterion) {
                'employment_types' => array_intersect_key($options(), array_flip($values)),
                'department_ids' => Department::withTrashed()->whereKey($values)->pluck('name', 'id')->all(),
                'designation_ids' => Designation::withTrashed()->whereKey($values)->pluck('name', 'id')->all(),
                default => Location::withTrashed()->whereKey($values)->pluck('name', 'id')->all(),
            });
    }
}
