<?php

namespace App\Models;

use App\Enums\EmploymentType;
use App\Enums\PayBasis;
use App\Enums\SalaryCalculation;
use App\Models\Casts\StoredJson;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\ForPositions;
use App\Services\OfferPosition;
use App\Services\Salary\SalaryStructureDefinition;
use Database\Factories\SalaryStructureFactory;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * How a yearly CTC is split into a salary, made by the client's administrator: the components, which statutory items it
 * gives and which of them may be left out on an offer. Every save is checked (SalaryStructureDefinition), so it can always
 * be worked out. An offer keeps its own copy of the result, so changing a structure never alters a released offer.
 *
 * At most one is the default. An offer gets the one made for its position, else the default (OfferSalary). A consultant
 * is paid only by a structure whose "Applies to" names the employment type Consultant, never by the default for employees,
 * and an employee never by one made for consultants alone (owner, 2026-12-25).
 *
 * pay_basis says whether it pays a fixed amount or a commission (owner, 2026-12-24): what the letter calls it.
 */
#[Fillable(['name', 'pay_basis', 'components', 'statutory', 'applies_to', 'humiq_structure_code', 'is_default', 'is_active', 'created_by'])]
class SalaryStructure extends Model
{
    /** @use HasFactory<SalaryStructureFactory> */
    use Auditable, BelongsToTenant, ForPositions, HasFactory;

    protected static function booted(): void
    {
        static::saving(function (SalaryStructure $structure): void {
            $structure->components = SalaryStructureDefinition::components($structure->components);
            $structure->statutory = SalaryStructureDefinition::statutory($structure->statutory);

            if ($structure->is_default && ! $structure->is_active) {
                throw new DomainException('The default salary structure has to be active.');
            }
        });

        static::saved(function (SalaryStructure $structure): void {
            if ($structure->is_default) {
                // One at a time (not a mass update) so each cleared default is audited.
                static::query()->whereKeyNot($structure->getKey())->where('is_default', true)->get()
                    ->each(fn (SalaryStructure $other) => $other->update(['is_default' => false]));
            }
        });

        static::deleting(function (SalaryStructure $structure): void {
            if ($structure->isReferenced()) {
                throw new DomainException('This salary structure was chosen for offers. Switch it off instead of deleting it.');
            }
        });
    }

    public static function for(OfferPosition $position): ?self
    {
        $suits = fn (self $structure): bool => $structure->suits($position->employmentType);

        return static::bestFor($position, $suits)
            ?? static::query()->where('is_default', true)->where('is_active', true)->get()->first($suits);
    }

    /**
     * Whether it may pay somebody of this employment type: a consultant only by one made for consultants, anybody else by
     * one that names no employment type or theirs among others.
     */
    public function suits(EmploymentType|string|null $employmentType): bool
    {
        $consultant = EmploymentType::Consultant->value;
        $types = (array) ($this->applies_to['employment_types'] ?? []);

        return ($employmentType instanceof EmploymentType ? $employmentType->value : $employmentType) === $consultant
            ? in_array($consultant, $types, true)
            : $types === [] || array_diff($types, [$consultant]) !== [];
    }

    /**
     * Only for consultants: its "Applies to" names the employment type Consultant alone.
     */
    public function isForConsultantsOnly(): bool
    {
        return ! $this->suits(null);
    }

    /**
     * Whether an offer with this structure gets its CTC from the amounts of the components, instead of splitting a CTC.
     */
    public function addsUp(): bool
    {
        return SalaryStructureDefinition::addsUp($this->components);
    }

    /**
     * Whether a component has no amount until somebody types one on the offer.
     */
    public function leavesAmountsOpen(): bool
    {
        return in_array(SalaryCalculation::PerOffer->value, array_column($this->components, 'calculation'), true);
    }

    public function isReferenced(): bool
    {
        return $this->offers()->exists() || OfferRevision::query()->where('salary_structure_id', $this->getKey())->exists();
    }

    protected $attributes = ['pay_basis' => 'fixed'];

    protected function casts(): array
    {
        return [
            'components' => StoredJson::class,
            'statutory' => StoredJson::class,
            'pay_basis' => PayBasis::class,
            'is_default' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return HasMany<Offer, $this>
     */
    public function offers(): HasMany
    {
        return $this->hasMany(Offer::class);
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'created_by');
    }
}
