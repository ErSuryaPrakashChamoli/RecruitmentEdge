# Programme Phase 6 — Final Acceptance Report and Release Decision

**For:** the founder (release owner), who decides. **Date:** 2026-10-10.

**Release decision:** **NOT APPROVED FOR PRODUCTION.** The programme's code is ready for a staging release candidate, subject to the approvals in §8. Production remains blocked by the P0 items in §6, nearly all of them owner, infrastructure or legal decisions rather than code.

## 1. Source

| Item | Value |
|---|---|
| Programme branch | `feature/saas-control-plane` (local, **not pushed**), worktree `../.re-worktrees/control-plane` |
| Base | `feature/billing-reliability` `874d8ce` (= `feature/platform-commercial-ui` `4703225` + billing G2/G3) |
| Head | see `progress.md` (last entry) |
| Change | 9 commits; about 90 files; 2 additive migrations (`billing_agreements` with one new nullable column on `billing_subscriptions`; `support_cases`) |
| Not included (need a merge approval, PB-001) | The Client #1 migration-82 repair (`b7bdab6`, the current release candidate), `feature/org-configurability` (`06beb9f`), `chore/ci-workflow` (`add9379`) |
| Production, `main`, `production`, the founder's working tree | **Untouched.** No push, merge or deploy |

## 2. Implemented in this programme

| Phase | Delivered |
|---|---|
| 1 | Baseline, branch reconciliation, secret scan (clean), capability matrix, authoritative backlog and decision log |
| 2 | Plan authoring in the panel. Seven platform roles on one capability model. Team management. **Commercial agreements**: negotiated price or discount, contract reference, effective and term dates, renewal, payment terms, second-person approval, amendments that supersede, internal client packages. The negotiated price can no longer be lost on a plan change. Invoice payment terms. Entitlement fixes (escalations, XML feed, override expiry). Accounts dashboard |
| 3 | Support cases from report to verified, versioned fix. **Outbound guard** (staging cannot contact real people; preflight-enforced). Environment architecture and templates. **Demo/QA tenant seeder** (`DemoTenantSeeder`: a team per role, a pipeline story, built through the services; refused in production) |
| 4 | Candidate privacy consent recorded with the notice text. Full i18n, privacy, AI and enterprise assessment with market requirements |
| 5 | MFA-enforcement preflight. Dependency audit. Security assessment. Billing and provider readiness. Production checklist |
| 6 | Operator handbook for every role; this report |

## 3. Test results (executed, on exact commits)

| Commit | Scope | Result |
|---|---|---|
| `fc2ee04` | Plan authoring group; architecture | 66/66; 34/34 |
| `fc83661` | Roles and team (mutation-checked) | 8/8 |
| `c726297` | Agreements (mutation-checked); billing, commercial, platform architecture | 7/7; 16/16. MySQL: migrate, rollback, re-apply, `tenancy:verify` 402/0 |
| `0ac7784` | Broad regression: Platform, Commercial, Billing, IdentityAccess, Tenancy, all Unit, automation, job distribution | **719/726** → 7 failures fixed in `89bbae4` |
| working tree before `c92decf` and `0d26b00` | Every changed and new file, plus the 7 earlier failures | 325/326 → 1 fixed in `0d26b00` (4/4) |
| `0d26b00` | **Full suite**, SQLite, 2 processes (clean worktree at the exact commit) | **2,896 / 2,896 passed**, 49,246 assertions, 15.6 min |
| final commit (content identical to the run) | **MySQL 8.4 concurrency suite**, including 2 new agreement races (scratch database `cp_scratch_concurrency`) | **81 / 81 passed**, 352 assertions |
| final commit (content identical to the run) | Demo tenant seeder; outbound guard with the phone-fragment case | 3/3; 5/5 |

Not executed:
- the MySQL run of the whole (non-concurrency) suite for these commits (the 2026-10-09 run covered the base; this programme ran the migrations, rollback and `tenancy:verify` on MySQL);
- browser or accessibility tests;
- a Docker build;
- a load test;
- a penetration test.

## 4. Known defects (open)

| Id | Defect | Priority |
|---|---|---|
| D-08 | Phone duplicate detection keeps the last 10 digits (foreign numbers can collide) | P1 for non-IN markets |
| D-09 | Interview times have no time zone | P1 cross-time-zone (OD-18) |
| S-04 | Compliance export by a single operator | P1 (PB-012) |
| PB-041 | Filament advisory CVE-2026-104181 (MFA management without reauthentication) | **P1, approval needed** |
| G1 | Partial payments and refunds are not idempotent (CLI only) | P1 (OD-08) |
| D-14 | Acknowledging an operational event is not audited | P3 |

## 5. Security findings

See `phase-5-billing-security-reliability.md` §2.
- No secret is committed anywhere in the history.
- No P0 in code.
- One P1 dependency advisory needs approval (PB-041).
- npm dev-tool findings are P2.

## 6. Release blockers (P0) — owner and infrastructure

| Blocker | Owner | Next action |
|---|---|---|
| Backups and restore drill (INF-05) | Infrastructure / DBA | Choose the backup destination; schedule DB and storage backups; run `backup-restore-verification.md` |
| Hosting, domain, TLS, secrets manager, monitoring (OD-21, INF-01…04) | Founder + infrastructure | Choose a provider; then the CD pipeline (`phase-3-support-release.md` §6) |
| CI enabled (OD-15) | Founder | Approve pushing `chore/ci-workflow` (and this branch) to GitHub |
| Integrate branches (OD-09 / PB-001) | Founder | Approve merging `b7bdab6` (Client #1 repair), `06beb9f`, `add9379` and this branch into one candidate; then a full regression on SQLite, MySQL and concurrency |
| Client #1 Stage B (PB-036) | DBA + Client #1 | IN-01…IN-10, isolation proof, D1–D7 |
| Payment provider (OD-16) | Founder | Needed only for card or online billing. Manual and contract billing work today |
| GST invoices (OD-16) | Founder + tax advisor | Needed before issuing tax invoices in India |
| Retention and erasure (OD-10) | Founder + counsel | Needed before EU/UK customers; strongly advised for DPDP |

## 7. Business-team verification (§D of the programme)

All of the following were verified by automated tests through the same services and pages:
- onboard a tenant;
- assign a package;
- configure approved custom pricing (agreement, second approver);
- change subscriptions safely (agreement amendments; catalog plan change refused under an agreement);
- review invoices and payments, record and refund;
- investigate an issue (support case, Health tab, tenant-approved grant);
- grant and revoke support access;
- monitor onboarding and account health;
- escalate (S1 is a critical platform event);
- review the audit.

**Not verified by a person in a browser.** That is the first UAT step on staging.

## 8. Required approvals (none were assumed)

1. **Merge** the programme branch with the release candidate and the other branches (PB-001), then a full regression.
2. **Push** to GitHub and enable CI (OD-15).
3. **Filament** security upgrade (PB-041) and `npm audit fix` (PB-042): dependency changes.
4. **Staging deployment** of the merged candidate, once hosting exists (OD-21).
5. The owner decisions listed in `decision-log.md` (OD-08, OD-10, OD-16, OD-18, OD-21, OD-22, OD-23).

## 9. Post-launch backlog

`backlog.md`, by priority:
- **P1**: market-specific items (D-08, D-09, PB-012, PB-023, PB-026, PB-027, PB-029, PB-034, PB-040);
- **P2**: product improvements (PB-014, PB-017, PB-025, PB-038, PB-039, PB-042, PB-043);
- **P3**: SSO/SCIM until required (PB-035), PB-037, PB-044.
