---
paths:
  - 'app/Services/Integrations/Humiq/**'
---

# Humiq

## HumIQ: API only, outbox only, HumIQ's own signature
RMS talks to HumIQ HRMS only over HTTP (HumiqClient → POST {base}/api/v1/integrations/{code}/events), never its database: no HumIQ DB connection, model or SQL anywhere. Events are written only by HumiqOutbox inside the change's own transaction (OfferService::moveTo/releaseRevision, Candidate/CandidateJoining updated hooks in ApiServiceProvider) and sent by HumiqDelivery; recording is guarded and must never fail the business change. HumIQ references are business codes (candidate_code, application_code, requisition code, offer_code), never RMS ids. HumIQ's wire signature (sha256=HMAC of "timestamp.body", X-HumIQ-* headers) is deliberately separate from our WebhookSignature. The outbox payload carries candidate PII on purpose (HumIQ creates the employee): it is encrypted, hidden, purged after humiq.payload_retention_days and never logged.

## HumIQ: record while switched off, never change a hire HumIQ settled
HumiqOutbox records whenever the tenant has a HumIQ connection (HumiqConnectionService::current()), on or off; HumiqDelivery returns 'paused' without claiming, dispatchDue() queues only switched-on connections, and enable() queues the held events — a pause never loses a change. Nothing is recorded about an application whose HumIQ link is Joined, no closing event (withdrawn/declined/date) once it is NotJoined, and candidate.updated only for an open hand-over (offer Released, or Accepted with joining Expected/Confirmed). In guarded(), DeadlockException is rethrown (Laravel does not roll back the savepoint; swallowing it half-commits the change); every other error is logged with ids only. The after-commit dispatch runs in the event's tenant and, if it throws, releases the job's UniqueLock so the sweep can re-queue it.

## HumIQ webhooks: signed id, consistent references, rehire re-link
X-HumIQ-Delivery is unsigned, so every webhook but HumIQ's `ping` must carry body `id` equal to it (HumIQ's Webhooks::attempt always sets both). employee.created references (candidate/application/offer codes) must name one hand-over, else InvalidPayload. One link per candidate per connection: an employee for a new application re-links (audited humiq_employee_relinked) only once the linked hire is over (link Joined/NotJoined, or RMS offer Rejected/Withdrawn/Expired, or joining closed/joined); while it is open a second HumIQ employee is refused. Salary slips and bank details are never handed over (HumiqDocuments::NEVER_HANDED_OVER), whatever humiq.documents.types lists; 'other' is not in the default list.

## HumIQ paused (409 integration_inactive) holds the event; other 409s fail
HumIQ answers 409 integration_inactive while its side of the connection is paused, before storing anything. HumiqResponse::receiverPaused() makes that answer retryable. HumiqDelivery keeps the event Retrying for as long as the pause lasts: the n-th paused answer waits min(cap, 2^(n-1)) minutes, and the attempt is not spent (attempts is decremented, so attempt numbers repeat in the history, which is ordered by id). 409 idempotency_conflict stays a permanent failure. When no earlier attempt may have reached HumIQ (no network_error, 5xx or idempotency_conflict), a paused answer clears documents_expire_at, so the next send fixes fresh document links. Otherwise the event is resent byte for byte. To stop probing a retired HumIQ connection, switch the RMS connection off.
