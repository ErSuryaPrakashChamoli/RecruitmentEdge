<?php

namespace App\Services\SalaryApprovals;

use App\Enums\AccessState;
use App\Enums\InterviewStatus;
use App\Enums\SalaryApprover;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\Interview;
use App\Models\Role;
use App\Models\SalaryApprovalLevel;
use App\Models\User;
use App\Services\Automation\RecipientResolver;
use App\Services\HierarchyService;
use App\Services\Notices\StaffAudience;
use App\Services\Tenancy\TenantContext;
use DomainException;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The levels a salary goes through before it may be offered (owner's request, 2026-12-21): who approves, and in which
 * order, as the client's administrator set them. Without a level, salaries need no approval. The levels are read once per
 * request or job; a change of one drops what was read.
 */
#[Scoped]
class SalaryApprovalLevels
{
    /** More would only mean that somebody added them by mistake. */
    public const int MOST = 10;

    /**
     * @var array<int, Collection<int, SalaryApprovalLevel>> by tenant
     */
    private array $read = [];

    public function __construct(
        private readonly HierarchyService $hierarchy,
        private readonly StaffAudience $audience,
        private readonly RecipientResolver $reachable,
    ) {}

    /**
     * In the order a salary goes through them.
     *
     * @return Collection<int, SalaryApprovalLevel>
     */
    public function all(): Collection
    {
        return $this->read[TenantContext::current()->requireId()] ??= SalaryApprovalLevel::query()->orderBy('position')->get()->toBase();
    }

    /**
     * Whether a salary has to be approved before it is offered.
     */
    public function areSet(): bool
    {
        return $this->all()->isNotEmpty();
    }

    public function forget(): void
    {
        $this->read = [];
    }

    /**
     * Who may approve at this level: working here now, and never the person who sent the salary, who could otherwise agree
     * to their own proposal.
     *
     * @return Collection<int, User>
     */
    public function approversOf(SalaryApprovalLevel $level, CandidateApplication $application, ?int $requesterId): Collection
    {
        $approvers = match ($level->approver) {
            SalaryApprover::People => $this->members()->whereKey($level->user_ids ?? [])->get()->toBase()->filter($this->audience->isHere(...)),
            SalaryApprover::Role => $this->members()->with('roles')->get()->toBase()
                ->filter(fn (User $user): bool => $user->roles->contains('key', $level->role_key) && $this->audience->isHere($user)),
            SalaryApprover::Manager => $this->managersAbove($application, $requesterId)->take(1),
            SalaryApprover::SecondManager => $this->managersAbove($application, $requesterId)->slice(1, 1),
            SalaryApprover::FinalRoundInterviewer => $this->finalRoundInterviewers($application),
        };

        return $approvers->reject(fn (User $user): bool => $user->id === $requesterId)->values();
    }

    /**
     * Whether this person is one of approversOf(), without reading everybody else.
     */
    public function isApproverOf(SalaryApprovalLevel $level, CandidateApplication $application, ?int $requesterId, User $user): bool
    {
        return $user->id !== $requesterId && match ($level->approver) {
            SalaryApprover::People => in_array($user->id, array_map(intval(...), $level->user_ids ?? []), true) && $this->audience->isHere($user),
            SalaryApprover::Role => $user->roles->contains('key', $level->role_key) && $this->audience->isHere($user),
            default => $this->approversOf($level, $application, $requesterId)->contains(fn (User $approver): bool => $approver->id === $user->id),
        };
    }

    /**
     * Whether this person is somebody a salary may come to, so that they find the page.
     */
    public function mayComeTo(User $user): bool
    {
        return $this->all()->contains(fn (SalaryApprovalLevel $level): bool => match ($level->approver) {
            SalaryApprover::People => in_array($user->id, array_map(intval(...), $level->user_ids ?? []), true),
            SalaryApprover::Role => $user->roles->contains('key', $level->role_key),
            SalaryApprover::Manager, SalaryApprover::SecondManager => $user->employee_id !== null && $this->hierarchy->teamSizeOf($user->employee_id) > 0,
            SalaryApprover::FinalRoundInterviewer => $user->employee_id !== null && Interview::query()->where('interviewer_id', $user->employee_id)->exists(),
        });
    }

    /**
     * Who approves there, in words: names, a role, or the manager of whoever recruits.
     */
    public function describe(SalaryApprovalLevel $level): string
    {
        return match ($level->approver) {
            SalaryApprover::People => User::query()->whereKey($level->user_ids ?? [])->orderBy('name')->pluck('name')->implode(' or ') ?: 'Nobody',
            SalaryApprover::Role => (Role::byKey((string) $level->role_key)?->name ?? 'A role that no longer exists').' (role)',
            SalaryApprover::Manager, SalaryApprover::SecondManager, SalaryApprover::FinalRoundInterviewer => $level->approver->label(),
        };
    }

    /**
     * Replaces the levels with these, in this order. A level named by its id is changed and keeps the requests waiting at
     * it; one that is not named any more is taken away, while requests already sent still go through it.
     *
     * @param  array<int, array<string, mixed>>  $levels  id, name, approver, user_ids, role_key
     *
     * @throws DomainException
     */
    public function save(array $levels, User $actor): void
    {
        if (! $actor->can('settings.manage')) {
            throw new DomainException('Only an administrator can say who approves salaries.');
        }

        if (count($levels) > self::MOST) {
            throw new DomainException('A salary can go through '.self::MOST.' levels at most.');
        }

        $levels = array_map($this->checked(...), array_values($levels));

        DB::transaction(function () use ($levels): void {
            $kept = SalaryApprovalLevel::query()->lockForUpdate()->get()->keyBy('id');

            foreach ($levels as $index => $level) {
                $attributes = [...$level['attributes'], 'position' => $index + 1];
                $existing = $kept->pull($level['id']);

                $existing !== null ? $existing->update($attributes) : SalaryApprovalLevel::query()->create($attributes);
            }

            $kept->each(fn (SalaryApprovalLevel $gone) => $gone->delete());
        });

        $this->forget();
    }

    /**
     * The people an administrator may choose.
     *
     * @return array<int, string>
     */
    public function peopleOptions(): array
    {
        return $this->members()->orderBy('name')->pluck('name', 'id')->all();
    }

    /**
     * @return array<string, string>
     */
    public function roleOptions(): array
    {
        return Role::query()->forCurrentTenant()->whereNotNull('key')->orderBy('name')->pluck('name', 'key')->all();
    }

    /**
     * @param  array<string, mixed>  $level
     * @return array{id: int, attributes: array<string, mixed>}
     */
    private function checked(array $level): array
    {
        $name = str((string) ($level['name'] ?? ''))->squish()->limit(80, '')->toString();
        $approver = $level['approver'] ?? null;
        $approver = $approver instanceof SalaryApprover ? $approver : SalaryApprover::tryFrom((string) $approver);

        if ($name === '' || $approver === null) {
            throw new DomainException('Give every level a name and say who approves there.');
        }

        $people = $approver === SalaryApprover::People ? array_values(array_unique(array_map(intval(...), (array) ($level['user_ids'] ?? [])))) : null;
        $role = $approver === SalaryApprover::Role ? (string) ($level['role_key'] ?? '') : null;

        if ($people !== null && ($people === [] || $this->members()->whereKey($people)->count() !== count($people))) {
            throw new DomainException("Choose who approves at \"{$name}\": people who work here and can sign in.");
        }

        if ($role !== null && Role::byKey($role) === null) {
            throw new DomainException("Choose the role that approves at \"{$name}\".");
        }

        return ['id' => (int) ($level['id'] ?? 0), 'attributes' => ['name' => $name, 'approver' => $approver, 'user_ids' => $people, 'role_key' => $role]];
    }

    /**
     * The managers above whoever recruits this candidate, nearest first, without the one who sent the salary: they would
     * otherwise leave the level without anybody.
     *
     * @return Collection<int, User>
     */
    private function managersAbove(CandidateApplication $application, ?int $requesterId): Collection
    {
        if ($application->recruiter_id === null) {
            return collect();
        }

        return $this->hierarchy->managementChainOf((int) $application->recruiter_id)
            ->toBase()
            ->filter(fn (Employee $manager): bool => $this->reachable->isReachable($manager) && $manager->user->id !== $requesterId)
            ->map(fn (Employee $manager): User => $manager->user)
            ->values();
    }

    /**
     * Whoever interviewed the candidate in the last round they had (owner, 2026-12-22): the Final round where there was one,
     * otherwise the highest round held, as nobody knows beforehand how many rounds there will be. A round was held once it
     * was completed or its feedback is in; cancelled and missed ones never count. Two interviews of that round give two
     * approvers, either of whom decides. Somebody without a login is passed over.
     *
     * @return Collection<int, User>
     */
    private function finalRoundInterviewers(CandidateApplication $application): Collection
    {
        $held = fn (): Builder => Interview::query()
            ->where('candidate_application_id', $application->id)
            ->whereNotIn('status', [InterviewStatus::Cancelled, InterviewStatus::NoShow])
            ->where(fn (Builder $done) => $done->where('status', InterviewStatus::Completed)->orWhereHas('feedback'));

        $lastRound = $held()->max('round_number');

        if ($lastRound === null) {
            return collect();
        }

        return $held()->where('round_number', $lastRound)->with('interviewer')->get()->toBase()
            ->map(fn (Interview $interview): ?Employee => $interview->interviewer)
            ->filter(fn (?Employee $interviewer): bool => $this->reachable->isReachable($interviewer))
            ->map(fn (Employee $interviewer): User => $interviewer->user)
            ->unique('id')
            ->values();
    }

    /**
     * @return Builder<User>
     */
    private function members(): Builder
    {
        return User::query()->membersOfCurrentTenant(fn (Builder $membership) => $membership->where('status', AccessState::Active->value));
    }
}
