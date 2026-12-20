<?php

namespace App\Services;

use App\Enums\Entitlement;
use App\Enums\RequisitionStatus;
use App\Events\RequisitionRecruitersChanged;
use App\Models\RecruitmentRequisition;
use App\Models\User;
use App\Services\Entitlements\EntitlementService;
use App\Services\Lifecycle\RowLock;
use App\Services\Openings\OpeningsSummary;
use App\Services\Openings\RequisitionOpenings;
use Closure;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * SaaS-3: the way a requisition comes into being (or back from the bin) — the two operations that
 * add an active requisition. Both need the person's permission AND the tenant's plan to allow one
 * more active requisition; neither stands in for the other. The limit is taken atomically
 * (EntitlementService::consume — two people can never both create the last allowed one).
 *
 * Status changes stay with RequisitionApprovalService: closed and cancelled are terminal, so a
 * status change never adds an active requisition.
 *
 * It is also the way a requisition's details are changed, because its openings limit how many people can be selected
 * (RequisitionOpenings): they never go below the places already taken, and raising them tells the recruiters.
 */
class RequisitionService
{
    public function __construct(
        private readonly EntitlementService $entitlements,
        private readonly RequisitionOpenings $openings,
    ) {}

    /**
     * @template T of RecruitmentRequisition
     *
     * @param  Closure(): T  $create  builds and saves the record (the Filament form's own creation)
     * @return T
     */
    public function create(User $actor, Closure $create): RecruitmentRequisition
    {
        if (! $actor->can('create', RecruitmentRequisition::class)) {
            throw new DomainException('Creating requisitions needs the requisitions.create permission.');
        }

        return $this->entitlements->consume(Entitlement::RequisitionsActiveMax, $create);
    }

    /**
     * @param  array<string, mixed>  $attributes
     *
     * @throws DomainException when the openings would no longer cover the candidates who already hold one
     */
    public function update(RecruitmentRequisition $requisition, User $actor, array $attributes): RecruitmentRequisition
    {
        if (! $actor->can('update', $requisition)) {
            throw new DomainException('You cannot change this requisition.');
        }

        return DB::transaction(function () use ($requisition, $actor, $attributes): RecruitmentRequisition {
            RowLock::fresh($requisition);
            $before = $this->openings->summary($requisition);
            $openings = (int) ($attributes['openings'] ?? $requisition->openings);

            if ($openings < $requisition->openings && $openings < $before->taken()) {
                throw new DomainException(self::tooFewOpenings($before));
            }

            $requisition->update($attributes);

            if ($openings > $before->openings && $before->free() === 0) {
                $this->openings->announceRaised($requisition, $actor->employee);
            }

            return $requisition;
        });
    }

    /**
     * Announces who was added to or taken off the requisition's recruiters, given who they were before.
     *
     * @param  array<int, int|string>  $previousIds  employee ids
     */
    public function recruitersChanged(RecruitmentRequisition $requisition, array $previousIds, ?User $actor): void
    {
        $current = $requisition->recruiters()->pluck('employees.id');
        $added = $current->diff($previousIds)->values()->all();
        $removed = collect($previousIds)->diff($current)->values()->all();

        if ($added !== [] || $removed !== []) {
            RequisitionRecruitersChanged::dispatch($requisition->id, $added, $removed, $actor?->id, now()->getTimestamp());
        }
    }

    public static function tooFewOpenings(OpeningsSummary $summary): string
    {
        return "{$summary->taken()} ".str('opening')->plural($summary->taken()).' '.($summary->taken() === 1 ? 'is' : 'are')." already taken ({$summary->text()}), so the number cannot go below {$summary->taken()}.";
    }

    public function restore(RecruitmentRequisition $requisition, User $actor): RecruitmentRequisition
    {
        if (! $actor->can('restore', $requisition)) {
            throw new DomainException('You cannot restore this requisition.');
        }

        // A closed or cancelled requisition is not active: restoring it takes nothing from the plan.
        if (in_array($requisition->status, [RequisitionStatus::Closed, RequisitionStatus::Cancelled], true)) {
            $requisition->restore();

            return $requisition;
        }

        return $this->entitlements->consume(Entitlement::RequisitionsActiveMax, function () use ($requisition): RecruitmentRequisition {
            $requisition->restore();

            return $requisition;
        });
    }
}
