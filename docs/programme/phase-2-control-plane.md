# Programme Phase 2 — SaaS Control Plane and Commercial Flexibility

**For:** the founder, the business team who run the platform portal (`/platform`), and engineering.
**Branch:** `feature/saas-control-plane` (local). **Date:** 2026-10-10.

## 1. What the business team can now do in the portal

| Task | Where | Who (role) |
|---|---|---|
| Create a tenant (it invites its owner) | Tenants → Create tenant | Owner, Administrator, Sales, Customer Success |
| Extend a trial | Tenant → Lifecycle → Extend trial | Owner, Administrator, Sales, Customer Success |
| Suspend, reactivate or cancel a tenant | Tenant → Lifecycle | Owner, Administrator |
| Create a plan, publish a new version, retire a version | Commercial → Plan catalog | Owner, Administrator |
| Set a catalog price (monthly or annual) | Plan catalog → Set price | Owner, Administrator |
| Give one customer extra modules or limits | Tenant → Commercial → Customise modules & limits | Owner, Administrator |
| Agree a negotiated price, discount and term | Commercial → Agreements → Propose | Owner, Administrator, Sales |
| Approve or reject that agreement | Commercial → Agreements | Owner, Administrator, Finance (never the proposer) |
| Subscribe, change plan, cancel a subscription | Tenant → Billing | Owner, Administrator |
| Record a payment, refund, void an invoice | Commercial → Invoices / Payments | Owner, Administrator, Finance |
| See invoices, payments, subscriptions, plans | Commercial | Owner, Administrator, Sales, Customer Success, Finance |
| Add staff and grant or revoke their platform roles | Settings → Platform team | Owner |
| Work support cases | Support → Support cases | Owner, Administrator, Support, Customer Success |
| See accounts needing action | Dashboard → Accounts | everyone with commercial view |

No routine commercial operation needs a database change or a developer.

## 2. Platform permission matrix

A platform role never opens a tenant and never shows candidate data. A tenant's data is reached only through a time-limited support grant **that the tenant approves**.

| Capability | Owner | Admin | Sales | Cust. success | Support | Finance | Compliance |
|---|---|---|---|---|---|---|---|
| View tenants | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Manage tenants (lifecycle, ownership, overrides) | ✔ | ✔ | | | | | |
| Onboard (create tenant, extend trial) | ✔ | ✔ | ✔ | ✔ | | | |
| View commercials | ✔ | ✔ | ✔ | ✔ | | ✔ | |
| Manage catalog, prices, subscriptions | ✔ | ✔ | | | | | |
| Money (payments, refunds, voids) | ✔ | ✔ | | | | ✔ | |
| Propose agreements | ✔ | ✔ | ✔ | | | | |
| Approve agreements | ✔ | ✔ | | | | ✔ | |
| Support cases | ✔ | ✔ | | ✔ | ✔ | | |
| Request support access to a tenant | | | | | ✔ | | |
| Compliance exports | | | | | | | ✔ |
| Platform audit | ✔ | ✔ | | | | ✔ | ✔ |
| Operations view | ✔ | ✔ | | ✔ | ✔ | | |
| Tenant deletion | ✔ | ✔ | | | | | ✔ |
| Platform team | ✔ | | | | | | |

**Rules:**
- the definition lives in one place (`PlatformCapability::rolesGranting`);
- every service re-checks the capability, whatever the page shows;
- operators must use MFA;
- nobody changes their own platform roles;
- the last owner cannot be removed;
- the first install's administrator is also its owner (`PlatformBootstrapSeeder`).

## 3. Commercial model

| Concept | Record | Rule |
|---|---|---|
| Plan | `plans` | Offered, internal (one client's package) or retired |
| Plan version | `plan_versions` + `plan_entitlements` | **Immutable once published.** A change is a new version. Tenants stay on their version until moved (grandfathering) |
| Entitlements | the registry (`App\Enums\Entitlement`) | 8 keys: 4 modules, 2 limits, API and webhooks. Missing means denied, never unlimited |
| Price | `billing_prices` | Per version, currency and interval (month or year). Never edited: a new price replaces the old one going forward |
| Commercial agreement | `billing_agreements` (**new**) | One customer's negotiated amount (or a discount off the list price), contract reference, start date, optional term end, renewal (auto-renew or expire), payment terms, notice. Proposed, then approved by a second person, then active. Terms never change: an amendment supersedes it |
| Subscription | `billing_subscriptions` | At most one live per tenant. Snapshots its amount. Bills the agreement in force, if any |
| Invoice | `billing_invoices` | Numbered at issue, immutable. Due after the agreement's payment terms (else `BILLING_PAYMENT_TERMS_DAYS`, default 0) |
| Payment | `billing_payments` | Offline payments and refunds are recorded under locks. Provider collection waits for a provider (Phase 5) |
| Usage | live counts | Active requisitions; active staff seats |

**Pricing and subscription rules:**
1. A negotiated price never changes the catalog price, and never rewrites an issued invoice.
2. An agreement starts on its start date (today or later; never backdated). `billing:sweep` puts it in force.
3. Applying an agreement to an existing subscription:
   - what the tenant may use changes at once;
   - the new amount is billed **from the next billing period**;
   - nothing is prorated.
4. While an agreement is in force, a catalog plan change is refused. Change the deal with an amendment.
5. At the term end:
   - *auto-renew* keeps the same terms;
   - *expire* ends the agreement and cancels the subscription at the end of its paid period.
6. An agreement's currency and interval must match the live subscription. To switch, for example from monthly to annual, end the subscription first.
7. A subscription paid through a payment provider cannot take an agreement; there is no provider yet.
8. An internal (client-specific) plan can be sold only through an approved agreement.
8a. An agreement that comes into force during a running trial:
    - gives the tenant its package at once;
    - starts billing when the trial ends (the trial is honoured, as for any contract).
9. Upgrade or downgrade by catalog price, without an agreement:
   - access changes immediately;
   - the new price applies from the next period;
   - no proration.
10. Trials can be extended. Scheduled cancellation runs at period end. A suspension caused by billing lifts on payment; a manual suspension never lifts automatically.

**Catalog pricing rules** (`PriceCatalogService::ineligibility`, shared by the service and the page):
- A catalog price can be published for a **published version of an offered plan**, in any configured currency (`billing.currencies`, with its own decimals) and interval (month, year).
- Internal plans are priced per customer, through an agreement.
- Retired versions and retired plans take no new price.
- Republishing the amount in force is a no-op. Publishing a new amount retires the old price (kept, with its end date).
- Existing subscriptions and issued invoices keep their snapshot.
- Zero is a free plan; a negative amount or extra decimals are refused.

**Plan deletion** (`PlanCatalogService::delete`, reasons from `PlanUsage`):
- **Deletable:** a plan never priced, never assigned to a tenant (now or before), never subscribed, invoiced or named in an agreement, not named by a tenant still being provisioned, and not in the code catalog.
- **Procedure:** checked again inside the transaction with locking reads. The RESTRICT foreign keys refuse a concurrent reference, so the deletion rolls back whole. The audit keeps the plan's snapshot. Owners and administrators only; the code is typed to confirm.

**Tenant lifecycle:** provisioning → trial or active → past due → suspended → cancelled → deletion pending → deleted.
- Only Trial, Active and Past due are usable.
- Deletion needs a second operator and a 30-day grace period.
- Transitions: `TenantLifecycleService::TRANSITIONS`.

## 4. Entitlement enforcement matrix

| Module | Key | Enforced |
|---|---|---|
| Requisitions | `requisitions.active.max` | UI, service (atomic count under the tenant lock), model backstop |
| Staff seats | `members.active.max` | Invite, accept and restore (atomic) |
| AI features | `ai.assistant` | Every AI call (the gateway), the pages, AI jobs |
| Automation | `automation.rules` | Rule changes, the engine, jobs, **escalations (fixed, D-01)**, built-in alert supersession (fixed) |
| Job boards | `distribution.job_boards` | Publishing, its job, **the XML feed (fixed, D-02)** |
| Exports | `exports.data` | Every export record and report CSV |
| API | `api.access` | Credentials and every request (403) |
| Webhooks | `integrations.webhooks` | Configuration, recording, delivery, inbound |

**Temporary overrides:** an override may end on a date. Since this phase, the hourly sweep records its end (D-03).

**Modules without a key** (decision for the founder, see §6):
- communications;
- calendar and Zoom;
- the candidate portal;
- talent intelligence;
- incentives and performance;
- referrals and talent pools;
- analytics.

## 5. Commercial audit trail

Every change is attributed to the operator (actor kind `platform`) or the console. It is recorded in the tenant's stream and shown in the platform audit (`PlatformDirectory::PLATFORM_ACTIONS`):
- plans, prices, plan assignments, overrides (including expiry);
- subscriptions, invoices, payments;
- agreements: proposed, approved, rejected, withdrawn, activated, superseded, expired;
- support cases;
- platform roles granted and revoked.

The audit is append-only (the model refuses changes; the DBA can add database triggers with `audit:protect install`).

## 6. Not done, with reasons

| Item | Why | Next |
|---|---|---|
| Real payment provider, tax | Provider and tax decisions (OD-16) | Phase 5 |
| Idempotent partial payments, refund history | Migration approval (OD-08) | — |
| Approval threshold on refunds and voids | The amount is an owner decision (OD-22) | PB-007 |
| Two-person rule for granting Owner or Administrator | With one founder it would block the business. Today the grant is attributed, audited and raised as a platform event | PB-011, once there are two owners |
| Entitlement keys for further modules | Commercial packaging decision | Add keys to the registry and a plan version; enforcement follows the existing pattern |
| Bulk move of tenants to a new plan version; future-dated prices; monthly↔annual switch | Post-launch | PB-014, PB-039 |

## 7. Test evidence

**Programme worktree:** SQLite, single process unless stated.

| Change | Tests |
|---|---|
| A1 plan authoring | 66/66 |
| Roles and team | 8/8 (mutation-checked) |
| Agreements | 7/7 (mutation-checked) |
| Entitlement gaps | 3/3 (mutation-checked ×2) |
| Support cases | 4/4 |
| Accounts dashboard | 4/4 |
| Broad regression at `0ac7784` | 719/726. Seven failures, fixed in `89bbae4` (message wording; billing must not name platform capabilities) |
| Changed groups | 325/326. The remaining failure was fixed in `0d26b00` |

**MySQL 8.4:** both new migrations migrate, roll back and re-apply; `tenancy:verify` reports 402 checks, 0 violations.

**Full suite at `0d26b00`:** see `progress.md`.
