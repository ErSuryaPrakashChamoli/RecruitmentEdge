<?php

namespace App\Services;

use App\Enums\AssetRequestStatus;
use App\Enums\JoinerAsset;
use App\Enums\JoiningStatus;
use App\Events\JoiningAssetsChanged;
use App\Models\CandidateApplication;
use App\Models\CandidateJoining;
use App\Models\JoiningAssetRequest;
use App\Models\User;
use App\Services\Lifecycle\RowLock;
use App\Services\Metrics\MetricPeriod;
use Closure;
use DateTimeInterface;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The assets a new joiner needs on the first day (owner's request, 2026-12-22), the only writer of
 * joining_asset_requests:
 *
 * - raise() / change(): the recruiter (joining.confirm, the joining in their team) asks the asset team once the offer is
 *   accepted, while the person is still to join. A change after the assets were ready asks for them again.
 * - markReady() / markNotReady(): the asset team (assets.prepare) says the assets are ready, with what they gave and the
 *   official email they set up, or not yet, with why and by when; updateHandover() puts what was given right later.
 *   They change nothing else.
 * - ensureReadyForJoining(): Mark Joined waits for "ready" (owner, 2026-12-23), unless letJoinWithout() recorded a
 *   reason given by someone holding pipeline.override. Without a request nobody is marked as joined at all (owner,
 *   2026-12-28; JoiningSteps::beforeJoining()), except one HumIQ reports as joined.
 * - revokeFor(): a no-show, dropout or cancelled joining revokes the request, inside CandidateJoiningService's own
 *   transaction, and the asset team is told to stop or take the assets back.
 *
 * Every change is told by JoiningAssetsChanged after commit (AssetNotices says to whom). Locks: the application first,
 * then the joining or the request.
 */
class JoiningAssetService
{
    public const string PERMISSION = 'assets.prepare';

    private const int MOST_ITEMS = 20;

    /**
     * @param  list<array{asset?: mixed, details?: mixed}>  $items
     */
    public function raise(CandidateJoining $joining, User $actor, array $items, ?string $notes = null): JoiningAssetRequest
    {
        $this->assertMayAsk($joining, $actor);
        $items = self::cleanItems($items);

        try {
            return DB::transaction(function () use ($joining, $actor, $items, $notes): JoiningAssetRequest {
                RowLock::key(CandidateApplication::class, (int) $joining->candidate_application_id);
                RowLock::fresh($joining);

                if (! $joining->isToCome()) {
                    throw new DomainException("This joining is {$joining->status->label()}; assets are asked for only while the person is still to join.");
                }

                if (JoiningAssetRequest::query()->where('candidate_joining_id', $joining->id)->exists()) {
                    throw new DomainException('The asset team was already asked for this person. Change that request instead.');
                }

                $request = JoiningAssetRequest::query()->create([
                    'candidate_joining_id' => $joining->id,
                    'status' => AssetRequestStatus::Requested,
                    'items' => $items,
                    'notes' => self::text($notes, 1000),
                    'requested_by' => $actor->id,
                    'requested_at' => now(),
                ]);

                JoiningAssetsChanged::dispatch((int) $request->id, JoiningAssetsChanged::RAISED, (int) $actor->id);

                return $request;
            });
        } catch (UniqueConstraintViolationException) {
            throw new DomainException('The asset team was already asked for this person. Change that request instead.');
        }
    }

    /**
     * A new list or new notes. Once the assets were ready, the asset team is asked again and what they gave is cleared.
     *
     * @param  list<array{asset?: mixed, details?: mixed}>  $items
     */
    public function change(JoiningAssetRequest $request, User $actor, array $items, ?string $notes = null): JoiningAssetRequest
    {
        $joining = $request->joining;
        $this->assertMayAsk($joining, $actor);
        $items = self::cleanItems($items);

        return $this->locked($request, function (JoiningAssetRequest $request) use ($actor, $items, $notes): JoiningAssetRequest {
            if ($request->status === AssetRequestStatus::Revoked || ! $request->joining->isToCome()) {
                throw new DomainException('This request is closed: the person is not joining any more, or has joined.');
            }

            $askedAgain = $request->status === AssetRequestStatus::Ready;

            $request->fill([
                'items' => $items,
                'notes' => self::text($notes, 1000),
                ...($askedAgain ? ['status' => AssetRequestStatus::Requested, 'answered_by' => null, 'answered_at' => null, 'answer_note' => null] : []),
            ])->save();

            JoiningAssetsChanged::dispatch((int) $request->id, JoiningAssetsChanged::CHANGED, (int) $actor->id);

            return $request;
        });
    }

    /**
     * @param  array<int|string, mixed>  $allocated  what was given for each item, by its position in the list
     */
    public function markReady(JoiningAssetRequest $request, User $actor, array $allocated = [], ?string $note = null, ?string $officialEmail = null): JoiningAssetRequest
    {
        $this->assertMayAnswer($request, $actor);
        $officialEmail = self::officialEmail($officialEmail);

        return $this->locked($request, function (JoiningAssetRequest $request) use ($actor, $allocated, $note, $officialEmail): JoiningAssetRequest {
            $this->assertOpenForAnswer($request);

            $request->fill([
                'status' => AssetRequestStatus::Ready,
                'items' => self::withAllocation($request, $allocated),
                'answered_by' => $actor->id,
                'answered_at' => now(),
                'answer_note' => self::text($note, 1000),
                'official_email' => $officialEmail,
                'not_ready_reason' => null,
                'ready_expected_on' => null,
            ])->save();

            JoiningAssetsChanged::dispatch((int) $request->id, JoiningAssetsChanged::READY, (int) $actor->id);

            return $request;
        });
    }

    /**
     * What was given and the official email, put right or added once the assets are ready (a serial number noted later,
     * an account set up after the first day). Nobody is told: it is the asset team's own record of what the person holds.
     *
     * @param  array<int|string, mixed>  $allocated  what was given for each item, by its position in the list
     */
    public function updateHandover(JoiningAssetRequest $request, User $actor, array $allocated, ?string $officialEmail): JoiningAssetRequest
    {
        $this->assertMayAnswer($request, $actor);
        $officialEmail = self::officialEmail($officialEmail);

        return $this->locked($request, function (JoiningAssetRequest $request) use ($allocated, $officialEmail): JoiningAssetRequest {
            if ($request->status !== AssetRequestStatus::Ready) {
                throw new DomainException('Only assets marked ready can be updated: use "Assets ready" first.');
            }

            $request->fill(['items' => self::withAllocation($request, $allocated), 'official_email' => $officialEmail])->save();

            return $request;
        });
    }

    public function markNotReady(JoiningAssetRequest $request, User $actor, string $reason, mixed $readyBy): JoiningAssetRequest
    {
        $this->assertMayAnswer($request, $actor);
        $reason = self::text($reason, 500) ?? throw new DomainException('Say why the assets are not ready.');
        $readyBy = self::date($readyBy) ?? throw new DomainException('Give the date by which the assets will be ready.');

        if ($readyBy->toDateString() < MetricPeriod::now()->toDateString()) {
            throw new DomainException('The date the assets will be ready cannot be in the past.');
        }

        return $this->locked($request, function (JoiningAssetRequest $request) use ($actor, $reason, $readyBy): JoiningAssetRequest {
            $this->assertOpenForAnswer($request);

            $request->fill([
                'status' => AssetRequestStatus::NotReady,
                'answered_by' => $actor->id,
                'answered_at' => now(),
                'not_ready_reason' => $reason,
                'ready_expected_on' => $readyBy->toDateString(),
            ])->save();

            JoiningAssetsChanged::dispatch((int) $request->id, JoiningAssetsChanged::NOT_READY, (int) $actor->id);

            return $request;
        });
    }

    /**
     * Lets the person join before the assets are ready: someone who may let a candidate go ahead (pipeline.override),
     * with a reason kept on the request and told to the asset team.
     */
    public function letJoinWithout(JoiningAssetRequest $request, User $actor, string $reason): JoiningAssetRequest
    {
        if (! self::mayLetJoinWithout($actor, $request->joining)) {
            throw new DomainException('Letting someone join before the assets are ready needs the "Let a candidate go ahead" permission, for a joining in your team.');
        }

        $reason = self::text($reason, 500) ?? throw new DomainException('Say why the person should join before the assets are ready.');

        return $this->locked($request, function (JoiningAssetRequest $request) use ($actor, $reason): JoiningAssetRequest {
            if (! $request->holdsJoining()) {
                return $request;
            }

            $request->fill(['go_ahead_by' => $actor->id, 'go_ahead_at' => now(), 'go_ahead_reason' => $reason])->save();

            JoiningAssetsChanged::dispatch((int) $request->id, JoiningAssetsChanged::GO_AHEAD, (int) $actor->id);

            return $request;
        });
    }

    /**
     * Mark Joined is refused while the assets asked for are not ready and nobody let the person join without them.
     * $goAheadBy with $goAheadReason lets the person join now, recorded as letJoinWithout() records it. Runs inside
     * CandidateJoiningService's transaction, after the requisition, the application and the joining are locked.
     */
    public function ensureReadyForJoining(CandidateJoining $joining, ?User $goAheadBy = null, ?string $goAheadReason = null): void
    {
        $request = JoiningAssetRequest::query()->where('candidate_joining_id', $joining->id)->first();

        if ($request === null) {
            return;
        }

        RowLock::fresh($request);

        if (! $request->holdsJoining()) {
            return;
        }

        $reason = self::text($goAheadReason, 500);

        if ($goAheadBy === null || $reason === null) {
            throw new DomainException(self::holdReason($request).' Someone with the "Let a candidate go ahead" permission can let the person join first, with a reason.');
        }

        if (! self::mayLetJoinWithout($goAheadBy, $joining)) {
            throw new DomainException('Letting someone join before the assets are ready needs the "Let a candidate go ahead" permission, for a joining in your team.');
        }

        $request->fill(['go_ahead_by' => $goAheadBy->id, 'go_ahead_at' => now(), 'go_ahead_reason' => $reason])->save();

        JoiningAssetsChanged::dispatch((int) $request->id, JoiningAssetsChanged::GO_AHEAD, (int) $goAheadBy->id);
    }

    /**
     * The joining will not happen (no-show, dropout, cancelled): the request is revoked and the asset team told. Runs
     * inside CandidateJoiningService's transaction.
     */
    public function revokeFor(CandidateJoining $joining, string $why): void
    {
        $request = JoiningAssetRequest::query()->where('candidate_joining_id', $joining->id)->first();

        if ($request === null || $request->status === AssetRequestStatus::Revoked) {
            return;
        }

        RowLock::fresh($request);

        $request->fill(['status' => AssetRequestStatus::Revoked, 'revoked_at' => now(), 'revoked_reason' => self::text($why, 500)])->save();

        JoiningAssetsChanged::dispatch((int) $request->id, JoiningAssetsChanged::REVOKED, auth()->id());
    }

    /**
     * The joining date moved: the asset team hears of it while the assets are still to be given.
     */
    public function joiningDateMoved(CandidateJoining $joining): void
    {
        try {
            $requestId = JoiningAssetRequest::query()->where('candidate_joining_id', $joining->id)
                ->where('status', '!=', AssetRequestStatus::Revoked->value)->value('id');

            if ($requestId !== null && $joining->isToCome()) {
                JoiningAssetsChanged::dispatch((int) $requestId, JoiningAssetsChanged::DATE_MOVED, auth()->id());
            }
        } catch (Throwable $e) {
            // Telling the asset team never stops a joining date from being saved.
            report($e);
        }
    }

    /**
     * What holds the joining, in a sentence for the screen and for the refusal; null when nothing does.
     */
    public static function holdReason(?JoiningAssetRequest $request): ?string
    {
        if ($request === null || ! $request->holdsJoining()) {
            return null;
        }

        return match ($request->status) {
            AssetRequestStatus::NotReady => 'The asset team says the assets are not ready yet'
                .($request->not_ready_reason !== null ? ": {$request->not_ready_reason}" : '')
                .($request->ready_expected_on !== null ? " (expected by {$request->ready_expected_on->format('d M Y')})." : '.'),
            default => 'The asset team has not said the assets are ready yet.',
        };
    }

    public static function mayLetJoinWithout(User $user, CandidateJoining $joining): bool
    {
        return $user->employee !== null && $user->can('pipeline.override') && $user->can('update', $joining);
    }

    private function assertMayAsk(CandidateJoining $joining, User $actor): void
    {
        if (! $actor->can('update', $joining)) {
            throw new DomainException('Asking the asset team needs the "Confirm joining" permission, for a joining in your team.');
        }
    }

    private function assertMayAnswer(JoiningAssetRequest $request, User $actor): void
    {
        if (! $actor->can('prepare', $request)) {
            throw new DomainException('Only the asset team can say whether the assets are ready.');
        }
    }

    private function assertOpenForAnswer(JoiningAssetRequest $request): void
    {
        $status = $request->joining->status;

        if ($request->status === AssetRequestStatus::Revoked || ! in_array($status, [JoiningStatus::Expected, JoiningStatus::Confirmed, JoiningStatus::Joined], true)) {
            throw new DomainException('This person is not joining any more; nothing needs to be ready.');
        }

        if ($request->status === AssetRequestStatus::Ready) {
            throw new DomainException('The assets are already marked ready.');
        }
    }

    /**
     * @param  Closure(JoiningAssetRequest): JoiningAssetRequest  $change
     */
    private function locked(JoiningAssetRequest $request, Closure $change): JoiningAssetRequest
    {
        return DB::transaction(function () use ($request, $change): JoiningAssetRequest {
            $joining = $request->joining;
            RowLock::key(CandidateApplication::class, (int) $joining->candidate_application_id);
            RowLock::fresh($joining);
            RowLock::fresh($request);
            $request->setRelation('joining', $joining);

            return $change($request);
        });
    }

    /**
     * @param  list<array{asset?: mixed, details?: mixed}>  $items
     * @return list<array{asset: string, details: string|null}>
     */
    private static function cleanItems(array $items): array
    {
        $clean = collect($items)
            ->filter(fn (mixed $item): bool => is_array($item) && filled($item['asset'] ?? null))
            ->map(function (array $item): array {
                $asset = JoinerAsset::tryFrom((string) $item['asset']) ?? throw new DomainException('Choose each asset from the list.');
                $details = self::text($item['details'] ?? null, 200);

                if ($asset === JoinerAsset::Other && $details === null) {
                    throw new DomainException('Say what the "Other" asset is.');
                }

                return ['asset' => $asset->value, 'details' => $details];
            })
            ->values();

        if ($clean->isEmpty()) {
            throw new DomainException('Choose at least one asset.');
        }

        if ($clean->count() > self::MOST_ITEMS) {
            throw new DomainException('Ask for at most '.self::MOST_ITEMS.' assets at a time.');
        }

        return $clean->all();
    }

    /**
     * The request's items with what was given beside each, in their order.
     *
     * @param  array<int|string, mixed>  $allocated  what was given for each item, by its position in the list
     * @return list<array<string, mixed>>
     */
    private static function withAllocation(JoiningAssetRequest $request, array $allocated): array
    {
        return collect($request->items ?? [])
            ->values()
            ->map(fn (array $item, int $index): array => [...$item, 'allocated' => self::text($allocated[$index] ?? null, 200)])
            ->all();
    }

    private static function officialEmail(?string $email): ?string
    {
        $email = self::text($email, 255);

        if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new DomainException('The official email is not a valid email address.');
        }

        return $email !== null ? mb_strtolower($email) : null;
    }

    private static function text(mixed $value, int $length): ?string
    {
        $text = is_scalar($value) ? trim((string) $value) : '';

        return $text !== '' ? mb_substr($text, 0, $length) : null;
    }

    private static function date(mixed $value): ?Carbon
    {
        try {
            return match (true) {
                $value instanceof DateTimeInterface => Carbon::instance($value)->startOfDay(),
                is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1 => Carbon::createFromFormat('!Y-m-d', substr($value, 0, 10)),
                default => null,
            };
        } catch (Throwable) {
            return null;
        }
    }
}
