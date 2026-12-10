---
paths:
  - 'app/Services/Billing/**'
---

# Billing

## Billing: system of record, bridge only, forward-only outcomes
The app owns subscriptions and invoices; the provider only collects/refunds. Billing reaches SaaS-3 only via Platform\Commercial\CommercialSubscriptionService (+ PlatformOperatorGate) — never roles, permissions, memberships, overrides, EntitlementService or TenantLifecycleService directly (BillingArchitectureTest). Status changes only through SubscriptionStateMachine (TRANSITIONS); payment outcomes only through PaymentService::applyOutcome (forward-only rank; amount/currency/customer must match our records). Lock order inside one transaction: tenant (BillingLock::tenant) → subscription → invoice → payment → invoice series; never call a provider while holding locks. Money is App\Services\Billing\Money (integer minor units, no floats — arch test).

## Negotiated prices are agreements, never catalog edits
Programme PB-006: a customer's deal is a BillingAgreement (billing_agreements, tenant-owned, retained on purge) created and moved only by AgreementService: propose (agreements.propose) → approve by someone else (agreements.approve; billing.agreements.second_approver) → Active from starts_on (billing:sweep runs AgreementService::advance before BillingClock::tick) → Superseded by an amendment / Expired at term end (renewal=expire cancels the subscription at period end). Terms are immutable after proposal (model throws). SubscriptionService::applyAgreement bills it (new subscription, or moves the live one from the next period; issued invoices never change); changePlan refuses while the subscription's agreement is Active. Lock order: tenant → agreements → subscription. Invoice due_at = issue + agreement payment_terms_days, else billing.payment_terms_days. Billing code never queries Plan/PlanVersion statically (CommercialArchitectureTest): callers pass the PlanVersion (resolved via PlatformDirectory::planVersion).
