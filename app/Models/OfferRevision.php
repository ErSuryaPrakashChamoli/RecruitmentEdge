<?php

namespace App\Models;

use App\Enums\EmploymentType;
use App\Enums\OfferRevisionStatus;
use App\Models\Casts\StoredJson;
use App\Models\Concerns\BelongsToTenant;
use App\Services\Salary\SalaryBreakup;
use App\Services\SalaryApprovals\OfferedSalary;
use BackedEnum;
use Database\Factories\OfferRevisionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * Phase 8.3: one set of offer terms — the original release or a later revision. Written only by
 * OfferService. The terms never change once written; only the status moves on (a pending revision
 * is released or cancelled, a released one is superseded). While its salary is with the approvers
 * they may still change that (SalaryApprovals, which keeps what each of them changed).
 */
#[Fillable([
    'offer_id', 'revision', 'status', 'designation_id', 'department_id', 'employment_type', 'location_id', 'offered_ctc', 'fixed_salary', 'variable_salary',
    'joining_bonus', 'salary_structure_id', 'salary_options', 'salary_breakup', 'offer_expiry', 'expected_joining_date', 'offer_letter_template_id', 'offer_letter_body', 'letter_details', 'consultant_category_id', 'reason', 'requested_by', 'decided_by', 'decided_at',
])]
class OfferRevision extends Model
{
    /** @use HasFactory<OfferRevisionFactory> */
    use BelongsToTenant, HasFactory;

    /**
     * The offer terms a revision carries (copied onto the offer when it is released).
     *
     * @var array<int, string>
     */
    public const array TERMS = ['designation_id', 'department_id', 'employment_type', 'location_id', 'offered_ctc', 'fixed_salary', 'variable_salary', 'joining_bonus', 'salary_structure_id', 'salary_options', 'salary_breakup', 'offer_expiry', 'expected_joining_date', 'offer_letter_template_id', 'offer_letter_body', 'letter_details', 'consultant_category_id'];

    /**
     * @var array<int, string>
     */
    private const array STORED_AS_JSON = ['salary_options', 'salary_breakup', 'letter_details'];

    /**
     * @var array<int, string>
     */
    private const array MUTABLE = ['status', 'decided_by', 'decided_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'status' => OfferRevisionStatus::class,
            'employment_type' => EmploymentType::class,
            'offered_ctc' => 'decimal:2',
            'fixed_salary' => 'decimal:2',
            'variable_salary' => 'decimal:2',
            'joining_bonus' => 'decimal:2',
            'salary_options' => StoredJson::class,
            'salary_breakup' => StoredJson::class,
            'letter_details' => StoredJson::class,
            'offer_expiry' => 'date',
            'expected_joining_date' => 'date',
            'decided_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $revision): void {
            $isWithApprovers = $revision->getOriginal('status') === OfferRevisionStatus::AwaitingApproval;

            if (array_diff(array_keys($revision->getDirty()), self::MUTABLE, $isWithApprovers ? OfferedSalary::TERMS : []) !== []) {
                throw new LogicException('Offer revision terms are immutable — request a new revision.');
            }
        });
    }

    /**
     * @return BelongsTo<Offer, $this>
     */
    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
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
     * @return BelongsTo<Department, $this>
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class)->withTrashed();
    }

    /**
     * The request to approve its salary; none where it changes no pay, or where salaries need no approval.
     *
     * @return HasOne<SalaryApproval, $this>
     */
    public function salaryApproval(): HasOne
    {
        return $this->hasOne(SalaryApproval::class);
    }

    public function breakup(): ?SalaryBreakup
    {
        $breakup = SalaryBreakup::fromArray($this->salary_breakup);

        return $this->offer !== null ? $this->offer->shownBreakup($breakup) : $breakup;
    }

    /**
     * Names of the terms that differ between this revision and its offer. What is kept as JSON is compared by content:
     * MySQL gives it back in an order of its own.
     *
     * @param  array<string, mixed>  $first  terms as the models give them
     * @param  array<string, mixed>  $second
     * @return array<int, string>
     */
    public static function differences(array $first, array $second): array
    {
        $text = fn (mixed $value): string => $value instanceof BackedEnum ? (string) $value->value : (string) ($value ?? '');

        return array_values(array_filter(self::TERMS, fn (string $term): bool => in_array($term, self::STORED_AS_JSON, true)
            ? ! StoredJson::same($first[$term] ?? null, $second[$term] ?? null)
            : $text($first[$term] ?? null) !== $text($second[$term] ?? null)));
    }

    /**
     * The terms of an offer or a revision, ready to write to the other one or to compare with it.
     *
     * @return array<string, mixed>
     */
    public static function termsOf(Offer|self $holder): array
    {
        return collect(self::TERMS)
            ->mapWithKeys(fn (string $term): array => [$term => in_array($term, self::STORED_AS_JSON, true) ? $holder->getAttribute($term) : $holder->getRawOriginal($term)])
            ->all();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
