---
paths:
  - 'app/Services/Communication/**'
---

# Communication

## All candidate messages go through CommunicationService
Never call Mail/WhatsApp/SMS directly for candidate messages. Use CommunicationService::send/sendAutomatic: it applies preferences (WhatsApp needs explicit consent), whitelisted TemplateRenderer variables, idempotency_key, and queues SendCommunicationJob. Provider HTTP calls live only in Providers/* adapters returning DeliveryResult DTOs. Integrations are "operational" only when IntegrationRegistry's last explicit test succeeded — never claim otherwise.

## Queued messages are re-checked at send time; suppression is not failure
CommunicationService::send stores metadata.queued_state (SendTimeGuard::snapshot, ids/statuses only). SendCommunicationJob::claim asks SendTimeGuard::suppressionReason (consent, application closed since queueing, interview cancelled/moved, offer no longer current, candidate joined for non joining/onboarding templates, template archived) and marks the row Blocked + audit communication_suppressed — never CommunicationFailed. Stored content is authoritative (edits after queueing don't change it). ProviderCircuitBreaker holds messages Queued while a provider is paused; reliability:sweep re-queues them and fails rows stuck Sending (never resends). Resend = CommunicationService::resend (new row, key resend:{id}:{n}, reason audited). Manual/AI sends without a key get a deterministic key.

## The SMTP conversation holds the password: mask it with MailCheckService::maskConversation()
Symfony's SMTP debug text (SentMessage::getDebug(), TransportExceptionInterface::getDebug(), the stream's getDebug()) contains the client's AUTH lines, i.e. the username and password in base64. Never store, log or show it unmasked: MailCheckService::maskConversation() keeps SMTP verbs and server replies and masks AUTH arguments and the 334 answers. Mail errors reach the Email (SMTP) check page through bootstrap/app.php's report() hook and LaravelMailEmailProvider's catch (both call MailCheckService::recordDeliveryError(), tenant context only, redacted, one row per repeated error). Tests talk to a scripted server (tests/Fixtures/ScriptedSmtpStream), never the network.
