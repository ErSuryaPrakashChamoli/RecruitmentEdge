<?php

namespace App\Services\Tenancy;

/**
 * SaaS-1: the scheduled tasks that work on tenant data, and how each runs per tenant. Only tasks
 * listed here can be run through tenants:dispatch / tenants:run (an allow-list, not a way to run
 * arbitrary commands). Classification of all 20 scheduled tasks: docs/saas-1-tenant-foundation.md.
 *
 * QUEUED: the scheduler's dispatcher queues one RunTenantScheduledTask job per tenant on the named
 * queue (consumed by the docker-compose workers); each job restores its tenant and runs the task
 * there, observable on its own (queue.job_processed, failed_jobs, all carrying tenant_id).
 *
 * BACKGROUND: tasks measured to outlast a queued job's ceiling (retry_after, 330 s —
 * intelligence:refresh took 414 s cold at 520 open requisitions, Phase 8.7) run in a separate
 * background process (tenants:run --all), one tenant at a time, each isolated and logged with
 * its tenant — never inside the scheduler process.
 */
final class TenantTasks
{
    /**
     * @var array<string, string> task => queue
     */
    public const QUEUED = [
        'incentives:release-matured' => 'intelligence',
        'notifications:dispatch-alerts' => 'notifications',
        // SaaS-7 (S7-08): off `default` (which every worker takes last and should stay empty).
        'offers:expire-lapsed' => 'automation',
        'interview-slots:expire' => 'automation',
        'jobs:sync-distributions' => 'integrations',
        'communications:send-reminders' => 'communications',
        'joinings:remind-details' => 'notifications',
        'recruitment:automation:dispatch' => 'automation',
        'recruitment:automation:process' => 'automation',
        'recruitment:automation:cleanup' => 'automation',
        'ai:expire-pending-actions' => 'intelligence',
        // SaaS-7 (S7-08): hourly housekeeping waits behind password resets and codes (`security`).
        'identity:enforce-separations' => 'notifications',
        // SaaS-2: invitation expiry (audited per invitation).
        'invitations:expire' => 'notifications',
        'reliability:sweep' => 'communications',
        // SaaS-6: due webhook retries, stalled inbound events, integration record retention.
        'integrations:sweep' => 'integrations',
    ];

    /**
     * @var list<string>
     */
    /**
     * SaaS-7 (S7-08): queues consumed by the background worker (--timeout=300); every other worker
     * stops a job at 120 s.
     *
     * @var list<string>
     */
    public const LONG_QUEUES = ['documents', 'intelligence', 'integrations', 'exports'];

    /**
     * A queued task's timeout: below its worker's --timeout, so the worker — not the database
     * queue's retry_after — ends a task that runs too long.
     */
    public static function timeoutFor(string $queue): int
    {
        return in_array($queue, self::LONG_QUEUES, true) ? 290 : 110;
    }

    public const BACKGROUND = [
        'performance:snapshot',
        'intelligence:refresh',
        'outcomes:evaluate',
    ];

    /**
     * Operator commands on tenant data (never scheduled): run them in a tenant with
     * `tenants:run <task> --tenant=<slug> [--with=option[=value] …]`.
     *
     * @var list<string>
     */
    public const OPERATOR = [
        'ai:redact-history',
        'ai:reindex-knowledge',
        // SaaS-5 (S1-06): once per tenant after deploying SaaS-5.
        'files:privatize-employee-photos',
        'governance:audit',
        'identity:audit',
        'identity:reconcile-access',
        // 2026-12-28: once per tenant after deploying it.
        'joinings:align',
        'humiq:send-missing-documents',
        'humiq:send-signed-letters',
        'lifecycle:audit',
        'outcomes:backfill',
        'recruitment:assign-default-pipelines',
    ];

    /**
     * Platform tasks: framework housekeeping with no tenant meaning; they run with no tenant.
     * queue:health-check runs a platform pass and then a light per-tenant pass itself.
     *
     * @var list<string>
     */
    public const PLATFORM = [
        'queue:prune-failed',
        'cache:prune-expired',
        'auth:clear-resets',
        'queue:prune-batches',
        'queue:health-check',
        // SaaS-3: records ended trials and reports unfinished provisioning (reads tenants only).
        'tenants:lifecycle-sweep',
        // SaaS-4: billing's clock and reconciliation visit each open tenant themselves, one at a time,
        // inside that tenant; the prune touches provider event rows only.
        'billing:sweep',
        'billing:reconcile',
        'billing:prune-events',
        // SaaS-5: support grant expiry, due purges (each a platform job keyed by its request),
        // compliance export expiry — platform records; a purge works inside its own tenant id.
        'platform:sweep',
    ];

    public static function isTenantTask(string $task): bool
    {
        return isset(self::QUEUED[$task]) || in_array($task, self::BACKGROUND, true) || in_array($task, self::OPERATOR, true);
    }
}
