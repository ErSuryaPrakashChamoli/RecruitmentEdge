# Programme Phase 1 — Source Integrity and Architecture Baseline

**For:** the founder (release owner), engineering, and whoever continues this programme.
**Date:** 2026-10-10. **Author:** engineering (Claude Code session).

The programme has six phases. This report is Phase 1. The single authoritative backlog is `docs/programme/backlog.md`, and the decision log is `docs/programme/decision-log.md`. Progress is recorded in `docs/programme/progress.md`.

---

## 1. Source baseline

| Item | Finding |
|---|---|
| Repository | `RecruitmentEdge`, 28 local branches, 7 extra worktrees under `../.re-worktrees/` |
| Branch inspected | `feature/platform-commercial-ui` at `4703225`. `origin` has `6aece77`, which is one commit behind it |
| Uncommitted work on that branch | 20 modified files and 3 untracked files, all dated 2026-10-10 11:05–15:13 IST, from an earlier session. Contents: **A1 plan authoring** (create a plan, publish a version, edit, retire), *Customise modules & limits* for one tenant, entitlement descriptions, **PlatformBootstrapSeeder** (first logins of a new install), and a phpunit guard against a cached config. Reviewed; see §3.1 |
| Deleted tracked files | None (`git ls-files --deleted` is empty) |
| Accidentally tracked file | `s-2026-10-06` at the repository root holds pasted `git log --graph` output. It contains no secret. It should be removed in a normal commit (backlog PB-030) |
| Versions (installed, `composer show --direct`) | PHP 8.5.4 (CLI), Composer 2.9.5, Laravel 13.30.1, Filament 5.7.6, Pest 5.1.3, Pint 1.30.5, spatie/laravel-permission 8.3.0. Local MySQL 8.4.11 |
| Schema | 179 migrations. Migration 82 differs between `main` (original) and `validation/client-1-migration` (repaired) |
| Tests | 373 test files (Feature, Unit, Concurrency) |
| Programme base | New local branch **`feature/saas-control-plane`**, in worktree `../.re-worktrees/control-plane`, started from `feature/billing-reliability` (`874d8ce`), with the uncommitted A1 work applied on top through a 3-way patch (decision PD-01). The original working tree is left untouched, including its uncommitted changes |

## 2. Branch reconciliation

| Branch | Base | Tip | State | Disposition in this programme |
|---|---|---|---|---|
| `main` = `test` = `feature/oct_8_merge_branch` | — | `3e2f2fb` | SaaS-1…7, 179 migrations, **original (broken for Client #1) migration 82** | Common parent |
| `validation/client-1-migration` | `3e2f2fb` | `b7bdab6` | **The release candidate (owner decision D5, Option A)**: the migration-82 repair plus documents | Unchanged. Remains the only release candidate. Stage B is blocked on the DBA |
| `production` | `3e2f2fb` | `e3c5ad2` | Pushed repair commit (code identical to `b7bdab6`) | Unchanged |
| `feature/platform-commercial-ui` | `3e2f2fb` | `4703225` (+ uncommitted A1) | Platform commercial UI | Carried into `feature/saas-control-plane` |
| `feature/billing-reliability` | `4703225` | `874d8ce` | Billing G2/G3 fixes | **Programme base** (a direct descendant of the UI branch) |
| `feature/org-configurability` | `3e2f2fb` | `06beb9f` | Eight organisation and identity fixes | Integrate by an authorised merge (backlog PB-001) |
| `chore/ci-workflow` | `3e2f2fb` | `add9379` | `.github/workflows/tests.yml`, never run | Integrate by an authorised merge (PB-001); enabling it needs a push (OD-15) |
| `docs/release-readiness` | `3e2f2fb` | `7d555a2` | Release status, decision registers, data-protection and international audits | Reference; superseded by `docs/programme/*` for programme scope |
| `feature/production-readiness`, `feature/saas-*` | older | — | Already contained in `main` | Historical |
| `hotfix/filament-delete-authorization`, `hotfix/p810-production-authorization` | `9cba8e3` (the old production line) | — | Security hotfixes for the pre-SaaS line | Already superseded in `main` by SaaS hardening (checked in the earlier release work) |
| `feature/sep_21_demo` | old | — | A demo seeder from before multi-tenancy | Reference for the demo tenant (PB-024); not mergeable as is |

**The release scope is unchanged.** This programme's branch is a development line. Combining it with `b7bdab6` and with the organisation and CI branches is a merge that needs the release owner's authorisation and a fresh full regression (owner decision OD-09).

## 3. Architecture and defect assessment

The architecture is sound and should be kept:
- a shared-database multi-tenant model with `TenantContext`, tenant-scoped models, tenancy architecture tests and `tenancy:verify`;
- a separate platform panel with server-side capability checks;
- service-layer business logic with audited, append-only `audit_logs`;
- commercial state on SaaS-3, billing on SaaS-4 (provider-neutral, integer minor units), operations on SaaS-7.

**Nothing needs to be rebuilt.** The gaps are completions on top of the existing services.

### 3.1 Review of the uncommitted A1 work

The code is correct:
- *Customise* applies the whole entitlement set in one transaction under a tenant row lock; a value equal to the plan removes the override;
- published versions stay immutable; publishing an identical set is refused;
- `sync()` no longer overwrites a plan's name, description or status edited in the panel;
- validation is shared in `PlanCatalog::isValid` (a limit is capped at the column's unsigned 32-bit maximum);
- the bootstrap seeder never sets a default password and never re-provisions an existing tenant.

Test results are in §6.

### 3.2 Defects found (all are in the backlog)

| Id | Defect | Evidence | Severity |
|---|---|---|---|
| D-01 | Automation **escalations keep running after a downgrade** removes `automation.rules` | `EscalationService::processDue/process` have no entitlement check; `ProcessAutomationQueue` calls them after the gated engine | Medium (commercial leakage, unwanted notifications) |
| D-02 | The careers **`feed.xml` bypasses `distribution.job_boards`** | `CareerSiteController::feed` serves every live posting with no check | Medium |
| D-03 | **Override expiry is silent**: no sweep, audit or notice; expired rows stay `is_current` | `EntitlementService` evaluates `ends_at` only at read time | Low–Medium |
| D-04 | ~~A rehire seat bypasses the atomic seat check~~ **Withdrawn after verification:** the create branch is unreachable from rehire, which finds an existing membership; `StaffAccessService::restore` consumes the seat | `IdentityProvisioningService::joinCurrentTenant`, `User::linkedToEmployee` | None |
| D-05 | A **negotiated (contract) price is lost on any plan change** | `SubscriptionService::changePlan` overwrites `amount_minor` with the catalog price | High for a sales-led business |
| D-06 | **The invoice due date equals the issue date**, so the "overdue" filter matches every open invoice | `InvoiceService` sets `due_at = issued_at` | Medium |
| D-07 | **The candidate privacy consent is validated but never stored** | `CareerSiteController.php:64` drops `privacy_consent`; the API intake does the same | High where consent is the lawful basis |
| D-08 | **Phone duplicate detection keeps only the last 10 digits**, so different foreign numbers can collide | `CandidateIdentityNormalizer` | Medium for international markets |
| D-09 | Interview times have **no time zone**; manual times are stored as UTC wall-clock | PM-01; open owner decision OD-18 | High for cross-time-zone interviews |
| D-10 | **Operator role changes are unattributed** (actor kind `console`) and CLI-only | `PlatformAccess::grant/revoke` take no operator | Medium |
| D-11 | Console commands pass a `null` operator, which the commercial gate allows | `PlatformOperatorGate::assert(null)` | Accepted design (shell access = platform authority); documented |
| D-12 | Platform MFA follows the global `IDENTITY_MFA_ENFORCE`, and preflight does not check it | `PlatformPanelProvider`, `ProductionPreflight` | Medium |
| D-13 | **Nothing stops a staging install from emailing, texting or WhatsApp-ing real people** | No outbound guard; preflight treats the `log` mailer as a staging warning only | High for safe testing (Phase 3) |
| D-14 | Acknowledging an operational event is not audited | `OperationalEvents.php:74-79` | Low |

## 4. Security findings

| Id | Finding | Status |
|---|---|---|
| S-01 | **No secret is committed.** `.env` was never tracked. A scan of all history (all branches) for APP_KEY values, live Stripe/Razorpay/AWS/Google/Slack/AI keys, private keys and passwords in env files found only placeholders: `null` in `.env.example`, and masked mentions in two security documents. No archive, dump or backup file is in the working tree | Verified 2026-10-10. **No rotation needed.** `APP_KEY` was not touched |
| S-02 | `docker-compose.yml` falls back to a 6-character default `DB_PASSWORD`. Preflight blocks it in production (`db_password` check) | Known (P810-OP-14, Low) |
| S-03 | `AdminUserSeeder` creates a CHRO with the password `password` and no environment guard. It runs only through `DatabaseSeeder` (development) | Low. Add an environment guard (PB-031) |
| S-04 | A **compliance export** (every tenant table, including candidates) is done by **one** Compliance operator, with no tenant notice and no second person. Every download is audited | Medium. Two-person rule (PB-012) |
| S-05 | **No two-person rule on commercial money actions** (refund, void, immediate cancel) or on granting a platform role | Medium. Approvals (PB-007, PB-011) |
| S-06 | Platform MFA can be switched off globally (D-12) | Medium (PB-013) |
| S-07 | Audit immutability in the database is optional (`audit:protect install` by a DBA, G-04) | Open owner/DBA action |
| S-08 | Tenant isolation, support access (tenant-approved, scoped, timed, audited, no sign-in-as), webhook HMAC with a replay window, API credential hashing, session revocation, private-file authorisation | Implemented in SaaS-1…7 with tests. **Not re-run in full today** (see §6) |
| S-09 | Dependency vulnerabilities | `composer audit` / `npm audit` are not wired anywhere. Run in Phase 5 |

## 5. Capability matrix

Legend:
- **IMPL**: implemented and tested;
- **PART**: partially implemented;
- **MISS**: missing;
- **DEF**: defective;
- **NV**: implemented but not verified;
- **BLK**: blocked by a decision or infrastructure.

| Area | Capability | Status | Evidence / blocker |
|---|---|---|---|
| Tenancy | Tenant isolation, tenant context, isolation tests | IMPL | SaaS-1; full suite 2,807/2,807 on 2026-10-09 (`b7bdab6`) |
| Identity | Staff auth, MFA (TOTP), role-based MFA, session revocation | IMPL | SaaS-2, Phase 8.8 |
| Identity | SSO (SAML/OIDC), SCIM | MISS | No validated customer requirement yet (P3 until one exists) |
| Recruitment | Requisition → candidate → application → interview → offer → joining → employee | IMPL | Phases 4–8.10 |
| Platform | Tenant list, detail, provisioning wizard, owner invitation, lifecycle | IMPL | SaaS-5, commercial UI |
| Platform | Executive dashboard | PART | Counts only; no renewals, contract expiries, usage warnings, onboarding |
| Platform | Platform roles: Owner, Admin, Sales, CS, Support, Finance, Compliance | PART | 3 of 7 (Administrator, Support, Compliance) |
| Platform | Platform team management in the panel | MISS | CLI only, unattributed (D-10) |
| Platform | Platform audit viewer / export | IMPL / MISS | Viewer exists; no export |
| Commercial | Plans, immutable versions, offered/internal/retired | IMPL | A1 completes authoring (§3.1) |
| Commercial | Monthly and annual catalog prices, price history | IMPL | `billing_prices`; future-dated prices MISS |
| Commercial | Tenant-specific negotiated price | DEF | Contract amount only, lost on plan change (D-05) |
| Commercial | Discounts with approval | MISS | `discount_minor` always 0 |
| Commercial | Fixed-term agreements (reference, effective dates, term end, renewal mode) | PART | `contract_reference` only; starts now, renews forever |
| Commercial | Trials, renewal, scheduled cancellation, suspension/reactivation | IMPL | SaaS-4 |
| Commercial | Upgrade/downgrade with effective-date rules | PART | Immediate; next-period price; no interval switch |
| Commercial | Commercial approvals (two-person) | MISS | Deletion only |
| Billing | Invoices: numbering, immutability, per-record currency | IMPL | |
| Billing | Invoices: line items, tax, payment terms, PDF, credit notes | MISS / DEF | D-06 |
| Billing | Offline payments, whole-balance payment and refund under locks | IMPL | G2/G3 on `874d8ce` |
| Billing | Idempotent partial payments and refund history | BLK | G1 needs the migration in OD-08 |
| Billing | Real payment provider (checkout, webhooks, refunds) | BLK | Provider not chosen (OD-16); only the fake adapter exists |
| Billing | Tax calculation | BLK | Tax advice and markets (OD-16) |
| Entitlements | Central registry with types, defaults, descriptions | IMPL | 8 keys |
| Entitlements | Enforcement in UI, service, API and jobs for the 8 keys | PART | D-01…D-04 |
| Entitlements | Temporary overrides with expiry, audit | PART | Expiry silent (D-03) |
| Entitlements | Usage visibility and early warnings | PART | Only at or over the limit |
| Support | Tenant-approved, scoped, timed support grants; read-only workspace | IMPL | SaaS-5 |
| Support | Support cases (severity, assignment, reproduction, resolution, fix version) | MISS | |
| Support | Failed-job and log diagnostics in the platform panel | PART | Counts only |
| Release | CI workflow | NV | On `chore/ci-workflow`, never executed (no push, OD-15) |
| Release | Environment separation: staging outbound guard, sandbox/live billing | MISS | D-13; there is no provider at all |
| Release | Docker image / compose stack | NV | Never built (Docker not installed here) |
| Release | Backups and restore drills | BLK | Infrastructure (INF-05) |
| Release | Error monitoring | BLK | Vendor decision (OD-21) |
| Release | Synthetic fixtures; demo tenant | PART | 77 factories, test "worlds"; no demo or scenario seeder on the main line |
| i18n | Translation-ready UI | MISS | 2 `__()` calls in 467 Filament files |
| i18n | Tenant time zone, locale and currency applied at runtime | MISS | Stored, never applied; ₹ and `Asia/Kolkata` hard-coded |
| i18n | Interview time zones | DEF / BLK | D-09; OD-18 |
| i18n | International phone numbers | DEF | D-08 |
| Currency | Integer minor units, per-record currency, no FX mixing | IMPL | `Money` |
| Currency | Reporting currency | MISS | Per-currency totals only |
| Privacy | Retention, erasure, legal hold | BLK | OD-10 (legal counsel) |
| Privacy | Consent record | DEF | D-07 |
| Privacy | Candidate data export (subject access) | MISS | |
| Privacy | Tenant export and deletion | IMPL | Compliance export; purge with a two-person approval |
| AI | Entitlement gate, human approval for write actions, redaction, audit | IMPL | Phase 8.1 |
| AI | Provenance per output | PART | Usage log holds the provider and model, not the message |
| AI | Automated screening risk | NV | Talent Signal can drive automatic holds through automation rules; needs a jurisdiction review before EU/US use |
| Accessibility | WCAG 2.2 AA | NV | No tests; minimal ARIA |
| Client #1 | Migration repair Stage B | BLK | DBA inputs IN-01…IN-10, isolation proof, owner decisions D1–D7 |

## 6. Test baseline

**Environment constraints today:**
- 15 GB of RAM, about 2 GB available, swap fully used;
- a load average of about 6 from other work on the machine;
- tests take about 10 s each on one core (each test builds a full tenant world).

A full suite (about 2,800 tests) would take several hours, and parallel runs need about 3.5 GB (an OOM risk recorded on 2026-10-08). The full suite was therefore **not** re-run today. The latest full evidence is from 2026-10-09 (table below). Today's runs are targeted, memory-capped, single-process, in the programme worktree, with no config cache.

| When | Commit | Scope | Result |
|---|---|---|---|
| 2026-10-09 | `b7bdab6` (release candidate) | Full suite, SQLite / MySQL 8.4 / concurrency | 2,807/2,807; 2,806 + 1 skip; 74/74 |
| 2026-10-09 | `874d8ce` (billing) | Billing, Platform, Commercial groups; billing and platform race tests | 269/269; 15/15 |
| 2026-10-09 | `4703225` + race test (UI branch) | Full suite | SQLite 2,834/2,834; MySQL 2,833 + 1 skip; concurrency 76/76 |
| 2026-10-10 | `874d8ce` + A1, committed as `fc2ee04` | A1 files: PlanCatalog, EntitlementEvaluation, PlatformCommercialActions, PlatformCommercialViews, PlatformBootstrapSeeder | **66/66** (711 assertions, 920 s, about 14 s per test) |
| 2026-10-10 | same | Billing, Commercial, Platform, Identity (×2) and Tenancy architecture tests | **34/34** (24,586 assertions) |

**Code quality:**
- Pint: run on changed files before each commit.
- Larastan: not installed (the owner declined it on 2026-10-09; OD-15).
- `composer audit`: Phase 5.

## 7. Exit criteria

| Criterion | Met? |
|---|---|
| Authoritative source identified | **Yes.** The release candidate is `b7bdab6` (unchanged); the programme development line is `feature/saas-control-plane` |
| Outstanding defects understood | **Yes** (§3.2, §4), with a prioritised backlog |
| Reproducible baseline | **Yes, with a recorded limit.** Targeted tests run reproducibly in an isolated worktree. A full-suite re-run is limited by this machine's memory, so CI (OD-15) or a larger runner is the durable answer (PB-002) |
| Environmental blockers documented | **Yes** (§6; `backlog.md` *Blocked*) |
