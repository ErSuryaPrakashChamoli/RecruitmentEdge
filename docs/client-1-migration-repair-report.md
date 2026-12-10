# Client #1 Migration Repair Report

**Date:** 2026-10-08 · **Stage A validation:** 2026-10-09 (§21) · **For:** release owner, database administrator / infrastructure, engineering
**Scope:** repair and prove the Client #1 old-release → current-release migration path. Production was not accessed, queried or changed. Nothing was pushed or deployed.

**Final status: STAGE A VALIDATED** — on synthetic data only; **not** ready for production migration (§19). **Stage B: PREPARED, NOT RUN** (§22)

---

## 1. Current HEAD

| | |
|---|---|
| Branch | `production` |
| Commit | `06dc292` ("table missign") + the uncommitted repair in §8 |
| Code that failed in production | `3e2f2fb` (`main`): its `grant_phase_four_permissions.php:28` is the frame in the production stack |
| Earlier attempt on this branch | `67b91ff` / `06dc292` (`Role::query()->firstOrCreate()`); superseded by §7 |
| Client #1 old release | `9cba8e3` line (also hotfix `599f0c5`): 75 migrations, last `2026_09_14_124342_create_interviewers_table` (`docs/production-bring-up-stage-2b-production-facts.md` §C6) |
| Current release | 179 migrations, last `2026_10_05_160000_add_saas_7_tenant_time_indexes` |

## 2. Failed migration

`2026_09_25_135221_grant_phase_four_permissions` (migration 82 of 179).

```
SQLSTATE[42S22]: Column not found: 1054 Unknown column 'tenant_id' in 'where clause'
select * from `roles` where (`tenant_id` is null or `tenant_id` is null) and `name` = employee and `guard_name` = web limit 1
database/migrations/2026_09_25_135221_grant_phase_four_permissions.php:28  Spatie\Permission\Models\Role::findOrCreate()
```

Reproduced byte-for-byte on an isolated MySQL 8.4.11 copy of a `9cba8e3` database (§10, R1 step 1): migrations 76–81 applied in batch 2, then the same SQL, the same line.

## 3. Exact root cause

1. **Old release.** `9cba8e3` ran with `permission.teams = false`. Its `roles` table is `id, name, guard_name, created_at, updated_at` with `unique(name, guard_name)`. Its seeder creates five roles — `chro`, `vp_hr`, `manager`, `assistant_manager`, `recruiter` — and **no `employee` role**.
2. **Current code.** SaaS-1 set `permission.teams = true` with `team_foreign_key = tenant_id` (`config/permission.php`). Configuration is not versioned with the schema: every migration the current code runs — including historical ones — runs with spatie teams on.
3. **The Phase 4 migration.** For an existing organisation without an `employee` role it called `Spatie\Permission\Models\Role::findOrCreate('employee')`. With teams on, spatie's `findByParam()` adds `(tenant_id IS NULL OR tenant_id = getPermissionsTeamId())`; `migrate` runs outside any tenant, so the team id is null.
4. **The schema at that point.** `roles.tenant_id` is only added by `2026_10_04_025113_add_tenant_ownership_columns` (migration 166), 84 migrations later. MySQL rejects the query → 1054.

**Why it was not caught:**
- A fresh install has no roles at migration 82, so the branch never runs (fresh installs and the whole test suite migrate from empty).
- The SaaS-1 rehearsals started from 160 migrations (Phase 4 already applied). An upgrade from production's 75 was recorded as **not rehearsed** (`docs/saas-1-migration-plan.md` §5–6).
- On SQLite the defect is invisible: an unknown double-quoted identifier (`"tenant_id"`) is read as a string literal, and Eloquent silently drops the non-column `tenant_id` attribute on insert. The original code passes every SQLite data check; only MySQL fails (proven, §12).

## 4. Migration timeline (old release → current)

| # | Migration(s) | Schema available | Role behaviour of the current code | Tenant context | Team-aware role queries? |
|---|---|---|---|---|---|
| 1–75 | old release (`9cba8e3`) | `roles(id, name, guard_name, timestamps)`, `unique(name, guard)`; pivots without `tenant_id` | ran under the old code: teams **off** | none | no |
| 76–81 | Phase 4 tables + pipeline columns | + recruitment stage / pipeline tables | not used | none | — |
| **82** | **`grant_phase_four_permissions`** | **unchanged roles: no `tenant_id`, no `key`** | **teams on: spatie `Role::findOrCreate/findByName/create` add `tenant_id` → FAILED** | none | **yes — mismatch** |
| 123–137 | Phase 5–8.3 grants | same | `Role::query()->where('name')` adds no team predicate | none | no (safe) |
| 139 | `add_key_to_roles_table` | + `roles.key` (unique), `is_protected`; seeded roles (incl. `employee`) keyed by name | query builder | none | no |
| 140, 149 | Phase 8.4 / 8.5 grants | same | `App\Models\Role::byKey()` checks `Schema::hasColumn('roles','tenant_id')` first → no filter. **8.5 requires `offers.manage` and `performance.view` to exist** | none | no (safe) |
| 165 | `create_tenants_table` | + `tenants`, `tenant_memberships` | — | none | — |
| 166 | `add_tenant_ownership_columns` | + nullable `tenant_id` on `roles`, `model_has_roles`, `model_has_permissions` and every tenant table | — | none | schema now matches teams |
| 167 | `backfill_tenant_one` | Tenant #1 (`TENANT_ONE_*`, default slug `main`); every row, role, assignment → Tenant #1; one membership per login | query builder (`TenantBackfill`) | none | — |
| 168 | `enforce_tenant_ownership` | `tenant_id` NOT NULL; roles unique per tenant (`tenant,key` / `tenant,name,guard`); composite FK assignment → role | — | none | — |
| 169–171 | SaaS-2 identity | access state and employee link move to `tenant_memberships`; `users.employee_id` and access columns dropped | query builder | none | — |
| 172–179 | SaaS-3 … SaaS-7 | plans, billing, platform, API, indexes | query builder | none | — |

There is no migration that "enables team mode": team mode is configuration, on for the current code at every step. The schema catches up at 166–168. Anything between 1 and 165 that uses spatie's team-aware finders breaks an upgrade; only migration 82 did.

**At migration 82:** schema = the old `roles` table (no `tenant_id`, no `key`). `App\Models\Role` / spatie with teams on = every static finder filters by a column that does not exist.

## 5. Schema / model mismatch

| Call in the old Phase 4 migration | Depends on | Safe at 82? |
|---|---|---|
| `Role::findOrCreate('employee')` | spatie teams predicate on `roles.tenant_id` | **No** (the failure) |
| `Role::query()->where('name')->first()` | plain Eloquent | yes |
| `Permission::findOrCreate()` | `TenantPermissionRegistrar` (tenant-aware permission map; selects `roles.tenant_id` when a tenant context exists) | only because `migrate` has no tenant |
| `$role->givePermissionTo()` | spatie role pivot (not team-scoped) | yes |
| `RolePermissionSeeder::PHASE_4_ROLE_PERMISSIONS` | a live application constant | yes, but not frozen |

## 6. Recommended repair approach

**Chosen: A / D — migration-specific query-builder operations against the schema at that point**, following the project's own precedent (`2026_10_04_144459_grant_billing_permissions`).

| Option | Verdict |
|---|---|
| A / D. Query builder (`DB::table`) in the historical migration | **Chosen.** Depends only on `roles`, `permissions`, `role_has_permissions` as they exist at 82; no spatie model, no team resolver, no permission map; identical on MySQL and SQLite; insert-if-missing → idempotent over production's partial state; existing ids never touched. |
| B. Migration-specific Eloquent Role/Permission models | Same result with more code and still Eloquent mass-assignment behaviour. Rejected. |
| C. Move the grant after SaaS-1 | Changes the order of an already-released history; the `employee` role would miss the name-based keying at 139 and need tenant-aware creation per tenant; databases that already passed 82 would diverge. Rejected. |
| E. Keep `67b91ff` (`Role::query()->firstOrCreate()`) | Works today, but still runs through spatie's model and the tenant-aware permission registrar — the class of dependency that caused the failure. Superseded. |

## 7. Code changes made

`2026_09_25_135221_grant_phase_four_permissions` rewritten, same behaviour, no spatie models:
- A **frozen copy** of the Phase 4 role → permission map (verified identical to `RolePermissionSeeder::PHASE_4_ROLE_PERMISSIONS`).
- Permissions: found by `name` + guard `web`, inserted only if missing (same creation order, so the same ids as before on a fresh install).
- Roles: found by `name` + guard `web` (lowest id). The `employee` role is inserted **only** when roles exist and no `employee` role does — exactly the original rule.
- Grants: only the missing `role_has_permissions` rows are inserted; nothing is ever removed or synced. CHRO receives the union, as before.
- The spatie cache is still invalidated (`forgetCachedPermissions()`, cache only).

Re-running it after an interruption — production's situation — only adds what is still missing.

No other migration, model, configuration, permission set, role name or authorisation rule changed.

## 8. Files changed

| File | Change |
|---|---|
| `database/migrations/2026_09_25_135221_grant_phase_four_permissions.php` | the repair (§7) |
| `tests/Feature/RolePermissionSeederTest.php` | 3 new tests: interrupted upgrade completes without duplicates; an existing `employee` role keeps its id; a fresh install creates no role (plus the existing pre-tenancy test from `67b91ff`) |
| `tests/Feature/Tenancy/LegacyReleaseUpgradeTest.php` | new: a 75-migration database with old-release data upgrades through every migration in fresh `artisan migrate` processes; runs on the suite's driver (MySQL on a MySQL run) |
| `docs/runbooks/client-1-migration-diagnostic.sql` | new: read-only diagnostic for a production copy (§18) |
| `docs/client-1-migration-repair-report.md` | this report |
| `.ai/rules/migrations.md` | new project rule: pre-SaaS migrations use the query builder; prove upgrades on MySQL |

## 9. Fresh-install test result

`migrate:fresh --seed` (179 migrations + `DatabaseSeeder`):

| | MySQL 8.4.11 | SQLite |
|---|---|---|
| Migrations | 179 / 179 | 179 / 179 |
| Tenant #1 | `main`, active | `main`, active |
| System roles | 6: `chro` (key, protected, 78 / 78 permissions), `vp_hr` 71, `manager` 50, `assistant_manager` 33, `recruiter` 26, `employee` (key) 1 | identical |
| Permissions | 78 | 78 |
| Owner login | `EMP-000001` login: Tenant #1 membership, active, role `chro` | identical |
| `tenancy:verify --all` | 410 checks, 0 violations | 410 checks, 0 violations |
| vs. the original (pre-fix) migration | **identical**: migrations, roles, permission ids, grants, assignments, memberships, tenancy | — |

`tenant_memberships.is_owner` is empty on both paths, by design (`docs/saas-3-migration-plan.md` §60: the owner of an existing tenant is an owner decision).

## 10. Old-release upgrade rehearsal result

**Old release reconstructed from its own code**: a git worktree of `9cba8e3` with its own `composer.lock`, configuration (teams off) and seeders built the 75-migration schema in an isolated local MySQL 8.4.11 database (`c1_rehearsal_baseline`), then `DatabaseSeeder` and a synthetic Client #1 dataset ran through that release's own models and factories (§13). The result was dumped and each rehearsal restored the dump into its own database. Production was never used.

| Rehearsal | Start | Code | Result |
|---|---|---|---|
| **R1 step 1** — reproduce | 75 migrations | original (`3e2f2fb`) | **fails exactly like production** at 82 after 76–81 (batch 2); leaves the partial state: 81 recorded, 9 Phase 4 permissions created (33 → 42), `vp_hr` / `manager` / `assistant_manager` / `recruiter` granted, `chro` not, no `employee` |
| **R1 step 2** — continue (production's path) | R1's failed state | repaired, via `ops:migrate` | **98 / 98 migrations, exit 0**; `tenancy:verify` 404 checks, 0 violations; all preservation checks pass |
| **R2** — clean upgrade | 75 migrations | repaired, via `ops:migrate` | **104 / 104, exit 0**; 404 / 0; all checks pass |
| **R3** — admin-created `employee` role | 75 + an `employee` role (id 9) with a grant and an assignment | repaired | 104 / 104; 404 / 0; role 9 kept (no new role), assignment kept, `referrals.submit` added |
| R1 / R2 re-run on the final file (md5 `9702d457…`) | as R1 step 2 / R2 | repaired | 98 / 98 and 104 / 104; 404 / 0; all checks pass |

**R1 (failed → continued) and R2 (clean) end in an identical state:** roles, permissions, grants, assignments, direct permissions, employees, hierarchy, logins, memberships, tenancy and migration list.

Final roles after the upgrade (R1, R2):

| id | name | key | protected | tenant | permissions |
|---|---|---|---|---|---|
| 1 | chro | chro | yes | 1 | 78 / 78 |
| 2 | vp_hr | vp_hr | | 1 | 71 |
| 3 | manager | manager | | 1 | 50 |
| 4 | assistant_manager | assistant_manager | | 1 | 33 |
| 5 | recruiter | recruiter | | 1 | 25 (the administrator's revocation is kept) |
| 6–8 | hiring_partner, regional_lead, interview_panel (custom) | — | | 1 | 5, 8, 3 (unchanged) |
| 9 | employee (created by migration 82) | employee | | 1 | 1 (`referrals.submit`) |

## 11. MySQL result

- Rehearsals R1–R3 on MySQL 8.4.11: all pass (§10).
- New tests on MySQL (`DB_CONNECTION=mysql`): 9 / 9 pass.
- **Mutation check on MySQL:** with the original migration restored, `LegacyReleaseUpgradeTest` fails with the production error (`1054 Unknown column 'tenant_id'` at `grant_phase_four_permissions`), and the pre-tenancy query test fails. With the repair, both pass.
- Fresh install: §9.

## 12. SQLite result

- New tests on SQLite: 9 / 9 pass. Fresh install: §9.
- Mutation checks on SQLite: "employee role never created", "grant replaces (syncs) a role's permissions" and "employee created despite an existing one" are each caught. The original defect is caught on SQLite only by the pre-tenancy query test (no query may name `tenant_id`), because SQLite cannot fail on the unknown column (§3).

## 13. Data preservation result

Synthetic Client #1 dataset, created by the old release itself: 8 roles (5 seeded + 3 custom, one administrator revocation on `recruiter`), 33 permissions, 123 role grants, 16 role assignments (one login with two roles, one inactive employee's login, one login without an employee), 1 direct permission, 15 logins, 22 employees in a 4-level reporting tree (74 closure rows), 4 departments, 9 designations, 2 locations, 30 candidates, 4 requisitions, 40 applications, 10 interviews, 5 offers, 15 stage histories, 100 audit rows.

Before / after (R1 and R2), every one of the 68 original tables compared on row count and an MD5 over every original column:

| Check | Result |
|---|---|
| All migrations complete, no SQL errors | pass |
| Roles: same ids, names, guards; no duplicates; `employee` exactly once | pass (one role added: `employee`) |
| Permissions: same ids, none lost, no duplicates | pass (45 added) |
| Role grants: none lost (additive only) | pass (151 added) |
| Role assignments and direct permissions identical; no orphans | pass |
| `tenant_id` populated at the backfill stage; Tenant #1 exists; every role, assignment, employee and hierarchy row on Tenant #1 | pass |
| One active Tenant #1 membership per login; every login → employee link preserved | pass |
| Employees (ids, codes, reporting lines, department, designation, location, status) identical | pass |
| Hierarchy closure identical | pass |
| Business keys (candidate, application, requisition, offer, employee codes) identical | pass |
| Original tables otherwise unchanged | 63 / 68 identical. The 5 others are explained: `cache` (new entries), `permissions`, `role_has_permissions`, `roles` (additions only, checked above), `users` (only `employee_id` dropped by SaaS-2 by design; every other column byte-identical; the links are on memberships) |
| Unexpected deletions | none |

## 14. SaaS regression result

Stage A, 2026-10-09, at `e3c5ad2` (worktree on `validation/client-1-migration`, clean).
- Full suites ran with at most 2 processes in a memory-capped scope (`systemd-run --user --scope -p MemoryMax=2500M -p MemorySwapMax=0 … nice -n 10`).
- Every MySQL database was a local `c1v_*` scratch database on MySQL 8.4.11.

| Run | Command | Database | Exit | Result |
|---|---|---|---|---|
| SQLite, full suite | `php artisan test --parallel --processes=2 --compact` | in-memory SQLite (`phpunit.xml`) | 0 | **2,807 / 2,807 pass**, 47,744 assertions, 24.8 min |
| MySQL 8.4.11, full suite | `env DB_CONNECTION=mysql DB_DATABASE=c1v_suite php artisan test --parallel --processes=2 --compact` | `c1v_suite_test_1`, `c1v_suite_test_2` | 0 | **2,807 tests: 2,806 pass, 1 skipped**, 47,734 assertions, 38.5 min. The skip is `OperationsTest`'s audit-trigger DDL test, SQLite-only by design (`skip` when the driver is not SQLite) |
| Repair tests, MySQL | `env DB_CONNECTION=mysql DB_DATABASE=c1v_tests php artisan test --compact tests/Feature/Tenancy/LegacyReleaseUpgradeTest.php tests/Feature/RolePermissionSeederTest.php` | `c1v_tests`, plus `c1v_tests_legacy_upgrade` (created and dropped by the test) | 0 | 9 / 9, 37 assertions |
| Repair tests, SQLite | the same, without the environment override | SQLite | 0 | 9 / 9, 37 assertions |

**Compared with the baseline `3e2f2fb`** (SQLite run the same day, platform UI workstream: 2,802 / 2,802):
- The repair adds 5 tests (3 in `RolePermissionSeederTest` from `e3c5ad2`, 1 from `67b91ff`, and `LegacyReleaseUpgradeTest`).
- No test fails on either commit.
- The baseline was not given a full MySQL run; the `e3c5ad2` MySQL run had no failure to attribute.

## 15. Security result

- Authorisation outcome unchanged: the repaired migration grants exactly the permission set the original intended (frozen copy verified identical), additively, to the same roles; the `employee` role receives only `referrals.submit`. A fresh install is identical to the original down to permission ids (§9).
- No new permission, role or access path; no change to policies, the gate, `StaffAccessService`, spatie configuration or tenancy.
- The migration builds no SQL from input (constants only).

**Stage A evidence (2026-10-09, `e3c5ad2`):**

| Check | Command / method | Result |
|---|---|---|
| Security, Identity, IdentityAccess and Tenancy feature groups, plus `tests/Unit/Identity` (SQLite) | `php artisan test --compact tests/Feature/Security tests/Feature/Identity tests/Feature/IdentityAccess tests/Feature/Tenancy tests/Unit/Identity` | **503 / 503 pass**, 14,350 assertions, exit 0 |
| The same groups (MySQL) | the same, with `env DB_CONNECTION=mysql DB_DATABASE=c1v_groups` | **503 / 503 pass**, 14,350 assertions, exit 0 (12.8 min) |
| Authorisation state of a fresh install | `migrate:fresh --seed` of `e3c5ad2` and of the original `3e2f2fb`, on MySQL and on SQLite. Compared: roles, keys and protection, permission ids, grants, assignments, direct permissions, Tenant #1, memberships | **Identical in all four.** 6 roles (`chro` 78, `vp_hr` 71, `manager` 50, `assistant_manager` 33, `recruiter` 26, `employee` 1), 78 permissions, 259 grants (§21.6) |
| Authorisation state after an upgrade | R1–R4 (§21.4) | Matches the intent of §10. `employee` holds only `referrals.submit`. No permission is removed and no custom role changes |
| The repair is what makes the tests pass | Original migration (`3e2f2fb`, md5 `4422693a`) put back in the worktree, tests re-run, file restored with `git checkout` | MySQL: 2 failures, including `LegacyReleaseUpgradeTest` with the production `1054 Unknown column 'tenant_id'`. SQLite: 1 failure (the pre-tenancy query test). Restored file md5 `9702d457`, worktree clean |
| Tenancy | `tenancy:verify` on every upgraded and restored copy | 0 violations everywhere (404 checks; 410 on fresh installs; 407 after pipeline assignment) |
| Identity after the upgrade | `tenants:run identity:audit --tenant=main` | R2: 1 ERROR, `USER-14` (an inactive employee's login comes through Active; §17.9). R4: `no_effective_chro` and `protected_role_missing chro` are raised |

**Conclusion:** no new permission, role or access path. An upgraded organisation gets the same grants as the original migration intended, and a fresh install is unchanged.

## 16. Concurrency result

| Check | Command / method | Result |
|---|---|---|
| Concurrency suite at `e3c5ad2` | `env DB_DATABASE=c1v_concurrency vendor/bin/pest -c phpunit.concurrency.xml` | **74 / 74 pass**, 309 assertions, exit 0, 6.4 min. The baseline `3e2f2fb` had 74 / 74 and 309 the same day |
| Two migrations at once | Two `ops:migrate` runs started 0.34 s apart against one copy of the baseline (`c1v_lock2`), both in the `e3c5ad2` worktree | The first ran all 104 migrations (exit 0). The second waited on the migration lock and reported "Nothing to migrate" (exit 0); both finished within 0.08 s of each other. Afterwards: 179 recorded, 179 distinct, one `employee` role, 78 permissions, one tenant, 15 memberships, `tenancy:verify` 0 violations |
| Repair migration interrupted and continued | R1 and the restore drill (§21.4, §21.9) | The repaired migration completes a partial Phase 4 state without duplicates |

**One invalid attempt, discarded.** The first two-process attempt (`c1v_lock`) was mis-scripted: shell precedence started the second run in the developer's main working tree, which carries the original migration 82, while the copy was still being restored.
- That run targeted only the scratch database `c1v_lock` (its error names it).
- No table of the development database `hrms` was written in that window (InnoDB `update_time`).
- The main tree was unchanged.
- The run was repeated correctly as `c1v_lock2` above.

## 17. Remaining risks

1. **No production copy has been rehearsed.** All evidence uses a reconstructed `9cba8e3` database with synthetic data. Production data shapes not modelled here (unusual NULLs, renamed seeded roles, legacy rows) can still fail a later migration. This is the gate in §18 step 6.
2. **Phase 8.5 precondition.** `2026_09_27_075958` throws `PermissionDoesNotExist` if any role exists but `offers.manage` or `performance.view` does not. Both are in `9cba8e3`'s fixed seed list and that release has no screen that deletes a permission; diagnostic C1.4 must show 2.
3. **Renamed seeded roles.** Phase 4–8.3 find roles by name; migration 139 keys only roles still carrying their seeded name. A seeded role an administrator renamed in the old release gets no Phase 4–8.3 top-ups and no key. A renamed `chro` would leave Tenant #1 without a protected CHRO role. Diagnostic C1.3 lists every role.
4. **Production's code at failure time.** Recorded as `3e2f2fb` from the stack frame; the deployed artifact itself has not been fingerprinted (`docs/production-bring-up-stage-2a-release-evidence.md` §3.1).
5. **Phase 5–8.5 still use spatie models before SaaS-1.** Safe today (no team-aware finder; no tenant during `migrate`; proven by the rehearsals). Recorded as a project rule so no future change reintroduces team-aware calls there.
6. **Size and duration.** The rehearsal database is small (611 rows; 98 migrations in 53 s). Production's run time and lock impact are unmeasured.
7. **Tenant #1 identity** comes from `TENANT_ONE_*` (defaults: slug `main`, name from `APP_COMPANY_NAME`/`APP_NAME`, `Asia/Kolkata`, `INR`, `IN`). These must be set in production's environment before continuing.
8. **`ops:verify-integrity` does not detect a missing CHRO.** With `chro` renamed (R4), it still reports "Integrity OK", the same as a correct upgrade. `identity:audit` does detect it (`no_effective_chro`, `protected_role_missing chro`). It is a tenant task: run it through `tenants:run`; on its own it refuses with `MissingTenantContext`. Stage B must run it (§21.10).
9. **Access after the upgrade.** The backfill gives every login an Active Tenant #1 membership, including the login of an inactive employee. R2: `identity:audit` raises ERROR `active_login_without_current_employment` for `USER-14`, and `identity:reconcile-access` (dry run) would suspend 1 login. Applying it (`--with=execute`) is an owner decision.
10. **Diagnostic C1.2 "rows (estimate)"** comes from InnoDB statistics and reads 0 on a freshly restored copy (741 before the dump, 0 after the restore, with identical data). Use the exact counts in C1.3–C1.8, or run `ANALYZE TABLE` on the clone first.
11. **Stage A had no real files.** The synthetic data has no employee photos and no stored documents, so the photo-privacy step moved nothing and proves nothing. One offer-letter template references a file that is missing; that reference is already in the old release's seed data, so it was not caused by the migration. Real storage needs Stage B, with a copy of the storage volume.
12. **Database session time zone.** On this MySQL server `ops:verify-integrity` reports the session at +05:30 from UTC. `DB_TIMEZONE` (PR-02) is still an open owner decision for production.

## 18. Production recovery instructions (DBA / infrastructure)

Production stays exactly where it is until step 8. **Do not** run `migrate` / `ops:migrate` on production, `migrate:rollback`, `migrate:fresh`, edit the `migrations` table, add `tenant_id`, or create the `employee` role by hand.

1. **Hold.** Keep production at the failed point (81 migrations). Keep the application in maintenance, or on the previous release's code, so nothing runs the current code against the old schema (the `tenant_memberships` 1146 errors come from that).
2. **Back up and verify.** Take a full `mysqldump --single-transaction --routines --triggers` of `fynnrctdb` plus the storage volume, and verify it by restoring into an empty database (`docs/runbooks/backup-restore.md`, `backup-restore-verification.md`). No recovery action happens without a verified backup.
3. **Record the migration table.** `SELECT id, migration, batch FROM migrations ORDER BY id;` — expected: 81 rows, last `2026_09_25_134640_add_pipeline_columns_to_recruitment_tables`, batch 2 for 76–81, `2026_09_25_135221_…` absent.
4. **Record the schema.** `mysqldump --no-data` of `fynnrctdb`, kept with the backup.
5. **Clone and diagnose.** Restore the backup into an isolated rehearsal database (never on the production server's live schema), then run the read-only diagnostic and keep its output:
   `mysql -u <read-only user> -p -h <rehearsal host> <copy> --table < docs/runbooks/client-1-migration-diagnostic.sql > client-1-diagnostic.txt`
   Expected: C1.1 81 / not recorded; C1.2 no `tenant_id`, no SaaS tables; C1.3 no `employee` role and `chro` present; **C1.4 prerequisites = 2**; C1.6 orphans 0; C1.7 no shared employee, anomalies 0. Any difference: stop and send the output to engineering. (C1.2's row estimate reads 0 on a fresh restore; §17.10.)
6. **Rehearse on the clone** with the repaired release (production's real `.env` values, `TENANT_ONE_*` set, pointing at the clone): record counts (diagnostic C1.3–C1.8), run `php artisan ops:migrate`, then `php artisan migrate:status` (0 pending), `php artisan tenancy:verify --all` (0 violations), re-run the diagnostic's count sections, and compare role ids, assignment counts, permission counts, employees and hierarchy with step 5. Record the wall-clock time. Then run the post-migration checks in §21.10.
7. **Validate.** Release owner and engineering accept the step 6 evidence; smoke-test the clone (sign-in lands on `/admin/<tenant-one-slug>`, CHRO sees all menus, a recruiter sees their pipeline).
8. **Only then schedule production continuation** in a maintenance window: re-verify the backup from step 2, deploy the repaired release, run `php artisan ops:migrate` once (it continues from migration 82; the repaired migration completes the partial Phase 4 state without duplicates), then `tenancy:verify --all` and the smoke tests. If anything fails: **restore the step 2 backup** into an empty database and redeploy the previous release (`docs/runbooks/failed-migration.md`); never roll back migrations.

## 19. Client #1 migration readiness

**STAGE A VALIDATED** (2026-10-09, §21). Before that: REHEARSAL READY (2026-10-08).

**What Stage A established, on isolated local MySQL copies of a synthetic old-release database whose provenance was re-established from `9cba8e3` (§21.3):**
- The repair (`e3c5ad2`) upgrades production's exact failed state (R1) and a clean old release (R2) to 179 migrations.
- R1 and R2 reach the same end state, with no original row lost or altered.
- R3, R4 and R5 behave as documented.
- The full SQLite, MySQL and concurrency suites pass (§14–§16).

**It is not "Ready for Production Migration".** Stage B is outstanding:
- a verified backup of Client #1's real database plus its storage volume;
- a rehearsal on an isolated host with production's `.env` and `TENANT_ONE_*`;
- the §21.10 post-migration checks on that copy;
- DBA evidence for §18 steps 2–7.

Owner decisions are also open: the Tenant #1 owner, applying access reconciliation (§17.9), and any renamed seeded role (§17.3, §17.8).

## 20. Organization-configurability follow-up items (next task; not started)

The repair itself changes none of these; it preserves today's behaviour. Dependencies to carry forward:

| Item | Finding | Dependency for the next task |
|---|---|---|
| Custom roles | Kept with ids and grants, but **unkeyed** (`key` NULL) after migration 139. `RoleAssignmentService` and `Role::byKey()` address roles by key only. | Custom roles need a key strategy (assign at creation / backfill) before configurable organisations rely on them. |
| Role keys | Seeded roles are keyed only if they still carry their seeded name at 139. | A renamed seeded role on Client #1 must be mapped to its key by an explicit, audited decision (`identity:audit` lists unkeyed roles). |
| CHRO | Protected only if a role named `chro` exists at 139. | Confirm from diagnostic C1.3; a missing/renamed CHRO blocks last-CHRO protection and billing grants (`2026_10_04_144459` grants only `key = chro`). |
| Employee role | Created by migration 82 for upgraded organisations, keyed `employee` at 139, holds `referrals.submit`; existing logins are **not** assigned it. | Whether existing staff should receive the base role is a product decision (conversion/rehire grants it to new people only). |
| Tenant #1 owner | No membership is marked owner by migrations or the seeder (by design). | Designate the owner after the upgrade (platform `TenantOwnershipService`; the owner must hold `chro`). |
| Role assignments | Preserved 1:1 onto Tenant #1 memberships. | None from the repair. |

## 21. Stage A validation record (2026-10-09)

### 21.1 Scope and environment

- **Commits under test:**
  - `e3c5ad2` is the repair. `validation/client-1-migration` was created from it; the branch is local and not pushed.
  - `3e2f2fb` is the original that failed in production.
  - `9cba8e3` is Client #1's old release, installed from its own `composer.lock` (Laravel 13.29.0, `permission.teams` false).
- **Isolation:**
  - Each commit ran in its own on-disk git worktree. The developer's main tree was never switched.
  - Each worktree's `.env` named a database that does not exist (`c1v_guard_unset`), so a command without an explicit scratch-database override could only fail.
  - AI keys were blanked; mail went to the log.
- **Databases:** local MySQL 8.4.11 at 127.0.0.1, scratch databases named `c1v_*` only (plus the read-only source `c1_rehearsal_baseline`). Client #1 production was never connected to.
- **Not done:** no production schema, data, configuration or migrations table was touched. No role was created to get past a migration, and no migration was skipped. No merge, push or deploy.

### 21.2 What `e3c5ad2` contains

- **Commits:** three on `3e2f2fb`.
  - `67b91ff` "sql error": an earlier attempt at the migration, plus a test. Superseded.
  - `06dc292` "table missign": a test.
  - `e3c5ad2` "updated": the final migration, tests, diagnostic SQL, this report and a project rule.
- **Files:** 6 changed against `3e2f2fb`. The only migration changed is `2026_09_25_135221_grant_phase_four_permissions.php`, md5 `9702d457a5fdc3ea175cd0f5967d46b8`. That is the hash recorded for the file rehearsed in §10.
- **Unchanged:** 179 migrations; no Composer change.

### 21.3 Provenance of the old-release database

| Check | Result |
|---|---|
| A fresh old release built from `9cba8e3`'s own code (`migrate --seed` into `c1v_old_fresh`) | 75 migrations, 5 roles, 33 permissions |
| `c1_rehearsal_baseline` (built 2026-10-08 11:45) compared with that build, table by table (`SHOW CREATE TABLE`, `AUTO_INCREMENT` ignored) | **Identical:** 69 tables with every column, index and foreign key; the same 75 migrations in order; the same 33 permissions in id order |
| The baseline's data compared with the counts in §13 | All 18 counts match. The `recruiter` role has 13 grants against 14 in a fresh build: the documented administrator revocation |
| Today's first 75 migrations (`e3c5ad2`, `migrate --path` into `c1v_cur75`) compared with the `9cba8e3` schema | **Identical.** The `$teams = false` pin in `create_permission_tables` does not change the schema, so `LegacyReleaseUpgradeTest`'s legacy database is a faithful stand-in |
| Snapshot used for every scenario | `mysqldump --single-transaction --routines --triggers --no-tablespaces --hex-blob`: 199,902 bytes, sha256 `bab9e675445f88bc0a17a7f4dcf96a9e76c21ac3ad6bd6cf90a2d5257598070e`. Restored into `c1v_before`: identical to the source row for row, in all 69 tables |

### 21.4 Scenarios

Every scenario starts from a restore of the §21.3 snapshot into its own database. Every migration run used `ops:migrate`.

**Scenario setup.** R3–R5 were set up on their scratch copy through the **old release's own role and permission API** (`9cba8e3` code, `php artisan tinker`), the way an administrator of that release would have done it. That is test data for the scenario, not a workaround.

| Scenario | Code | Start | Exit | Migrations | Result |
|---|---|---|---|---|---|
| **R1 step 1**: reproduce (`c1v_r1`) | `3e2f2fb` | 75 | 1 | 76–81 applied, then FAIL | **Reproduces production byte for byte:** `SQLSTATE[42S22] 1054 Unknown column 'tenant_id'`, the same SQL, `grant_phase_four_permissions.php:28`. Left behind: 81 recorded (76–81 in batch 2), 42 permissions, no `employee` role, Phase 4 granted to `vp_hr`/`manager`/`assistant_manager`/`recruiter` but not `chro`. Snapshot sha256 `97a481b0dfeee07d…` |
| Diagnostic on R1's failed state | read-only SQL (0 write statements) | 81 | 0 | — | Every expectation met: C1.1 81 and 82 not recorded; C1.2 no `tenant_id`; C1.3 no `employee`, `chro` present; **C1.4 = 2**; C1.5 Phase 4 grants as above; C1.6 orphans 0; C1.7 anomalies 0 |
| **R1 step 2**: continue (production's path) | `e3c5ad2` | 81 (failed) | **0** | **98 / 98**, 55 s | 179 recorded, 0 pending. `tenancy:verify` 404 checks, 0 violations. `ops:verify-integrity`: 476 foreign keys, 0 orphaned; "Integrity OK" with two expected "look at" items (no Tenant #1 owner; audit append-only at application level, S7-12) |
| **R2**: clean upgrade (`c1v_r2`) | `e3c5ad2` | 75 | **0** | **104 / 104**, 44 s | The same checks with the same results. Final snapshot sha256 `8442f7df17b091f7…` |
| **R3**: `employee` role made by an administrator (role 9, granted `candidates.viewAny`, assigned to user 15) | `e3c5ad2` | 75 + role | **0** | **104 / 104** | Role 9 kept, no second `employee` role. Its grant kept and `referrals.submit` added; keyed `employee`; assignment kept. Tenancy 0 violations; 0 original rows lost or altered |
| **R4**: `chro` renamed to "Chief HR Officer" | `e3c5ad2` | 75 + rename | **0** | **104 / 104** | **Documented risk confirmed.** Role 1 gets no key and no protection, and holds 34 permissions instead of 78 (only `compensation.view` added). No role is keyed `chro`; no role is protected. Tenancy 0 violations, "Integrity OK", 0 rows lost. `identity:audit` raises `no_effective_chro` and `protected_role_missing chro` (§17.8). Fixing it is an owner decision; it was not fixed here |
| **R5**: `performance.view` deleted (C1.4 = 1) | `e3c5ad2` | 75 − permission | 1 (expected) | 73 applied, then FAIL at 149 | **Expected controlled failure:** `2026_09_27_075958_grant_phase_eight_five_permissions` → `PermissionDoesNotExist: performance.view`, 148 recorded. This is why C1.4 must be 2 before Stage B continues |

**R1 = R2.** The two end states compared table by table (141 tables; cache, sessions and jobs excluded; columns ending `_at`, `batch` and `effective_from` excluded) differ only in `tenants.public_id`, a random ULID created by the backfill. With that column excluded too: identical.

**Roles after R1 and R2** (identical, and matching §10):

| Role | Key | Protected | Permissions |
|---|---|---|---|
| 1 `chro` | `chro` | yes | 78 of 78 |
| 2 `vp_hr` | `vp_hr` | | 71 |
| 3 `manager` | `manager` | | 50 |
| 4 `assistant_manager` | `assistant_manager` | | 33 |
| 5 `recruiter` | `recruiter` | | 25 (revocation kept) |
| 6 `hiring_partner`, 7 `regional_lead`, 8 `interview_panel` | none | | 5, 8, 3 (unchanged) |
| 9 `employee` | `employee` | | 1 (`referrals.submit`) |

**Tenant #1:** `main`, active. **Memberships:** 15 Active, one per login. **Owner:** none (by design).

### 21.5 Data preservation

Method: for every table of the pre-migration copy, each original row must have an exact, null-safe (`<=>`) match in the upgraded database on every original column that still exists. Self-test: pointed at a different database, the check reports 23 tables with differences.

| Run | Tables | Original rows lost or altered | Row-count changes (all expected) | Columns dropped |
|---|---|---|---|---|
| R1 | 69 | **0** | `cache` +84; `migrations` 75→179; `permissions` 33→78; `role_has_permissions` 123→274; `roles` 8→9 | `users.employee_id` (SaaS-2, by design) |
| R2 | 69 | **0** | the same (`cache` +71) | the same |
| R3, R4 | 69 each | **0** | as their scenarios describe | the same |

**Specific checks on R1 and R2:**
- Every login's old `employee_id` is on its Tenant #1 membership: **0 links lost**.
- No login has more than one membership.
- 0 roles, assignments, employees, hierarchy rows or candidates outside Tenant #1.
- `chro` holds every permission.

### 21.6 Fresh installs

`migrate:fresh --seed` of `e3c5ad2` (`c1v_fresh_repaired` and a SQLite file) and of `3e2f2fb` (`c1v_fresh_original` and a SQLite file):
- **Each:** exit 0, 179 migrations, `tenancy:verify` 410 checks with 0 violations.
- **Canonical authorisation dump** (roles, keys, protection, permission ids, grants, assignments, direct permissions, tenants, memberships):
  - repaired equals original on MySQL (sha256 `fb21eba7ddfd5d7c…`);
  - repaired equals original on SQLite (`ebe7c3b539b9010f…`);
  - MySQL equals SQLite once the two clients' output formats are normalised (`mysql --batch` escapes `\` and prints `NULL`).

### 21.7 Mutation check

Covered in §15: with the original migration restored, the MySQL run fails with the production 1054 error and SQLite fails the pre-tenancy guard. With the repair, both pass.

### 21.8 Post-migration checks (on `c1v_r2_post`, a copy of R2)

| Command | Result |
|---|---|
| `tenants:run identity:audit --tenant=main` | 1 ERROR (`USER-14`, §17.9); INFO: 1 login without an employee, exactly one effective CHRO, 3 custom roles without a key, 6 logins must enrol in MFA |
| `tenants:run identity:reconcile-access --tenant=main` (dry run) | 1 to suspend; nothing changed. **Not executed:** owner decision |
| `tenants:run recruitment:assign-default-pipelines --tenant=main` (it writes; copy only) | 4 requisitions given the default pipeline; all 40 applications given a stage of their own requisition's pipeline. Changed columns: only `pipeline_stage_id` (applications) and `pipeline_template_id`, `pipeline_template_version`, `pipeline_applied_at` (requisitions), plus `updated_at`. Stage history untouched. A second run changed nothing. `tenancy:verify` 407 checks, 0 violations |
| `tenants:run files:privatize-employee-photos --tenant=main --with=dry-run`; `storage:audit` | 0 moved, 0 missing: the synthetic data has no photos. `storage:audit`: 1 offer-letter template references a missing file, already in the old-release seed data (§17.11) |
| `tenants:run lifecycle:audit --tenant=main` | 0 errors, 0 warnings, 2 info |

### 21.9 Recovery and restore drills

| Drill | Result |
|---|---|
| Restore the pre-migration snapshot | Row for row identical (§21.3) |
| Restore R1's failed-state snapshot (production's situation) into `c1v_restore_failed`; run the diagnostic | Identical to the original's, apart from the database name, the time and C1.2's InnoDB row estimate (741 → 0, §17.10) |
| …then continue it with `ops:migrate` | Exit 0, 98 / 98, `tenancy:verify` 0 violations, "Integrity OK" |
| Restore R2's post-migration snapshot into `c1v_restore_r2` | Identical to R2 in all 147 tables; "Integrity OK", 0 pending |
| Rollback | Not attempted, by design: every tenancy migration's `down()` is a no-op. Recovery means restoring the verified backup and redeploying the previous release (§18 step 8) |

### 21.10 Post-migration checks for Stage B (on the clone, after §18 step 6)

1. `php artisan migrate:status` → 0 pending.
2. `php artisan tenancy:verify` → 0 violations.
3. `php artisan ops:verify-integrity` → "Integrity OK"; only the two expected "look at" items.
4. `php artisan tenants:run identity:audit --tenant=<slug>`. Any `no_effective_chro` or `protected_role_missing`: **stop** (owner decision, §17.3).
5. `php artisan tenants:run identity:reconcile-access --tenant=<slug>`: dry run, review the list. `--with=execute` only on owner approval.
6. `php artisan tenants:run recruitment:assign-default-pipelines --tenant=<slug>`: record the counts before and after.
7. With a copy of the storage volume: `php artisan tenants:run files:privatize-employee-photos --tenant=<slug> --with=dry-run`, then without `--with=dry-run`, then `php artisan storage:audit --list`. Any file missing that was present before the migration: **stop**.
8. `php artisan tenants:run lifecycle:audit --tenant=<slug>` → 0 errors.

These are tenant tasks: run on their own they refuse with `MissingTenantContext`.

### 21.11 Evidence classification

**A. Verified in this Stage A run (2026-10-09):**
- Git and branch contents (§21.2).
- Old-release provenance (§21.3).
- R1–R5 (§21.4) and data preservation (§21.5).
- Fresh installs (§21.6) and mutation checks (§15).
- Post-migration checks (§21.8) and recovery drills (§21.9).
- The full SQLite and MySQL suites and the repair tests (§14).
- The security, identity and tenancy groups and the concurrency suite (§15, §16).
- The migration-lock test (§16).

**B. Previously reported, not repeated:**
- §10 R1/R2 re-runs on 2026-10-08. Superseded by §21.4, which reached the same results.
- §11 and §12 as first written, repeated in §15 and §21.7.
- The SaaS-1 rehearsals from 160 migrations.

**C. Unverified; needs Stage B or an owner:**
- Behaviour on Client #1's real data.
- Run time and lock impact at production size.
- Real employee photos and storage.
- Production's `.env` and `TENANT_ONE_*` values.
- The deployed code fingerprint (§17.4).
- The backup and restore of the real database.
- Owner decisions: Tenant #1 owner, access reconciliation, renamed roles, `DB_TIMEZONE`.
- Audit triggers (S7-12).
- A browser smoke test of the upgraded copy.

## 22. Stage B readiness (prepared 2026-10-09; NOT RUN)

**What exists:**
- **The procedure:** `docs/runbooks/client-1-stage-b-rehearsal.md`.
- **The decisions:** `docs/client-1-stage-b-decision-register.md` (D1–D7, all OPEN).
- **A read-only check script:** `docs/runbooks/client-1-preservation-check.sh` (`compare`, `counts`, `schema`, `migrations`). It refuses to run unless the server's `@@hostname` equals the expected rehearsal host. It was tested on the Stage A databases:
  - it reproduces §21.5 line for line;
  - it exits 3 on a database with different data;
  - it exits 2 on a wrong host, the same database twice, or a missing database.

No rehearsal has run on Client #1's data. **Every item below is NOT RUN.**

### 22.1 Readiness checklist

| # | Item | Owner of the item | Status |
|---|---|---|---|
| 1 | Decisions D1–D7 recorded | Release owner / Client #1 business owner | NOT RUN (all OPEN) |
| 2 | Isolated rehearsal host, MySQL version recorded, no route to production, no outbound service (runbook §2) | Infrastructure | NOT RUN |
| 3 | Database backup in the failed state, with checksum and time (IN-01) | DBA | NOT RUN |
| 4 | Matching storage-volume backup and manifest (IN-02) | DBA / infrastructure | NOT RUN |
| 5 | Source engine and time zone; source build fingerprint or UNKNOWN (IN-03, IN-04) | DBA / release owner | NOT RUN |
| 6 | `TENANT_ONE_*`, `DB_TIMEZONE`, `APP_KEY` supplied securely (IN-07, IN-08, IN-10) | Owner / DBA | NOT RUN |
| 7 | Restores verified identical; storage manifest identical (runbook §3) | DBA | NOT RUN |
| 8 | Pre-migration diagnostic and fingerprints match the 81-migration references (runbook §4, §9) | DBA, reviewed by engineering | NOT RUN |
| 9 | `ops:migrate`: exit 0, 98 / 98, duration recorded (runbook §5) | DBA | NOT RUN |
| 10 | Post-migration 6.1–6.13 pass, including data preservation, the 179 schema reference, CHRO/owner and storage (runbook §6) | DBA, reviewed by engineering | NOT RUN |
| 11 | Recovery drill passed; recovery point and restore time recorded (runbook §7) | DBA | NOT RUN |
| 12 | Rehearsal signed (runbook §11, first table) | DBA, engineering, release owner | NOT RUN |
| 13 | Production continuation approved (runbook §11, second table) | Release owner, Client #1 business owner | NOT DECIDED |

### 22.2 Responsibilities

| Who | Does |
|---|---|
| Release owner / Client #1 business owner | Decides D1–D7. Accepts the rehearsal evidence. Separately, approves (or not) production continuation |
| DBA / infrastructure | Takes and verifies the backups. Builds the isolated host. Supplies secrets securely. Runs runbook §3–§7 and keeps the evidence store |
| Engineering | Reviews evidence B-01…B-26 against the references. Explains any difference or stops. Re-derives the references if the MySQL version differs. Changes no code without a separately approved workstream |

### 22.3 Stop conditions

Runbook §8, S-01…S-12. In short, stop on any of these:
- a checksum mismatch;
- a route to production or an outbound call;
- an identity mismatch;
- a schema or migration fingerprint difference without an explanation;
- a diagnostic deviation (C1.4 ≠ 2);
- **no protected CHRO role and owner access (hard stop)**;
- any migration failure;
- any lost or altered original row;
- a tenancy or integrity finding;
- a time-zone offset mismatch;
- a file lost;
- an open decision.

### 22.4 Rehearsal versus production approval

A signed rehearsal shows that the repaired release upgrades **a copy** of Client #1's real data correctly and that the backup restores. It does **not** approve the production migration.

Production continuation (§18 step 8) needs its own recorded approval, covering:
- the release identity (D5);
- the maintenance window and restore authority (D6);
- a fresh, verified backup taken at the start of the window.

Client #1 is not production-ready until both sign-offs exist.

## 23. Re-verification during the master release run (2026-10-09)

**Obtained in this run**, on the existing Stage A scratch databases. No real data.

- **Git:** `validation/client-1-migration` is at `eb00d40` (parent `d94ebbb`, then `e3c5ad2`), clean, not on the remote. The repaired migration's md5 is still `9702d457…`.
- **Preservation script** (`docs/runbooks/client-1-preservation-check.sh`, sha256 `17f4631b3e63b3ce…`, identical to the one committed in `eb00d40`):

  | Case | Exit | Expected |
  |---|---|---|
  | `compare c1v_before c1v_r2` (correct upgrade) | 0 | 0 |
  | Different data | 3 | 3 |
  | Wrong expected host | 2 | 2 |
  | The same database twice | 2 | 2 |
  | A missing database | 2 | 2 |
  | No expected host set | non-zero | non-zero |

- **Reference fingerprints reproduced:**
  - 179 migrations: `a1707e7e95f601ce…`
  - 81 migrations: `7653d5c629f0d497…`
- **Not obtained:** anything on Client #1's real data. Stage B is still **NOT RUN**; every input is MISSING (`docs/release/dba-and-infrastructure-action-register.md` on `docs/release-readiness`).

**Related work outside this branch**, uncommitted on `feature/org-configurability`, **not part of the validated repair**:
- `identity:restore-role-key`: the engineering route for decision D3 (b).
- A full-depth hierarchy check in `identity:audit`.
- A fix for concurrent reporting-line moves inside the employee form (proven on MySQL).

If any of it is released to Client #1, Stage A must be repeated on that commit.
