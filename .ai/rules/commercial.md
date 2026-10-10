---
paths:
  - 'app/Services/Platform/Commercial/**'
---

# Commercial

## Commercial control plane: platform-only, tenant row is the lock
Plans, assignments, overrides, lifecycle and provisioning change only through these services, behind PlatformOperatorGate (platform administrator, or null = console). No Filament/Http/Livewire/job code may reference this namespace (CommercialArchitectureTest). Every change locks the tenant row FOR UPDATE and calls CommercialChange::record() in the same transaction (bumps entitlement_version = cache key, audits in the tenant stream). Lock order: CHRO role → tenant → user → membership; invitation → tenant → user → membership. Published plan versions are immutable — add the next version in PlanCatalog. Nothing here deletes tenant data.

## CommercialSubscriptionService is the only billing → SaaS-3 bridge
Billing state enters SaaS-3 only through CommercialSubscriptionService::sync() (inside the billing transaction, tenant locked): plan assignment for trialing/active/past_due/cancelling, lifecycle (Active, PastDue, Suspended with status_reason billing_unpaid / subscription_ended) and tenants.access_ends_at via TenantLifecycleService::setAccessEnd(). It never lifts a suspension billing did not cause (LIFTABLE_REASONS), never acts on closed/provisioning tenants, and audits billing_commercial_state_not_applied instead of forcing a refused change. Every lifecycle transition except into PastDue clears access_ends_at.

## PlanCatalog::UNGRANTED keys are in no plan
api.access and integrations.webhooks are listed in PlanCatalog::UNGRANTED: no plan version grants them and assertComplete exempts them, so published versions stay unchanged. Tenants get them by platform override (tenants:entitlement <slug> api.access on). Adding them to a plan is an owner decision (D-S6-O11) and needs a new plan version.

## Plans are authored in the panel; plans:sync only creates what is missing
A1: platform admins create plans and publish versions from data (PlanCatalogService::create/publish/update/retire, via TenantCommercialService). Versions stay immutable; publish() refuses a set identical to the latest version and moves nobody. sync() never overwrites an existing plan's name, description or status (UI-owned after first publish); a version number published in the UI and later defined differently in PlanCatalog makes sync() refuse. A tenant's whole set goes through EntitlementOverrideService::apply (value == plan → follow plan, else override; one transaction). Billing still subscribes only Active plans, so internal (client-specific) plans can't be billed.

## PlatformOperatorGate checks a capability; within() covers a multi-step operation
Programme PD-02: PlatformOperatorGate::assert($operator, PlatformCapability) (default TenantsManage = owner/administrator; null = console, allowed). Pass the narrowest capability: provisioning/extend trial TenantsOnboard, payments/refunds/voids/reconcile BillingManage, catalog/prices/subscriptions CommercialManage, agreements AgreementsPropose/Approve. Billing services (tenant plane) must not name PlatformCapability (IdentityPlaneArchitectureTest): they call the intention methods assertCommercial/assertBilling/assertProposal/assertApproval. A service that calls other gated services for the same operator as steps of one decision (provisioning → plan assignment, trial) wraps itself in PlatformOperatorGate::within($operator, $capability, fn) instead of granting a wider capability to the role.

## Catalog pricing eligibility and plan deletion each have one definition
Whether a version can take a catalog price is PriceCatalogService::ineligibility (published version of an offered plan; internal plans are priced per customer by agreement; retired versions/plans never) — publish() and the Plans page (Set price shown to catalog managers, disabled with that reason) both use it; never re-implement the condition in a visible() closure. A plan is deleted only through PlanCatalogService::delete, and only when PlanUsage::blockers is empty (code catalog, any tenant_plan_assignment, subscription, invoice, agreement, any price ever, a provisioning request naming it); it re-checks with locking reads in the transaction and relies on the RESTRICT FKs on every plan_version_id (never add cascades). Published versions/entitlements refuse model deletes; delete() removes them by query only after the checks. Nothing creates prices automatically.
