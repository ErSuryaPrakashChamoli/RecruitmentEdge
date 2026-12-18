# HumIQ hand-over contract 1.1 — RMS side

Contract: HumIQ `docs/api/rms-handover-contract.md` (1.1), `rms-connection-kit.md`,
`docs/hcm-programme/10-document-transfer.md`. This page records what RMS does and why.

## 1. RMS's own hand-over step

- **Where**: joining record → **Hand over to HumIQ** (again: **Send hand-over to HumIQ again**). One
  confirmation (`Approve and send`) lists anything still blocking it.
- **Who may approve**: a user with both `joining.confirm` and `offers.release`, and the candidate's
  recruiter inside their team (`HierarchyService::canView`). No new permission key: those two already
  mean "may confirm a joining" and "may commit the company to an offer", which is the hand-over.
- **Record**: `humiq_handovers` — one per application per connection (unique), reference
  `HO-YYYY-NNNNNN` from `SequenceCodeGenerator`, status, who must act, reasons, HumIQ's last read.
  Who approved it is kept in `approved_by` and the audit entry `humiq_handover_approved`; it is never
  sent to HumIQ.
- **Checks (§3)** before sending, all refused with a reason on screen:
  offer accepted; joining not cancelled/no-show/joined; joining confirmed (setting, default **on**);
  joining documents submitted (setting: submitted-or-verified **default** / verified / not required);
  joining date set and not past (business date, Asia/Kolkata); HumIQ has not already recorded
  joined / not joined; hand-over not closed; the previous send not still in flight and not failed.
  Settings live on the HumIQ HRMS page (connection config `handover_requires_confirmed_joining`,
  `handover_documents`). The company check stays with HumIQ: RMS has one legal entity per tenant
  and HumIQ refuses one it does not allow (`company_not_permitted`).
- **`preboarding_completed_at`** = the later of the joining's confirmation and the last verification
  of its joining documents; null when neither happened. HumIQ re-verifies documents anyway.
- **Re-send** keeps the reference and creates a new event (new `event_id`); `times_sent` counts them.

## 2. Event identity and retries

- `candidate.handed_over` goes through the existing outbox (same transaction as the approval, per
  candidate order after the offer events, `aggregate_type` `handover`).
- `event_id` = outbox uuid, fixed when written; every retry sends the byte-identical body with the
  same `Idempotency-Key`.
- Retried: no answer, **429** (never before `Retry-After`, capped at `humiq.delivery.backoff_cap_minutes`)
  and **5xx**. Kept documented exception: **409 `integration_inactive`** (HumIQ paused its side and
  stores nothing) is a pause, retried until the connection resumes. Every other 4xx fails at once,
  stays on the HumIQ page with Retry / Dismiss, and blocks a new hand-over until handled.

## 3. Acknowledgements (receiver)

- Same receiver, signature check, delivery id and duplicate handling as the 1.0 lifecycle events;
  unknown events are still accepted (2xx) and ignored.
- `handover.on_hold` → status **On hold**, reasons kept (code, message ≤ 300 chars), and who acts:
  `sender` = **RMS must act** (fix and send again), `humiq` = **waiting on HumIQ HR**.
- `handover.rejected` → status **Rejected**; `given_up` means waiting on HumIQ HR, otherwise RMS acts.
- Only the acknowledgement of the **latest** send changes the hand-over; an older one is kept on its
  own outbox row (`humiq_outcome`, `humiq_reasons`) for the history. Repeats change nothing.
- `document.correction_requested` → the transfer row is marked rejected with HumIQ's note, and the
  candidate document becomes **Rejected** ("HumIQ HR asked for a new copy: …"), so it needs a new
  upload and is left out of the next event. Matched by document id, else by SHA-256.
- Shown on the candidate (HumIQ section: hand-over state, "HumIQ says", documents to replace) and
  on the joining record's heading. Every change is audited.
- Pre-1.1 connections: HumIQ's administrator must tick the three new events on RMS's receiver.

## 4. Reconciliation

- `GET /api/v1/integrations/{code}/handovers/{application}` (`humiq.handovers_path`) through the same
  guarded client: HTTPS destination check, pinned address, no redirects, size-capped answer, API key.
- Runs from `integrations:sweep` (already every 5 minutes per tenant): each open hand-over once a day
  (`humiq.reconcile.every_hours`), and at once after an acknowledgement RMS could not apply.
- Trusted only when it is a 200 that names the same application and known values; anything else is
  recorded as the reconcile error and read again in `humiq.reconcile.retry_minutes` (60).
- It updates the hand-over view (upcoming / joined / not joined / closed, employee code, readiness,
  document statuses) and never changes RMS's own joining record.

## 5. Documents

- Each document carries a stable opaque `id` (`DOC-` + 24 hex, from tenant, source, record and
  SHA-256), the SHA-256 of the exact bytes, a signed link valid for `humiq.documents.link_hours` (at most 24 h),
  MIME type, size and, for joining documents, whether RMS verified it.
- Transfers written before 1.1 keep their old shape so their retries stay byte-identical.
- Only offer letter, résumé and the candidate's joining documents are sent; salary slips and bank
  documents never are. Production links are HTTPS (`ProductionPreflight` refuses a non-HTTPS URL).

## 6. Contract fixtures

- `tests/Fixtures/humiq/candidate.handed_over.json` — built by RMS code (fixed clock, ids, secret),
  with method, URL, headers (signature for the fixed secret and timestamp) and body.
  `HumiqContractFixturesTest` fails on any drift; regenerate with `HUMIQ_WRITE_FIXTURES=1`.
- `handover.on_hold.json`, `handover.rejected.json`, `document.correction_requested.json` — the
  acknowledgements as HumIQ sends them, posted signed by `HumiqHandoverTest`.
