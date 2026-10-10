# Programme Backlog (authoritative)

**For:** the founder, engineering and operations.

This is the **single authoritative backlog** of the six-phase programme (from 2026-10-10). Older registers remain as history and are referenced, not copied:
- `docs/backlog.md`
- `docs/post-rms-backlog.md`
- the owner and DBA registers on `docs/release-readiness`

**Priority:**
- **P0**: release blocker;
- **P1**: required for a target market or a contractual commitment;
- **P2**: post-launch improvement;
- **P3**: experimental or unvalidated.

**Status:**
- **Done**: committed with tests;
- **Open**;
- **Blocked**: the blocker is named;
- **Needs approval**: the work is ready, but the action needs authorisation.

| Id | Phase | Item | Priority | Status | Notes / blocker |
|---|---|---|---|---|---|
| PB-001 | 1 | Integrate `feature/org-configurability` (`06beb9f`), `chore/ci-workflow` (`add9379`) and the migration-82 repair (`b7bdab6`) into the development line | P0 | **Needs approval** | A merge (OD-09 keeps them separate for the release). Merge-tree checks and a full regression are needed on the combined commit |
| PB-002 | 1/3 | A durable full-suite runner (CI or a larger machine) | P0 | **Needs approval** | Push the CI workflow (OD-15). This laptop cannot run the full suite in parallel safely |
| PB-003 | 2 | A1 plan authoring and the bootstrap seeder: commit with tests | P1 | **Done** (`fc2ee04`) | 66/66 and 34/34 architecture tests |
| PB-004 | 2 | Platform roles Owner, Sales, Customer Success and Finance, on the existing `PlatformRole`/`PlatformCapability` | P0 for a sales-led team | **Done** (`fc83661`, `89bbae4`) | Decision PD-02. 8/8 tests |
| PB-005 | 2 | Platform team management in the panel; attributed grant and revoke; Owner only; no self-grant; never remove the last Owner | P1 | **Done** (`fc83661`) | Fixes D-10 |
| PB-006 | 2 | Commercial agreements: negotiated price, discount, contract reference, effective and term dates, renewal mode, payment terms; propose, then approve by a second person; never changes the catalog price | P0 for negotiated deals | **Done** (`c726297`) | Fixes D-05. 7/7 tests and 2 MySQL race tests |
| PB-007 | 2 | Approval for sensitive money actions (refund and void above a threshold, immediate cancellation) | P1 | Open | The threshold is an owner decision (OD-22) |
| PB-008 | 2 | Invoice payment terms (`due_at` = issue + terms); "overdue" means past due | P1 | **Done** (`c726297`) | Fixes D-06 |
| PB-009 | 2 | Entitlement enforcement: escalations (D-01), `feed.xml` (D-02), override expiry sweep and audit (D-03), rehire seat (D-04) | P1 | **Done** | D-01, D-02 and D-03 fixed with tests. D-04 is **not a defect**: rehire finds the person through `linkedToEmployee()` (their membership in this tenant), so the create branch is unreachable, and `StaffAccessService::restore` already consumes the seat atomically |
| PB-010 | 2 | Commercial dashboard: renewals and agreement expiries due, overdue invoices, failed payments, usage warnings (≥ 80 %), onboarding status, open support cases | P1 | **Done** (`0d26b00`) | Open support cases are on the platform overview |
| PB-011 | 2 | Two-person rule for granting Owner or Administrator | P1 | Open (deferred) | A two-person rule would lock out a single founder. Grants are attributed, audited and raised as platform events. Enable it once two owners exist |
| PB-012 | 2/5 | Two-person rule (or tenant notice) for compliance exports | P1 | Open | S-04 |
| PB-013 | 5 | Preflight: block production when MFA enforcement is off | P1 | **Done** (`c92decf`) | D-12 |
| PB-014 | 2 | Moving tenants from plan vN to vN+1 in bulk (cohort migration with notice) | P2 | Open | |
| PB-015 | 3 | Support cases: tenant, module, severity, assignee, status, reproduction, diagnostics links, resolution, verification, fix version | P1 | **Done** (`0d26b00`) | 4/4 tests |
| PB-016 | 3 | Outbound guard outside production: mail, SMS and WhatsApp only to an allow-list or the log, unless explicitly enabled | P0 for a staging environment | **Done** (`c92decf`) | PD-07. 5/5 tests |
| PB-017 | 3 | Platform diagnostics: failed-job detail and retry, and queue health in the platform panel | P2 | Open | |
| PB-018 | 3 | Environment architecture and configuration templates (dev, QA, staging, production) | P1 | **Done** (docs) | `phase-3-support-release.md` §1 and `docker/env/*.env.example`. Hosting is still unchosen (OD-21) |
| PB-019 | 3 | Release pipeline (deploy) | P0 | **Blocked** | Hosting and target not established (OD-21). The CI test pipeline exists (PB-002) |
| PB-020 | 4 | Store the candidate privacy consent with its time, source and notice version | P1 (EU/UK/IN DPDP) | **Done** (`c92decf`) | Consent recorded with the notice text and its hash. The legal wording and URL are OD-23 |
| PB-021 | 4 | International phone normalisation (E.164) and duplicate detection | P1 for non-IN markets | Open | D-08. Needs a backfill plan for existing 10-digit numbers |
| PB-022 | 4 | Interview time-zone model | P1 for cross-time-zone hiring | **Blocked** | OD-18. Existing rows hold wall-clock times as UTC, so a fix rewrites Client #1 data |
| PB-023 | 4 | Apply the tenant's time zone, locale and currency to the tenant UI; replace hard-coded ₹ and `Asia/Kolkata` | P1 for non-IN markets | Open | Large, cross-cutting |
| PB-024 | 3 | Synthetic scenario seeder and an internal demo tenant (development and staging only, refused in production) | P1 | **Done** | `DemoTenantSeeder`: owner, manager, two recruiters, an interviewer and a read-only employee (`DEMO_PASSWORD`, reserved `.invalid` domain); 3 requisitions and 7 candidates across early stages; idempotent; refused in production. 3/3 tests |
| PB-025 | 4 | Translation-ready strings (`__()`) across Filament | P2 | Open | About 2,000 strings. Only needed for a non-English market |
| PB-026 | 4 | Retention periods, erasure and anonymisation, legal hold, candidate subject-access export | P0 before EU/UK, P1 for IN (DPDP) | **Blocked** | OD-10 (legal counsel) |
| PB-027 | 4 | AI provenance per message; a candidate AI notice; a jurisdiction review of Talent-Signal-driven automatic holds | P1 for EU/US | Open | The legal review is external |
| PB-028 | 5 | Real payment-provider adapter (checkout, verified webhooks, refunds) | P0 for card or online billing | **Blocked** | Provider choice and sandbox credentials (OD-16). Offline and contract billing work without it |
| PB-029 | 5 | Tax calculation by jurisdiction | P0 for invoicing in IN with GST | **Blocked** | Tax advice (OD-16) |
| PB-030 | 1 | Remove the accidental `s-2026-10-06` file | P3 | **Done** | Removed on the programme branch |
| PB-031 | 5 | Environment guard on `AdminUserSeeder` (default password) | P2 | Open | S-03 |
| PB-032 | 5 | Backups, restore drill, error monitoring, alert routing | P0 | **Blocked** | Infrastructure (INF-04, INF-05, OD-21) |
| PB-033 | 5 | `composer audit` / `npm audit` in CI | P1 | Open | With PB-002 |
| PB-034 | 4 | WCAG 2.2 AA review of the careers site, portal and panels | P1 (public sector, EU) | Open | No automated tooling installed |
| PB-035 | 4 | SSO (OIDC/SAML) and SCIM | P3 until a customer requires it | Open | Not a validated requirement |
| PB-036 | 1 | Client #1 Stage B rehearsal and production migration | P0 for Client #1 | **Blocked** | DBA inputs IN-01…IN-10; owner decisions D1–D7 |
| PB-037 | 2 | Audit acknowledgement of operational events | P3 | Open | D-14 |
| PB-038 | 2 | Platform audit export (CSV) | P2 | Open | |
| PB-039 | 2 | Monthly ↔ annual switch, future-dated prices, scheduled plan changes | P2 | Open | |
| PB-040 | 5 | Invoice line items, PDF, credit notes, seller and bill-to snapshot | P1 for GST invoices | **Blocked** in part | Format depends on tax advice (OD-16) |
| PB-041 | 5 | Upgrade Filament to ≥ 5.8.2: CVE-2026-104181 / GHSA-7m6h-rg42-m449 (medium), MFA management without reauthentication | P1 | **Needs approval** | A dependency change (CLAUDE.md). `composer update filament/filament --with-dependencies`, then the full suite |
| PB-042 | 5 | `npm audit fix` for dev-only `shell-quote` (critical, via `concurrently`) and `source-map-js` (high) | P2 | **Needs approval** | Build tooling only; production dependencies have 0 findings |
| PB-043 | 2 | Entitlement keys for modules sold separately (communications, calendar/Zoom, candidate portal, talent intelligence, incentives, referrals and talent pools, analytics) | P2 | Open | Packaging is a business decision. Enforcement follows the existing registry pattern |
| PB-044 | 5 | Move the Accounts dashboard summary to a scheduled cached job above a few hundred tenants | P3 | Open | Today it evaluates at most 500 tenants per page load |

