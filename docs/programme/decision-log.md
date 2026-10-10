# Programme Decision Log

**For:** the founder and engineering.

This log has two sections:
- **PD-**: decisions taken by engineering within the established architecture. They are routine technical decisions, recorded so they can be reviewed.
- **Open owner decisions**: they stay with the founder (business, legal, security or irreversible). The full earlier register is `docs/release/owner-decision-register.md` on `docs/release-readiness`.

## Engineering decisions (PD)

| Id | Date | Decision | Why | Reversible? |
|---|---|---|---|---|
| PD-01 | 2026-10-10 | Programme work happens on a new local branch, `feature/saas-control-plane`, in its own worktree. It starts from `feature/billing-reliability` (`874d8ce`) with the uncommitted A1 work applied. The original working tree and its uncommitted changes are left as they were | `874d8ce` descends directly from the UI branch, so no merge is needed. A separate worktree protects the founder's tree from branch switches. Release decision D5 (Option A) is unaffected | Yes (local branch) |
| PD-02 | 2026-10-10 | The seven platform roles are added to the **existing** `PlatformRole` and `PlatformCapability`, not to a second role system:<br>• **Owner**: everything, plus team management.<br>• **Administrator**: unchanged.<br>• **Sales**: view tenants and commercials, provision tenants, propose agreements.<br>• **Customer Success**: view, provision, extend trials, see onboarding.<br>• **Support**: unchanged.<br>• **Finance**: view commercials, record payments, refunds and voids, approve agreements.<br>• **Compliance**: unchanged.<br>`PlatformOperatorGate` checks a capability instead of the Administrator role | One authorisation model. Administrator keeps every current power, so nothing regresses. Commercial permissions grant nothing inside a tenant, so they stay separate from candidate data | Yes (enum cases; `platform_operators.role` is a string column) |
| PD-03 | 2026-10-10 | A negotiated deal is a **commercial agreement**, a new record per tenant with:<br>• price, discount, contract reference, effective and term dates, renewal mode and payment terms;<br>• status: proposed, then approved by another person, then active, and finally superseded, expired or terminated.<br>An active agreement's terms never change: an amendment is a new agreement that supersedes it. The subscription takes its amount from the active agreement, and a plan change keeps it. The catalog price is never modified | Separates plan, price, agreement and subscription. Keeps historical invoices intact (each invoice already snapshots its amount). Fixes D-05 | Additive migration (new table, nullable foreign key) |
| PD-04 | 2026-10-10 | **No speculative payment-provider adapter.** It waits for the provider choice and sandbox credentials (OD-16) | An adapter that was never run against a real sandbox would be unverified code on the money path. Offline and contract billing are fully supported meanwhile | — |
| PD-05 | 2026-10-10 | The interview time-zone fix (PB-022) waits for OD-18 | Existing interview rows store wall-clock times as UTC. Any fix rewrites Client #1 data, which is an owner decision | — |
| PD-06 | 2026-10-10 | The full suite is not re-run on this laptop. Targeted groups run single-process, memory-capped, in the programme worktree. The full regression belongs to CI or a larger runner (PB-002) | About 2 GB of free RAM and full swap; an OOM incident killed the editor on 2026-10-08 | — |
| PD-07 | 2026-10-10 | The outbound guard (PB-016) is on by default outside production. Mail goes only to an allow-list (or is redirected to a catch address). SMS and WhatsApp are suppressed unless explicitly allowed | Staging must never contact real candidates by default | Yes (configuration) |
| PD-08 | 2026-10-10 | Support cases are audited like the other platform records about a tenant: in that tenant's stream, which its administrators can read, and in the platform audit. The form says so | It keeps the SaaS-5 transparency convention (support access and compliance exports work the same way). Internal notes must therefore be written for the customer | Yes |
| PD-09 | 2026-10-10 | Billing services ask `PlatformOperatorGate` by intention (`assertCommercial`, `assertBilling`, `assertProposal`, `assertApproval`) and never name a platform capability | The tenant-plane architecture rule (platform roles never grant tenant access) found it in regression | Yes |
| PD-10 | 2026-10-10 | D-04 (rehire seat) withdrawn after verification, with no code change | The path cannot create a membership; `restore()` already consumes the seat atomically. Adding unreachable code would hide that | — |
| PD-11 | 2026-10-10 | The candidate privacy consent is recorded in the append-only audit (`candidate_privacy_consent`, notice text and its sha256), not in a new table | No migration. The audit is the strongest evidence store and is kept on tenant purge. A dedicated table can follow if OD-10 requires querying consent per candidate | Yes |
| PD-12 | 2026-10-10 | The demo/QA tenant is built through the product's own services (provisioning, invitations, `RequisitionService`, `StageTransitionService`), never Faker, and is refused in production | Staging images ship without dev packages; going through the services keeps the demo data valid against every rule | Yes |

## Open owner decisions that block programme items

| Id | Decision | Blocks |
|---|---|---|
| OD-08 | Billing Reliability tables (idempotent partial payments and refund history) | G1 |
| OD-09 | Merging the separate branches into a release | PB-001 |
| OD-10 | Retention periods, erasure, legal hold, target jurisdictions (with counsel) | PB-026 |
| OD-15 | Push and enable CI; add Larastan | PB-002, PB-033 |
| OD-16 | Payment provider, tax registration and invoice format, refund policy | PB-028, PB-029, PB-040 |
| OD-18 | Interview time-zone model | PB-022 |
| OD-21 | Hosting, backups, RPO/RTO, secrets manager, monitoring vendor, domain and TLS | PB-019, PB-032 |
| OD-22 (new) | The refund or void amount above which a second approver is required, and whether the founder alone may approve | PB-007 |
| OD-23 (new) | The candidate privacy notice text and its URL per tenant (the legal content) | PB-020 (the record is built; the wording is legal) |
| D1–D7 | Client #1 Stage B inputs | PB-036 |
