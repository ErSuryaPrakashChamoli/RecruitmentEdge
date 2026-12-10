# Programme Phase 3 — Support, Testing and Release Engineering

**For:** engineering, support, and whoever operates deployments.
**Branch:** `feature/saas-control-plane`. **Date:** 2026-10-10.

## 1. Environment architecture

| | Development | Testing / QA | Staging / UAT | Production |
|---|---|---|---|---|
| Purpose | Engineers' machines | Synthetic data, resettable | Release candidate verification, customer-issue reproduction on synthetic data | Customers |
| `APP_ENV` | `local` | `staging` | `staging` | `production` |
| Template | `.env.example` | `docker/env/qa.env.example` | `docker/env/staging.env.example` | `docker/env/production.env.example` |
| Database | Local MySQL or SQLite | Its own MySQL database | Its own MySQL database | Production MySQL (DBA-owned) |
| Credentials and `APP_KEY` | Local | Own | Own (never production's) | Production secret store |
| Files | Local disk | Own disk or bucket | Own disk or bucket | Production storage |
| Cache, queue | Database | Own | Own | Production |
| Email, SMS, WhatsApp | Outbound guard on: allow-list or log | Guard on; redirect to the QA inbox | Guard on (**preflight blocks it off**) | Guard off (**preflight blocks it on**) |
| Payments | Fake adapter | None (fake refused) | Provider **sandbox** only, when one exists | Live provider, when one exists |
| AI, calendar, Zoom | Off or developer keys | Off or sandbox | Separate keys with spend limits | Production keys |
| Preflight rules | Warnings only | Staging (security checks block) | Staging | Production (blockers stop the container) |

**Separation is enforced in code** by:
- `ops:preflight`, with production and staging rules;
- the outbound guard (`OUTBOUND_*`, PB-016);
- the fake payment adapter being refused outside local and testing;
- the cached-config guard in `phpunit.xml`.

**It is procedural** for the rest:
- separate hosts and databases;
- never copying production secrets;
- network egress rules (INF-02).

Staging must **never** point at a production database or live payment keys. No code can tell that a database "is production", so the DBA owns this, through separate accounts and network rules (`dba-and-infrastructure-action-register.md`).

## 2. Synthetic test data

| Need | What exists | Status |
|---|---|---|
| Automated test fixtures | Each test builds an `acme` tenant. Worlds: `IdentityWorld` (two tenants, persons A–E), `TenantWorld`, `PlatformWorld` (every platform role), `BillingWorld` (plans, prices, paying, trialing and other tenants), `CommercialWorld`, `ApiWorld`; `lifecycleFixture()`; 77 factories | **Implemented** |
| Representative users per role | Platform roles (`PlatformWorld`). Tenant roles: CHRO, VP HR, manager, recruiter, interviewer, employee (`RolePermissionSeeder` plus factories) | Implemented in tests |
| A demo or QA tenant for people (sales demos, UAT) | **`DemoTenantSeeder`** (`php artisan db:seed --class=DemoTenantSeeder`, with `DEMO_PASSWORD` set): tenant `demo` on Enterprise; owner, recruitment manager, two recruiters, an interviewer and a read-only employee, all at the reserved `demo.invalid` domain; 3 open requisitions and 7 candidates from Sourced to Shortlisted. Built through the services without Faker, idempotent, refused in production | **Implemented** |
| No real customer data in QA | Policy, plus the outbound guard | Procedural |

## 3. Automated testing

**Suite:**
- about 2,950 Pest tests on SQLite, also runnable on MySQL 8.4;
- a separate MySQL concurrency suite (`phpunit.concurrency.xml`, about 80 race tests).

**Covered:**
- startup and health;
- migrations (the Client #1 legacy upgrade path included);
- tenant isolation (architecture tests and `tenancy:verify`);
- authorisation;
- recruitment workflows;
- entitlements;
- subscription and billing lifecycles;
- concurrency;
- jobs and queues;
- webhook processing;
- audit;
- export and deletion.

**Results** are recorded per change in `progress.md`.

**CI:**
- `chore/ci-workflow` (`add9379`) holds `.github/workflows/tests.yml` with Pint, SQLite, MySQL 8.4 and concurrency jobs;
- it has **never run**, because pushing needs the owner's approval (OD-15).

**Recommended additions when CI is enabled** (PB-033):
- `composer audit`;
- `npm audit --omit=dev`.

**The founder's laptop cannot run the full suite safely:**
- it has 15 GB of RAM, shared with the editor;
- two parallel processes at most, inside a memory-capped scope;
- one run at a time (an OOM reboot happened on 2026-10-10).

CI is the durable regression runner.

## 4. Support workflow (implemented, PB-015)

**Platform → Support → Support cases.** It is worked by support, customer success, administrators and owners.

| Step | How |
|---|---|
| 1. Record the issue | *Open a case*: tenant, module, severity (S1–S4), reporter, description, steps to reproduce. **Never ask for a password or a one-time code.** S1 raises a critical platform event (mailed) |
| 2. Investigate with read-only diagnostics | Tenant → *Health* tab: lifecycle, subscription, limits, failed jobs, events. Write findings in *Diagnostics*. Need to see inside the tenant? *Request support access*: the tenant approves scopes and duration, every use is audited, and nobody signs in as the customer |
| 3. Reproduce | On staging or QA with synthetic data. Record the steps |
| 4. Fix | In development, with a regression test (see §5) |
| 5. Release | Through the pipeline (§6). Record *Fixed in version* |
| 6. Verify | *Verify fix*: with the customer or on staging |
| 7. Close | *Close*, after verification, or *without a fix* with the reason (answered, duplicate) |

**Audit:**
- every step is attributed and audited;
- notes are visible to the customer's administrators in their audit log, so write them for the customer to read;
- open, critical and unassigned counts are on the platform dashboard.

## 5. Customer issue handling (the programme's process)

1. Investigate production through the Health tab and the case. Use a tenant-approved support grant only when needed.
2. Reproduce on staging with synthetic data. **Do not clone a customer's production database into staging.**
3. Only when unavoidable, use sanitised diagnostics. Never copy production secrets.
4. Fix on a branch, with a test that fails before the fix.
5. Run the narrow tests, then the full suite (CI).
6. Deploy the release candidate to staging and verify it there.
7. Get the release owner's approval (`docs/production-release-checklist.md`).
8. Deploy through the pipeline. Record the deployment.
9. Verify with the customer. Close the case with the fix version.

## 6. Release engineering

| Element | Status |
|---|---|
| Automated quality checks | Pint, Pest (SQLite, MySQL), concurrency. CI defined, not enabled (OD-15) |
| Repeatable deployments | Docker image (digest-pinned PHP 8.5, `--no-dev`) and compose stack: one-shot `migrate` (`ops:migrate`, locked), app, 4 workers, scheduler. **Never built here** (no Docker on this machine, INF-07) |
| Staging promotion and production approval | `docs/production-release-checklist.md`, `docs/production-release-gate-0.md` |
| Migration safeguards | `ops:migrate` named lock. Migrations are additive in this programme. **Rollback is a backup restore, never `migrate:rollback`** (the tenancy migrations' `down()` are no-ops). Rehearse each release's migrations on a production copy (Client #1 Stage B procedure) |
| Backups and their verification | **Missing.** No backup tooling exists. Procedures: `docs/runbooks/backup-restore.md`, `backup-restore-verification.md` (INF-05) |
| Rollback | Previous image tag (`APP_IMAGE_TAG`), plus a database and storage restore when a migration ran (`docs/runbooks/failed-deployment.md`, `failed-migration.md`) |
| Deployment records and post-deploy verification | Checklist §Release / §Post-release: `/health/ready`, `ops:preflight`, `ops:verify-integrity`, `queue:health-check` |
| Deploy pipeline (CD) | **Blocked**: no hosting target, server or registry has been chosen (OD-21). Building one now would assume a provider the programme says not to assume |

**Recommended CD**, once OD-21 is decided:
1. On a tag: CI green.
2. Build and push the image to the registry.
3. Deploy to staging.
4. Smoke test: health, preflight, a synthetic tenant journey.
5. Manual approval.
6. Production: backup, then `migrate`, then rolling app and worker restart, then verification.
7. Record the image digest and the operator.

## 7. Exit criteria

| Criterion | Status |
|---|---|
| The team can investigate issues without routinely entering customer accounts | **Met**: Health tab, support cases, tenant-approved grants, no sign-in-as |
| Reproduce defects safely | **Met**: outbound guard, environment templates, synthetic test worlds, the demo/QA tenant seeder |
| Release verified fixes through a controlled process | **Partial**: CI defined but needs the push approval (OD-15); CD and backups are blocked on infrastructure decisions (OD-21, INF-05) |
