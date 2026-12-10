<?php

namespace App\Services\Platform;

use App\Enums\PlatformCapability;
use App\Enums\PlatformEventSeverity;
use App\Enums\SupportCaseStatus;
use App\Enums\SupportModule;
use App\Enums\SupportSeverity;
use App\Models\AuditLog;
use App\Models\SupportCase;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Tenancy\TenantContext;
use BackedEnum;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Programme Phase 3 (PB-015): support cases, worked in the platform panel by owners,
 * administrators, support and customer success (platform.support_cases.manage). The process the
 * programme sets: investigate with read-only diagnostics (the tenant's Health tab; a tenant-approved
 * support grant for anything more), reproduce on synthetic data, fix in development with a
 * regression test, record the fix version, verify, close.
 *
 * Rules:
 * - every change carries a note and is audited (support_case_*) — like every platform record about a
 *   tenant, in that tenant's stream, so its administrators see what support did and why (notes are
 *   written for the customer to read); a platform-wide case in the platform stream. A critical case
 *   is announced in the platform event feed;
 * - only a platform operator who may work cases can be assigned one;
 * - Resolved needs the resolution; Closed needs a verified fix, or the explicit reason it closes
 *   without one (a question answered, a duplicate);
 * - a case never asks for or stores a customer's password or one-time code.
 */
class SupportCaseService
{
    public function __construct(
        private readonly PlatformAuthorization $authorization,
        private readonly PlatformEvents $events,
    ) {}

    /**
     * @param  array{tenant_id?: ?int, title: string, module: string, severity: string, reporter?: ?string, description: string, reproduction_steps?: ?string}  $input
     */
    public function open(array $input, User $operator): SupportCase
    {
        $this->authorization->authorize($operator, PlatformCapability::SupportCasesManage);
        $title = trim((string) ($input['title'] ?? ''));
        $description = trim((string) ($input['description'] ?? ''));
        $module = SupportModule::tryFrom((string) ($input['module'] ?? ''));
        $severity = SupportSeverity::tryFrom((string) ($input['severity'] ?? ''));
        $tenant = filled($input['tenant_id'] ?? null) ? Tenant::query()->find((int) $input['tenant_id']) : null;

        if ($title === '' || $description === '' || $module === null || $severity === null) {
            throw new DomainException('A case needs a title, a description, the module and its severity.');
        }

        if (filled($input['tenant_id'] ?? null) && $tenant === null) {
            throw new DomainException('There is no such tenant.');
        }

        $case = $this->platform($operator, function () use ($tenant, $title, $module, $severity, $input, $description, $operator): SupportCase {
            $case = SupportCase::query()->create([
                'tenant_id' => $tenant?->getKey(),
                'title' => mb_substr($title, 0, 200),
                'module' => $module,
                'severity' => $severity,
                'status' => SupportCaseStatus::Open,
                'reporter' => self::text($input['reporter'] ?? null, 255),
                'description' => $description,
                'reproduction_steps' => self::text($input['reproduction_steps'] ?? null),
                'opened_by' => $operator->getKey(),
            ]);
            AuditLog::record($case, 'support_case_opened', null, ['case' => $case->reference(), 'tenant_id' => $tenant?->getKey(), 'module' => $module->value, 'severity' => $severity->value]);

            return $case;
        });

        if ($severity === SupportSeverity::Critical) {
            $this->events->record('support.case_critical', PlatformEventSeverity::Critical, "{$case->reference()}: {$case->title}", $tenant, ['case_id' => $case->getKey(), 'module' => $module->value], mailNow: true);
        }

        return $case;
    }

    /**
     * Records progress: any of status, severity, assignee, reproduction steps, diagnostics,
     * resolution and fix version, with a note saying what was done.
     *
     * @param  array{status?: ?string, severity?: ?string, assigned_to?: ?int, reproduction_steps?: ?string, diagnostics?: ?string, resolution?: ?string, fix_version?: ?string}  $changes
     */
    public function update(SupportCase $case, array $changes, string $note, User $operator): SupportCase
    {
        $this->authorization->authorize($operator, PlatformCapability::SupportCasesManage);
        $note = self::note($note);

        return $this->platform($operator, fn (): SupportCase => DB::transaction(function () use ($case, $changes, $note): SupportCase {
            $locked = SupportCase::query()->whereKey($case->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status === SupportCaseStatus::Closed) {
                throw new DomainException("{$locked->reference()} is closed: open a new case that refers to it.");
            }

            $before = $locked->only(['status', 'severity', 'assigned_to', 'fix_version']);
            $status = filled($changes['status'] ?? null) ? (SupportCaseStatus::tryFrom((string) $changes['status']) ?? throw new DomainException('Unknown status.')) : $locked->status;

            if ($status === SupportCaseStatus::Closed) {
                throw new DomainException('Close a case with "Close", which checks its verification.');
            }

            if (filled($changes['severity'] ?? null)) {
                $locked->severity = SupportSeverity::tryFrom((string) $changes['severity']) ?? throw new DomainException('Unknown severity.');
            }

            if (array_key_exists('assigned_to', $changes)) {
                $locked->assigned_to = $this->assignee($changes['assigned_to']);
            }

            foreach (['reproduction_steps', 'diagnostics', 'resolution'] as $field) {
                if (filled($changes[$field] ?? null)) {
                    $locked->{$field} = self::text($changes[$field]);
                }
            }

            if (filled($changes['fix_version'] ?? null)) {
                $locked->fix_version = self::text($changes['fix_version'], 60);
            }

            if ($status === SupportCaseStatus::Resolved && blank($locked->resolution)) {
                throw new DomainException('A resolved case needs its resolution: what was wrong and what fixed it.');
            }

            $locked->status = $status;
            $locked->resolved_at = $status === SupportCaseStatus::Resolved ? ($locked->resolved_at ?? now()) : null;
            $locked->save();

            AuditLog::record($locked, 'support_case_updated', array_map(fn ($value) => $value instanceof BackedEnum ? $value->value : $value, $before), ['status' => $locked->status->value, 'severity' => $locked->severity->value, 'assigned_to' => $locked->assigned_to, 'fix_version' => $locked->fix_version], $note);

            return $locked;
        }));
    }

    /**
     * The fix was checked where the customer saw the problem (or reproduced on staging): verified.
     */
    public function verify(SupportCase $case, string $note, User $operator): SupportCase
    {
        $this->authorization->authorize($operator, PlatformCapability::SupportCasesManage);
        $note = self::note($note);

        return $this->platform($operator, fn (): SupportCase => DB::transaction(function () use ($case, $note, $operator): SupportCase {
            $locked = SupportCase::query()->whereKey($case->getKey())->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [SupportCaseStatus::AwaitingVerification, SupportCaseStatus::Resolved], true)) {
                throw new DomainException("{$locked->reference()} is {$locked->status->label()}: only a fix awaiting verification or resolved can be verified.");
            }

            if (blank($locked->resolution)) {
                throw new DomainException('Record the resolution before verifying it.');
            }

            $locked->forceFill(['verified_at' => now(), 'verified_by' => $operator->getKey(), 'status' => SupportCaseStatus::Resolved, 'resolved_at' => $locked->resolved_at ?? now()])->save();
            AuditLog::record($locked, 'support_case_verified', null, ['fix_version' => $locked->fix_version], $note);

            return $locked;
        }));
    }

    /**
     * Closes a case: its fix verified, or — without a fix to verify — the reason it closes anyway.
     */
    public function close(SupportCase $case, string $note, User $operator, bool $withoutFix = false): SupportCase
    {
        $this->authorization->authorize($operator, PlatformCapability::SupportCasesManage);
        $note = self::note($note);

        return $this->platform($operator, fn (): SupportCase => DB::transaction(function () use ($case, $note, $withoutFix): SupportCase {
            $locked = SupportCase::query()->whereKey($case->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status === SupportCaseStatus::Closed) {
                return $locked;
            }

            if (! $withoutFix && $locked->verified_at === null) {
                throw new DomainException('Verify the fix before closing, or close it as needing no fix (with the reason).');
            }

            $locked->forceFill(['status' => SupportCaseStatus::Closed, 'closed_at' => now()])->save();
            AuditLog::record($locked, 'support_case_closed', null, ['without_fix' => $withoutFix, 'fix_version' => $locked->fix_version], $note);

            return $locked;
        }));
    }

    private function assignee(mixed $userId): ?int
    {
        if (blank($userId)) {
            return null;
        }

        $user = User::query()->find((int) $userId);

        if ($user === null || ! $this->authorization->can($user, PlatformCapability::SupportCasesManage)) {
            throw new DomainException('A case is assigned only to a platform operator who works support cases.');
        }

        return (int) $user->getKey();
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function platform(User $operator, callable $work): mixed
    {
        return AuditLog::asPlatformOperator($operator, fn () => TenantContext::current()->runWithoutTenant($work));
    }

    private static function note(string $note): string
    {
        $note = trim($note);

        if ($note === '') {
            throw new DomainException('Say what was done: a note is required.');
        }

        return mb_substr($note, 0, 255);
    }

    private static function text(mixed $text, int $max = 20000): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : mb_substr($text, 0, $max);
    }
}
