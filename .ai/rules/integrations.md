---
paths:
  - app/Services/Integrations/IntegrationConnectionService.php
---

# Integrations

## Generic webhook pages/services never act on the HumIQ connection
IntegrationConnectionService (and the Webhooks / Inbound events pages) manage only IntegrationConnectionService::WEBHOOK_TYPES; lock() refuses any other type and createInbound refuses HumiqLifecycleHandler::KEY. The HumIQ connection (type humiq, secrets api_key/signing_secret/webhook_secret) is managed only by HumiqConnectionService and the HumiqIntegration / HumiqWebhooks pages. A new connection type with its own credentials must likewise stay out of the generic webhook paths.
