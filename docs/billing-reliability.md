# Billing Reliability (G1–G3)

**For:** the release owner (who decides the migration), engineering, and the platform operators who record payments and refunds.

**Branch:** `feature/billing-reliability`, from `4703225` (Platform Commercial UI). The work is **uncommitted** in the worktree `.re-worktrees/billing`; commits were not authorised.

**Status: PARTIALLY COMPLETE — the next step is BLOCKED BY OWNER DECISION (a migration, §5).**

## 1. Findings carried in

| Id | Finding | Source |
|---|---|---|
| G1 | Partial manual payments and refunds have no idempotency key, so a retried partial submission records twice | `docs/platform-commercial-ui.md` §21 |
| G2 | Two full refunds at the same moment refund once, but the second reports success and writes a second `payment_refund_requested` audit | §21, race test |
| G3 | The whole balance or remainder is read before the lock. A part payment or refund recorded at the same moment makes the panel overpay the invoice, or record a refund larger than what remained | §21 |

## 2. What changed (no migration)

**`PaymentService`:**
- `recordManualPaymentOfBalance()` reads the amount due **under the invoice lock**. `recordManualPayment()` with an explicit amount is unchanged: an explicit overpayment is still recorded and flagged (`billing_overpayment`), as SaaS-4 decided (`PaymentTest` "paying more than is due…").
- `refundRemainder()`; and `refund()` now decides a **manual** refund under the payment lock. The remainder and the "only up to" check are computed on the locked row, not on the caller's copy.
- A **provider** refund is still sent to the provider **before** any lock (never call a provider while holding locks). It is decided on a fresh read, and the provider's answer is applied under the lock.
- An outcome that is not applied (stale, refused, mismatch) is **refused** with a `DomainException` that states what the payment now shows. It is never reported as done.
- `payment_refund_requested` is audited **only** when the refund was applied. A `billing_outcome_refused` audit from the provider path is kept, because the refusal is raised after the transaction commits.
- The lock order is unchanged: tenant → subscription → invoice → payment. Money stays `Money`, in integer minor units.

**`TenantCommercialService`** (panel): whole-balance payment and whole-remainder refund call those operations; the adapter no longer computes an amount.

**`billing:payment`** (console): without an amount, `record` pays the whole balance and `refund` returns the whole remainder. These are the same operations as the panel. With an amount, it behaves as before.

**Panel:** partial payments and partial refunds stay **unavailable** (G1 is still open).

## 3. Tests

**New or strengthened:**

| Test | Engine | Kind |
|---|---|---|
| `PlatformCommercialRaceTest` — duplicate full refund: the second is **refused**, one `payment_refund_requested` | MySQL race | G2 |
| `PlatformCommercialRaceTest` — whole-balance panel payment racing a console part payment pays exactly what remains, no overpayment | MySQL race | G3 |
| `PlatformCommercialRaceTest` — whole-remainder panel refund racing a console part refund refunds only what remains | MySQL race | G3 |
| `PlatformCommercialRaceTest` — two part refunds at once that together exceed the payment: the second is refused | MySQL race | stale check |
| `PaymentTest` — whole balance decided on the stored invoice; a refund that would change nothing is refused and not audited as requested | SQLite | G2, G3 |
| `BillingConsoleTest` — the console without an amount pays the balance and refunds the remainder; a second refund is refused | SQLite | CLI parity |

**The new race tests catch the original behaviour.** On the unchanged code (`4703225`, `rel_billing_concurrency`), `PlatformCommercialRaceTest` gave **5 tests, 1 passed, 4 failed**:
- the duplicate refund succeeded;
- 5,999.00 was paid on a 4,999.00 invoice;
- the refund amounts were `['1000.00','4999.00']` instead of `['1000.00','3999.00']`;
- the second part refund succeeded.

**Results on the changed code (2026-10-09):**

| Run | Result |
|---|---|
| SQLite: `tests/Feature/{Billing,Platform,Commercial}`, `tests/Unit/{Billing,Platform,Commercial}` | 269 / 269 pass, 15,880 assertions |
| MySQL concurrency, full suite (`env DB_DATABASE=rel_billing_concurrency vendor/bin/pest -c phpunit.concurrency.xml`) | 79 / 79 pass, 342 assertions |
| SQLite full suite | see `docs/release/master-release-status.md` |
| MySQL feature groups | see `docs/release/master-release-status.md` |

## 4. What is not done (needs §5)

| Required behaviour | Why it needs storage |
|---|---|
| Request idempotency keys for payments and refunds: same key + same request returns the stored result; same key + different request refused; in-flight refused (G1) | The key, its fingerprint, status and result must be stored and unique per tenant |
| Provider idempotency key derived from the stored request key | Today the key is `refund-{reference}-{refunded total}`. It is stable for an identical retry, but it is not tied to the operator's request |
| Crash and recovery between the provider call and the local outcome | The request must be recorded (pending, with its provider key) **before** the provider call, so a retry or reconciliation can finish it |
| Immutable refund history: amount, currency, idempotency key, provider reference, operator, reason per refund | Today a refund only increments `billing_payments.amount_refunded_minor`; individual refunds exist only in `audit_logs` |
| Duplicate partial payment / duplicate partial refund race tests | Two identical partial submissions cannot be told apart from two genuine ones without a request key |
| Partial amounts in the panel | Waits for G1 |

**Without a real provider:** a deterministic fake-provider harness can cover crash and recovery. Behaviour against a real provider's idempotency stays unverified until one is chosen (decision D-S4-O1).

## 5. Migration proposal — STOP, owner approval required

**Not created.**

| | |
|---|---|
| New table `billing_operation_requests` | `id`, `tenant_id` (FK, NOT NULL), `idempotency_key` (string 100), `operation` (`manual_payment`, `refund`), `fingerprint` (sha256 of the operation, target id and amount), `status` (`pending`, `applied`, `refused`), `target_type`/`target_id`, `result_payment_id` (nullable), `provider_key` (nullable), `outcome` (json, nullable), `requested_by` (nullable FK users, `nullOnDelete`), timestamps. Unique `(tenant_id, idempotency_key)`. Composite FK `(tenant_id, …)` per the tenancy rules; classified in `TenantSchema` |
| New table `billing_refunds` | `id`, `tenant_id`, `billing_payment_id` (composite FK, restrict), `operation_request_id` (nullable), `currency` char(3), `amount_minor` (unsigned bigint), `provider_refund_ref` (nullable), `status`, `recorded_by` (nullable FK users), `reason`, `created_at`. Immutable (no `updated_at`; the model throws on update and delete). `billing_payments.amount_refunded_minor` stays as the running total, updated in the same transaction |
| Backward compatibility | Purely additive. No existing column changes; existing APIs keep working. A key becomes required only for partial amounts from the panel and console |
| Existing invoices and payments | **Never rewritten.** Earlier refunds have no `billing_refunds` row. The owner decides between leaving their history in `audit_logs`, or adding one backfilled, marked row per payment with `amount_refunded_minor > 0`, derived from the audit |
| Rollback and recovery | Per project rule, `down()` is a no-op; recovery is a backup restore. The tables are new, so an application rollback to the previous release leaves them unused and harmless |
| Client #1 and the validated repair branch | The migration would be number 180, after the repaired line. It is **not** part of the validated repair (`validation/client-1-migration`). If included in a release that Client #1 upgrades to, Stage A must be re-run on the combined commit and Stage B would rehearse 99 migrations instead of 98. Recommendation: release it after the Client #1 repair, not with it |
| Tenancy | New tenant-owned tables: `BelongsToTenant`, `tenant_id NOT NULL`, composite FKs, `TenantSchema` classification. They are purged with the tenant, except where the retention decision (D-S5-O5) keeps billing records |

**Decision needed:** approve the migration as proposed, amend it, or defer G1. Recorded in `docs/release/owner-decision-register.md` (OD-08).
