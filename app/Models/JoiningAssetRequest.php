<?php

namespace App\Models;

use App\Enums\AssetRequestStatus;
use App\Enums\JoinerAsset;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Services\HierarchyService;
use App\Services\JoiningAssetService;
use Database\Factories\JoiningAssetRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * What the asset team is asked to have ready for one new joiner (owner's request, 2026-12-22): one per joining, written
 * only by JoiningAssetService. `items` is a list of {asset, details, allocated}: what the recruiter asked for and, once
 * ready, what the asset team gave; `official_email` is the address the asset team set up (2026-12-23). Audited on every
 * change (no history table of its own).
 */
#[Fillable([
    'candidate_joining_id', 'status', 'items', 'notes', 'requested_by', 'requested_at', 'answered_by', 'answered_at', 'answer_note',
    'official_email', 'not_ready_reason', 'ready_expected_on', 'go_ahead_by', 'go_ahead_at', 'go_ahead_reason', 'revoked_at', 'revoked_reason',
])]
class JoiningAssetRequest extends Model
{
    /** @use HasFactory<JoiningAssetRequestFactory> */
    use Auditable, BelongsToTenant, HasFactory;

    protected function casts(): array
    {
        return [
            'status' => AssetRequestStatus::class,
            'items' => 'array',
            'requested_at' => 'datetime',
            'answered_at' => 'datetime',
            'ready_expected_on' => 'date',
            'go_ahead_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * Whether the person may still not join: the assets are not ready and nobody has let them join without.
     */
    public function holdsJoining(): bool
    {
        return $this->status->isWaiting() && $this->go_ahead_at === null;
    }

    /**
     * The items asked for, each as "Laptop (i5, 16 GB)" and, once given, " — given: Dell 5420 SN 4411".
     *
     * @return list<string>
     */
    public function itemLines(bool $withAllocation = true): array
    {
        return collect($this->items ?? [])
            ->map(function (array $item) use ($withAllocation): string {
                $label = JoinerAsset::tryFrom((string) ($item['asset'] ?? ''))?->label() ?? 'Other';
                $details = trim((string) ($item['details'] ?? ''));
                $allocated = trim((string) ($item['allocated'] ?? ''));

                return $label.($details !== '' ? " ({$details})" : '').($withAllocation && $allocated !== '' ? " — given: {$allocated}" : '');
            })
            ->values()
            ->all();
    }

    /**
     * "Laptop, Email account and ID card": what was asked for, in one line for a notice.
     */
    public function itemSummary(): string
    {
        $labels = collect($this->items ?? [])->map(fn (array $item): string => JoinerAsset::tryFrom((string) ($item['asset'] ?? ''))?->label() ?? 'Other')->unique()->values();

        return $labels->count() > 1 ? $labels->slice(0, -1)->implode(', ').' and '.$labels->last() : (string) $labels->first();
    }

    /**
     * "IT equipment, Accounts": the kinds of asset asked for, each once.
     *
     * @return list<string>
     */
    public function assetCategories(): array
    {
        return collect($this->items ?? [])
            ->map(fn (array $item): string => (JoinerAsset::tryFrom((string) ($item['asset'] ?? '')) ?? JoinerAsset::Other)->category())
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Every request of the organisation for the asset team; for the people who follow joinings, those of the joinings
     * they may see (the recruiter in their hierarchy, as CandidateJoiningResource lists them).
     *
     * @param  Builder<JoiningAssetRequest>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        if ($user->can(JoiningAssetService::PERMISSION)) {
            return;
        }

        if (! $user->can('joining.confirm')) {
            $query->whereRaw('1 = 0');

            return;
        }

        $visibleIds = app(HierarchyService::class)->visibleEmployeeIdsFor($user);

        if ($visibleIds !== null) {
            $query->whereHas('joining.candidateApplication', fn (Builder $application) => $application->whereIn('recruiter_id', $visibleIds));
        }
    }

    /**
     * @return BelongsTo<CandidateJoining, $this>
     */
    public function joining(): BelongsTo
    {
        return $this->belongsTo(CandidateJoining::class, 'candidate_joining_id');
    }

    /**
     * The joiner's separation that still stands, if they are leaving or have left (HireSeparationService).
     *
     * @return HasOne<HireSeparation, $this>
     */
    public function separation(): HasOne
    {
        return $this->hasOne(HireSeparation::class, 'candidate_joining_id', 'candidate_joining_id')->live()->latest('id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function answeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'answered_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function goAheadBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'go_ahead_by');
    }
}
