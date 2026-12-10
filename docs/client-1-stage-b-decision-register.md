# Client #1 Stage B — Owner Decision Register

**For:** the release owner and Client #1's business owner, who decide; the DBA and engineering, who carry the decisions out.

**Status: ALL OPEN.** Engineering lists the options the current code supports and what each one means. **Nothing here is decided on the owner's behalf.**

**Related:**
- `docs/runbooks/client-1-stage-b-rehearsal.md`: where each decision is used;
- `docs/client-1-migration-repair-report.md` §17 and §21: the evidence behind them.

A decision is recorded by filling in its last row (who, date, choice, reference). The rehearsal stops at any step that needs an open decision (runbook S-12).

---

## D1 — Tenant #1 owner

| | |
|---|---|
| Why | The migration marks nobody as owner (by design). Until someone is, `ops:verify-integrity` reports `identity.usable_tenant_without_active_owner`, and an ownership transfer has no current owner to start from |
| Constraint | The owner must be an **Active member of Tenant #1 holding the `chro` role** (`TenantOwnershipService`). Set with `php artisan tenants:owner <slug> <email>` (audited) after the migration: first on the rehearsal copy (runbook 6.8), later in production |
| Options | (a) A named person who holds `chro` today. (b) A named person who first receives `chro` through the application's role assignment, after the migration and before ownership. `identity:audit` also notes when only one person holds CHRO; a second CHRO can be added for continuity |
| Depends on | D3: if there is no protected `chro` role there can be no owner |
| **Decision** | OPEN · decided by: — · date: — · choice: — · ref: — |

## D2 — Logins of inactive employees (for example Stage A's `USER-14`)

| | |
|---|---|
| Why | The migration gives every existing login an Active Tenant #1 membership, including logins whose employee is inactive. `identity:audit` reports each as ERROR `active_login_without_current_employment` |
| What the code supports | `php artisan tenants:run identity:reconcile-access --tenant=<slug>` maps logins to the access their employment allows. It is a dry run by default and lists the logins it would suspend. `--with=execute` applies the list as a whole |
| Options | (a) **Suspend all listed:** run with `--with=execute` after the migration (rehearsal first). (b) **Retain all:** do not execute; the audit ERROR stays and the accepted risk is recorded. (c) **Per-login exceptions:** not a supported switch of this command. Engineering must confirm a supported route (for example correcting the employee's status in the application first) before the rehearsal |
| Input | The real list comes from the rehearsal's dry run (runbook 6.6). The owner decides on that list, by record id |
| **Decision** | OPEN · decided by: — · date: — · choice: — · ref: — |

## D3 — A renamed CHRO role (**hard stop if unresolved**)

| | |
|---|---|
| Why | The migration keys and protects only a role still named `chro` (report §17.3). Stage A R4 showed a renamed CHRO ends with: no `chro` key, no protected role, 34 of 78 permissions, and no owner possible |
| First, the facts | Diagnostic C1.3 on the rehearsal copy (runbook B-04) shows whether Client #1's role is still named `chro`. **If it is, no decision is needed:** record "not applicable" |
| Options if it was renamed | (a) **Before the upgrade, in production, through the old release's own Roles screen** (gated by `roles.manage`): an authorised Client #1 administrator renames the role back to `chro`. This is a change to production data. It needs its own approval and change window, then a **new backup** (IN-01/IN-02) and a fresh Stage B. (b) **An engineering change:** a reviewed, tested migration or command that gives the renamed role the `chro` key and protection, plus the grants it missed (organisation-configurability item 14). This is a new workstream; Stage A is repeated for the new commit before Stage B. *Update 2026-10-09:* such a command now exists, uncommitted, on `feature/org-configurability` (`identity:restore-role-key`; console only, platform administrator, typed confirmation, additive, audited; tests in `RestoreBuiltInRoleKeyTest`). It is not in the validated repair |
| Not supported | Creating or renaming roles by hand in the database, editing the `migrations` table, or going ahead with no protected administrative role. The rehearsal stops (S-06) |
| **Decision** | OPEN · decided by: — · date: — · choice: — · ref: — |

## D4 — `DB_TIMEZONE`

| | |
|---|---|
| Why | The application runs in UTC; MySQL `TIMESTAMP` values are converted using the session time zone. The old release set none, so its sessions used the server's default. If the new release's session offset differs, every stored `TIMESTAMP` reads shifted (PR-02, a release gate) |
| Facts needed | From the source server (IN-03): `@@global.time_zone` and `@@system_time_zone`. `ops:verify-integrity` prints the session offset on its `Database` line; it must equal the source's |
| Options | (a) **Leave `DB_TIMEZONE` unset** and keep the production server's default unchanged. The offsets match as long as the server keeps its setting. (b) **Set `DB_TIMEZONE` explicitly to the source's offset** (for example `+05:30`, if that is what IN-03 shows). The offset then survives a server or host change. Changing to a *different* offset (for example UTC) would need a data conversion; this release does not support it |
| **Decision** | OPEN · decided by: — · date: — · choice: — · ref: — |

## D5 — Production release identity

| | |
|---|---|
| Why | Stage B must rehearse the exact commit that will be deployed, and the deployed source build is not fingerprinted (report §17.4) |
| Options | (a) **Repair line only:** `e3c5ad2` (`d94ebbb` adds only the report). It is `main` (`3e2f2fb`) plus the repair; Stage A validated it. (b) **Repair plus the Platform Commercial UI** (`feature/platform-commercial-ui`, `4703225`): a new release commit has to be made by an approved merge. The full SQLite, MySQL and concurrency regression runs on that commit before Stage B. The UI adds no migration, so the migration path is unchanged |
| Also record | The currently deployed build (IN-04), or UNKNOWN |
| **Decision** | OPEN · decided by: — · date: — · choice: — · ref: — |

## D6 — Maintenance window and rollback authority

| | |
|---|---|
| Why | Production continuation needs downtime, and a named person who can order a restore |
| Inputs from Stage B | `ops:migrate` duration (B-11) and restore duration (B-25) on real data |
| To decide | The window (date, time, length with margin), who carries it out, who communicates with Client #1, and **who may order a restore**. Recovery is a restore of the verified backup (database and storage) and a redeploy of the previous release. Migrations are never rolled back. Also the acceptable recovery point and recovery time (RPO/RTO) |
| **Decision** | OPEN · decided by: — · date: — · choice: — · ref: — |

## D7 — Tenant #1 profile values (`TENANT_ONE_*`)

| | |
|---|---|
| Why | The backfill creates Tenant #1 from these values. **The slug appears in every staff URL** (`/admin/<slug>`) and cannot be changed afterwards. An unset value falls back silently (slug `main`; name from `APP_COMPANY_NAME`/`APP_NAME`; `Asia/Kolkata`, `en`, `INR`, `IN`) |
| To decide | `TENANT_ONE_SLUG`, `TENANT_ONE_NAME`, `TENANT_ONE_LEGAL_NAME`, `TENANT_ONE_TIMEZONE`, `TENANT_ONE_LOCALE`, `TENANT_ONE_CURRENCY`, `TENANT_ONE_COUNTRY`. Handed to the DBA securely (runbook IN-07); the same values are used in the rehearsal and in production |
| **Decision** | OPEN · decided by: — · date: — · choice: — · ref: — |
