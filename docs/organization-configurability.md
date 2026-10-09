# Organisation Configurability — targeted fixes

**For:** engineering, the release owner, and whoever implements a customer's organisation structure.

**Branch:** `feature/org-configurability`, from `3e2f2fb` (`main`). The work is **uncommitted** in the worktree `.re-worktrees/org`; commits were not authorised.

**Status: PARTIALLY COMPLETE.** The proven, migration-free defects are fixed and tested. The items in §3 need an owner decision or a migration.

**Source of the findings:** `docs/organization-hierarchy-configurability-audit.md` (§1.4, §4.2, §13).

## 1. Fixed

| # | Audit ref | Defect | Change | Proof it was broken | Tests |
|---|---|---|---|---|---|
| 1 | §13 #1, §4.2.1 | Automation `role:*` escalation targets matched the **editable role name**. Renaming `vp_hr` broke every `role:vp_hr` escalation, and a custom role that took the old name received them | `RecipientResolver` matches the role's immutable **key** in the already loaded roles | New test failed on the old code: the escalation reached employee 3 (a look-alike `vp_hr` role) instead of employee 2 | `AutomationEscalationTest` "role targets follow the immutable role key…" |
| 2 | §4.2.2 | When every action of a run failed, its escalation was never scheduled. A notify that reached nobody silenced the whole chain | `AutomationEngine::perform` schedules the escalation whenever the actions ran (stop conditions are still re-checked when each step is due); `schedule()` is idempotent per step | Old code: no escalation row | `AutomationEscalationTest` "a run whose actions all failed…" |
| 3 | (new, found in review) | A rule with an **escalate-now** action never scheduled its configured escalation steps: the escalate-now row (step 100+) made `escalations()->doesntExist()` false | Same change as 2 | Old code: no step-1 row | `AutomationEscalationTest` "an escalate-now action does not stop…" |
| 4 | §1.4.4, Client #1 PB-7 | `identity:audit` compared only direct (depth-1) links. Missing self links, missing or wrong deeper links, and loops went unreported | New `HierarchyClosure` computes the expected closure from `reports_to_id`. `identity:audit` reports `closure_missing_links`, `closure_wrong_links` and `hierarchy_loop` (ERROR, read-only) and names the existing repair. `ProductionBaselineSeeder::repairHierarchy` now uses the same calculation, with unchanged behaviour | 3 of 4 new tests failed on the old code | `IdentityAuditHierarchyTest` (4), `ProductionBaselineSeederTest` unchanged and passing |
| 5 | §1.4.1 | **Concurrent reporting-line moves could close a loop** when the move ran inside a longer transaction (the employee form): the cycle check and closure maintenance read an old REPEATABLE READ snapshot | `HierarchyIntegrityService::place` locks the tenant row first (one reporting-line change at a time per tenant), decides on the locked rows, and checks the cycle with a locking read. `EmployeeObserver` reads the closure with locking reads | **Proven on MySQL:** the second move waited, then committed a loop x1→y2→y1→x2→x1. A plain move was safe only because the four employees' ids were adjacent, so their index locks overlapped (the contender waited on `employees.employees_tenant_idx`) | `tests/Concurrency/HierarchyRaceTest.php` (2). The plain-move case passed before and after |
| 6 | §1.4.2 | The "Reports To" picker preloaded at most 500 people by first name; anyone past that could not be chosen | Server-side search over every assignable manager (each word against first name, last name or employee code; 50 results), with the same scope rules. `HierarchyIntegrityService` still re-checks on save | Old code: an employee past the 500 was not found | `HierarchyIntegrityTest` "the Reports To picker…" |
| 7 | §1.4.6 | The org chart header said "CHRO → VP HR → Manager → Assistant Manager → Recruiter" for every customer | The header describes the organisation shown, for example "3 people in 2 reporting lines, up to 2 levels deep" | Old code showed the fixed chain | `OrganizationHierarchyTest` "the org chart header describes…" |
| 8 | Client #1 D3 (b) | A built-in role renamed before keys existed comes through the upgrade with no key, no protection, and (for CHRO) 34 of 78 permissions. There was no supported way to fix it | `php artisan identity:restore-role-key {tenant} {role} {key} --confirm=<current name> --operator=<platform admin> --reason=…`. `TenantRoleKeyService` (platform: authorise, attribute) calls `RoleAssignmentService::restoreBuiltInRoleKey` (the only role writer). Only the six built-in keys; only a role with no key; only a key no other role holds. Additive: CHRO gets every permission; another key gets the Phase 4–8.5 grants the migrations made by name. An administrator's earlier revocation stays revoked. Audited `role_key_restored`. **Console only:** never offered in the panel, because the chro key carries every permission | New capability | `RestoreBuiltInRoleKeyTest` (3), mutation-checked: removing the operator authorisation fails the refusal test |

## 2. Test results

On the uncommitted worktree state, 2026-10-09:

| Run | Result |
|---|---|
| SQLite: automation files (`AutomationEscalationTest`, `AutomationEngineTest`, `AutomationExecutionAuthorityTest`, `AutomationRuleServiceTest`, `AutomationUiTest`) | 95 / 95 pass |
| SQLite: identity audit, repair seeder, access review, hierarchy, tenancy architecture | 40 / 40 pass |
| SQLite: restore key, `tests/Unit/Identity`, `tests/Unit/Platform`, authority guardrails, tenancy architecture | 45 / 45 pass |
| SQLite: org chart | 7 / 7 pass |
| SQLite: hierarchy, referral, upload hardening, separation tests (picker and employee form) | 49 / 49 pass |
| MySQL races: `HierarchyRaceTest` + `IdentityRaceTest` (`rel_org_concurrency`) | 9 / 9 pass. Before the fix: `HierarchyRaceTest` 1 of 2 failed (loop created) |
| Full suites | see `docs/release/master-release-status.md` |

## 3. Not done — needs a decision or a migration

| Item | Why it is not a code fix here |
|---|---|
| Keys for roles created in the UI (§13 #5) | Product and security decision. `AuthorityGuardrailsTest` deliberately asserts that a UI-created role named "chro" gets **no** key, so it can never impersonate the protected role. A key scheme for custom roles (for example a reserved prefix) must be decided first |
| Escalation to custom roles and beyond two levels (§13 #2) | Product decision: which roles can be targets, and the maximum depth. `levels_up:1..5` already works for notify and owner targets; escalation allows only `levels_up:2` |
| Five fixed requisition manager fields (§13 #3) | Data-model change (likely a migration and backfill). Stop-and-report gate. Proposal: a `requisition_stakeholders` table (requisition, employee, responsibility) replacing the five columns over two releases |
| One "responsible manager" rule (§4.2.3) | The three paths disagree (`manager ?? hiringManager`, `manager`, `manager ?? createdBy`). Unifying them changes who is notified, which is a product decision about the order |
| Dry-run preview of notify/owner recipients (§4.2.4), `template_key` on edited or copied rules (§4.2.5) | Small, migration-free; not done in this run |
| Audit of **refused** reporting-line moves (§1.4.5) | Refusals inside the employee form's outer transaction would be rolled back. Needs the "audit after rollback" pattern (`AuthorityGuard::protecting`). Not done in this run |
| Self-approval exemption and MFA role lists configurable (§13 #6, #9) | Product and security decision |
| Base role `employee` deletable (§13 #8) | Product decision: protect it, or allow tenants without a base role |

## 4. Effect on Client #1

- **None of this is in the validated repair** (`validation/client-1-migration`). It adds **no migration**.
- If it is released to Client #1, the Stage A regression must be re-run on the combined commit.
- `identity:restore-role-key` is the engineering route for decision D3 (b). It is run only on the owner's recorded decision, after Stage B shows that the role was renamed (diagnostic C1.3).
- The deeper closure check gives Stage B a complete hierarchy-integrity signal (runbook 6.5).
