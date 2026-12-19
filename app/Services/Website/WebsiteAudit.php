<?php

namespace App\Services\Website;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;

/**
 * Website changes on the audit trail: always the platform stream (no tenant), attributed to the person who acted — a
 * platform operator as actor kind `platform` (as every platform action), a website team member as `user`.
 */
final class WebsiteAudit
{
    /**
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     */
    public static function record(User $actor, Model $subject, string $action, ?array $oldValues, ?array $newValues, ?string $reason = null): void
    {
        $write = fn (): AuditLog => AuditLog::record($subject, $action, $oldValues, $newValues === null ? null : array_filter($newValues, fn (mixed $value): bool => $value !== null), $reason);

        TenantContext::current()->runWithoutTenant(fn (): AuditLog => WebsiteAccess::isOperator($actor)
            ? AuditLog::asPlatformOperator($actor, $write)
            : AuditLog::asActor('user', null, $write, $actor));
    }

    /**
     * Run $work as $actor for the generic audit rows models write themselves (User's Auditable trait).
     *
     * @template TResult
     *
     * @param  callable(): TResult  $work
     * @return TResult
     */
    public static function as(User $actor, callable $work): mixed
    {
        return WebsiteAccess::isOperator($actor) ? AuditLog::asPlatformOperator($actor, $work) : AuditLog::asActor('user', null, $work, $actor);
    }
}
