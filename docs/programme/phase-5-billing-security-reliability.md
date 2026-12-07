# Programme Phase 5 — Production Billing, Security and Reliability

**For:** the founder (decisions and approvals), engineering, infrastructure. **Date:** 2026-10-10.

## 1. Production billing

### Audit

**Built:**
- the billing domain (SaaS-4);
- G2/G3 reliability fixes;
- negotiated agreements and payment terms (this programme).

**Provider abstraction:** `BillingProvider` with `createCustomer`, `collect`, `refund`, `fetchPayment`, `verifyWebhook`, `normalize`. Only the **fake** adapter exists, and it is refused outside local and testing.

| Requirement | Status | Evidence |
|---|---|---|
| Checkout / payment collection | **Blocked**: no provider (OD-16, PD-04) | Manual and contract billing work without one |
| Subscription activation | Implemented (manual payment, contract, agreement) | `SubscriptionTest`, `AgreementTest` |
| Verified webhook signatures | Implemented in the abstraction (HMAC, ±300 s window); a real provider's scheme comes with its adapter | `BillingWebhookTest` |
| Idempotent event processing; duplicate and out-of-order events | Implemented: unique (provider, event id); payment state only moves forward | `BillingWebhookTest`, `BillingRaceTest` |
| Invoice generation | Implemented: numbered, immutable, due after the payment terms | |
| Reconciliation | Implemented: `billing:reconcile` daily, report-only unless `--apply` | |
| Failed payments, retries, grace, recovery | Implemented for provider billing (7-day grace, 24 h retry). Manual invoices have no reminders (D-S4-O4) | |
| Renewal, cancellation | Implemented | |
| Refunds and adjustments | Whole-remainder refunds in the panel under locks. Partial refunds CLI-only and not idempotent (G1; OD-08). No credit notes | |
| Tax treatment | **Not calculated** (OD-16) | |
| Currency handling | Implemented (per-record currency, integer minor units) | |
| Financial audit records | Implemented (attributed, append-only) | |

**To connect a provider** (after OD-16):
1. Write `App\Services\Billing\Providers\<Provider>BillingProvider`.
2. Register it in `BillingProviderManager::ADAPTERS`.
3. Map its webhook events to `NormalizedBillingEvent`.
4. Use **sandbox keys in staging only** (the `.env` templates have empty provider fields).
5. Run the existing billing suites against the adapter with HTTP fakes, then a sandbox end-to-end (checkout, renewal, failure, refund, duplicate and out-of-order webhooks).

India-first launches usually choose Razorpay (UPI, cards, e-mandates); international ones, Stripe. This is a business choice.

## 2. Security assessment

Structured by ASVS area. Earlier reviews:
- `docs/saas-1…7-security-review.md`;
- `docs/phase-8-*-security-review.md`;
- `docs/production-readiness-security-review.md`.

| Area | Finding | Status |
|---|---|---|
| Authentication | Staff password policy, TOTP MFA with recovery, enforced for operators and privileged roles; session revocation on credential change; per-IP login throttle | OK. **New:** preflight blocks production with MFA enforcement off (PB-013) |
| MFA management | **Filament 5.7.6 advisory CVE-2026-104181 (GHSA-7m6h-rg42-m449, medium)**: MFA app management actions do not require password reauthentication. Affects regenerating recovery codes, and disabling MFA for users whose role does not require it | **P1, needs approval**: `composer update filament/filament --with-dependencies` to at least 5.8.2, then the full suite |
| Authorisation | Policies; fail-closed staff gate; platform capabilities re-checked by every service (7 roles, PD-02); architecture tests keep the tenant plane from consulting platform roles | OK |
| Tenant isolation | Fail-closed tenant scope, composite FKs, `tenancy:verify` (402 checks, 0 violations on the scratch MySQL), architecture tests | OK |
| Sensitive data exposure | Log redactor; AI egress guard. Patterns are Indian-format only | Partial (international) |
| Files and documents | Private disk, signed temporary URLs, audited downloads, tenant-signed paths | OK |
| API authentication | Hashed bearer credentials, entitlement per request, rate limit (`api`) | OK |
| Webhook security | Inbound HMAC with a replay window and per-tenant budgets; outbound `RE-Signature`; circuit breaker | OK |
| Session security | Secure cookies (preflight), 120-minute idle timeout, epoch-based revocation | OK |
| Rate limiting | `api`, `api-hooks`, `webhooks`, `career-apply`, `portal-auth`, `portal-actions`, `portal-links`, `invitations`, `private-files`, `calendar-oauth` | OK |
| Secrets management | No secret in Git or its history (full scan, 2026-10-10). Compose defaults `DB_PASSWORD` to a 6-character value (preflight blocks it). No secrets manager (INF-01) | Partial (infrastructure) |
| Dependency vulnerabilities | Composer: the Filament advisory above. npm production dependencies: 0. npm dev: `shell-quote` (critical, via `concurrently`) and `source-map-js` (high): build-time tools only, not shipped | Filament P1; npm dev P2 (`npm audit fix` needs approval) |
| Logging and audit access | Append-only audit (model; DB triggers optional via `audit:protect`); platform audit for `audit.view` holders only | Partial: triggers are a DBA action (G-04) |
| Privileged support access | Tenant-approved, scoped, time-limited, audited grants; no sign-in-as; support cases hold no secrets | OK |
| Export and deletion | Export entitlement and permission; compliance export by one Compliance operator, audited (S-04: two-person rule proposed, PB-012); deletion needs two operators and a grace period | Partial |
| Outbound safety outside production | **New:** outbound guard; staging preflight blocks it off (PB-016) | OK |
| `.env` handling | `.env` never tracked; `APP_KEY` untouched (no rotation needed: nothing leaked) | OK |

**No penetration test has been performed (INF-08).** One is recommended before the first external customer beyond Client #1.

## 3. Reliability and monitoring

| Item | Status |
|---|---|
| Health endpoints | `/up`, `/health/live`, `/health/ready` (DB, cache, storage), `/health/queue` (token) |
| Queue monitoring | `QueueHealthService` (10 queues, age thresholds), `queue:health-check` every 5 minutes; critical events mailed to `PLATFORM_NOTIFY_EMAIL` |
| Failed-job recovery | Retained 30 days; audited retry in the tenant panel; counts on the platform dashboard and tenant Health tab |
| Scheduler monitoring | Heartbeat; silence is a critical event; task failures recorded |
| Webhook failure monitoring | Circuit after 5 failures, visible in queue health; no external alert |
| Error monitoring (Sentry, Flare…) | **Missing** (vendor decision OD-21) |
| Backups and restore tests | **Missing**: no backup job, no restore drill (INF-05). Runbooks ready |
| Incident response | `docs/runbooks/incident-recovery.md`, `security-incident.md`, `tenant-suspension.md` |
| Service objectives | **None set.** No uptime is promised until hosting, monitoring and backups exist |

## 4. Performance

Measured earlier (SaaS-7, Phase 8.9; `docs/saas-7-capacity-plan.md`):
- tenant-led indexes, verified with EXPLAIN on two large tenants;
- the permission map is independent of the number of tenants (2,000 tenants measured);
- tenant tasks are unique, about 5 jobs per idle tenant per hour.

**New in this programme:**
- the Accounts dashboard evaluates entitlements for up to 500 tenants in use per page load (memoised and cached per tenant);
- above a few hundred tenants it should move to a cached, scheduled summary.

**Not done:**
- a load test (INF-08);
- an import/export test at scale beyond the existing chunked exports.

## 5. Production configuration checklist

`ops:preflight` runs the production rules; the container refuses to start on a blocker. In addition to the existing checks:
- `outbound_guard_on`: **blocks** production with the guard on;
- `outbound_guard_off`: **blocks** staging with the guard off;
- `mfa_enforce`: **blocks** production with MFA enforcement off.

| Item | How it is verified |
|---|---|
| Production secrets isolated | Secret store (INF-01): a different `APP_KEY` and DB credentials per environment |
| Debug off | Preflight `app_debug` |
| Correct integration credentials | Integration tests on the Integrations page ("operational" only after an explicit test) |
| Payment sandbox never confused with live | Fake adapter refused outside local/testing. Sandbox keys only in staging templates. When a provider exists, its adapter must refuse live keys outside production (requirement for PB-028) |
| Staging cannot contact real people or pay | Outbound guard (preflight-enforced) plus empty provider credentials |
| Monitoring and backups active | **Not yet**: INF-04, INF-05 |
| Recovery documented | Runbooks under `docs/runbooks/` |

## 6. Exit criteria

| Criterion | Status |
|---|---|
| Commercial workflows work against the chosen provider | **Blocked**: provider not chosen (OD-16) |
| Critical security gates | **One P1 needs approval**: the Filament upgrade. No P0 found in code |
| Reliability gates | **Blocked**: backups, error monitoring and alert routing are infrastructure decisions (OD-21, INF-04, INF-05) |
