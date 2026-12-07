# Programme Phase 4 — Internationalisation, Privacy and Enterprise Readiness

**For:** the founder (market and legal decisions) and engineering. **Date:** 2026-10-10.

**No regulatory compliance is claimed anywhere in this document.** It records what the software does, what it does not do, and what each target market still needs. Legal and tax advice for the actual markets is required (OD-10, OD-16).

## 1. Internationalisation matrix

| Capability | Status | Evidence / gap |
|---|---|---|
| UTC storage of timestamps | **Implemented** | `config/app.php` timezone UTC (preflight blocks anything else); `DB_TIMEZONE` checked (`db_timezone`) |
| Tenant locale, time zone, currency, country | **Stored, not applied** | Set at provisioning. The tenant UI does not format with them |
| User locale and time-zone preference | **Missing** | No columns |
| Translation-ready UI | **Missing** | 2 `__()` calls in 467 Filament files (about 2,000 literal strings) |
| Locale-aware dates and numbers | **Partial** | Filament defaults; `now('Asia/Kolkata')` on the tenant dashboard; `metrics.business_timezone` defaults to `Asia/Kolkata` |
| Money display in the tenant app | **India-specific** | ₹ / `INR` hard-coded in about 15 PHP files and 3 Blade views; salary and CTC columns have no currency |
| Billing money | **Implemented** | Integer minor units, a currency per price, subscription, invoice and payment; currencies are mixed nowhere |
| International addresses | **Missing** | Free-text `locations.country`; billing customer free-text address plus ISO country |
| Phone validation | **India-specific** | Regex only. Duplicate detection keeps the last 10 digits (D-08: different foreign numbers can collide); `default_country_code` 91 |
| Interview time zones | **Defective** (D-09) | `interviews.scheduled_at` has no zone; manual times are stored as UTC wall-clock. Calendar and Zoom are sent UTC. No ICS. Decision OD-18 (needs a data migration on Client #1) |
| Document templates | **Partial** | Offer-letter templates (DOCX) are per tenant; communication templates are per tenant; no per-locale variants |
| Accessibility | see §5 | |

**Time-zone verification:**
- The cross-time-zone interview test **cannot pass today**: by design the stored value has no zone (D-09).
- The fix needs, after OD-18:
  1. `interviews.timezone` (IANA);
  2. the form converting local time to UTC;
  3. displays, notifications, ICS and calendar payloads rendered in the interview's and the viewer's zones;
  4. a reviewed backfill: Client #1's rows are IST wall-clock values labelled UTC.
- Daylight saving then follows from IANA zones (Carbon).

## 2. Currency and tax architecture

| Concept | Today | Target (unchanged design, built when a market needs it) |
|---|---|---|
| Price currency | Per catalog price (`billing_prices.currency`); prices are authored per currency, never converted | Same |
| Contract currency | Per agreement (`billing_agreements.currency`, programme PB-006) | Same |
| Billing / invoice currency | Per subscription and invoice; a payment must match its invoice | Same |
| Reporting currency | None: dashboards show per-currency totals | FX rate table with rate date, reporting conversions only (never billing) |
| Tax | **Not calculated** (`tax_minor` = 0, structure present). No GST/VAT assumption in code; the Indian financial-year invoice numbering is configuration | A jurisdiction-keyed tax policy service: seller registration, buyer tax id and place of supply, inclusive/exclusive, reverse charge, exemption reasons; line items and a tax-compliant invoice PDF (PB-029, PB-040) |
| Precision | Per-currency minor units in `config/billing.php`; integer arithmetic (agreement discounts round half up exactly) | Same |

**Blocked:** OD-16 (GST registration, invoice format, international tax strategy) and professional tax advice.

## 3. Privacy and data governance

| Capability | Status | Notes |
|---|---|---|
| Consent to processing at application | **Implemented in this programme** (PB-020) | Careers and API applications record `candidate_privacy_consent` with the exact notice text and its hash. The notice wording is a placeholder (OD-23) |
| Email and WhatsApp consent | Implemented | Per-channel preferences with time and source |
| Privacy notice link | **Missing** | Needs the owner's legal text and URL per tenant (OD-23) |
| Retention periods, automatic deletion | **Missing** (SEC-88-02) | **Blocked on OD-10** (periods, legal holds, jurisdictions; with counsel). Logs are kept forever (`LOG_DAILY_DAYS=0`): set 30 in production |
| Candidate erasure / anonymisation | **Missing** | OD-10. Design: anonymise in place, keep hiring facts and audit (lawful retention), legal-hold flag blocks erasure |
| Subject access / portability (candidate export) | **Missing** | The candidate portal has profile, documents and applications, but no download |
| Correction | Partial | Candidates edit their portal profile; staff edit records (audited) |
| Data-access auditing | Partial | File and offer-letter downloads and compliance exports are audited. **Viewing a candidate record is not** |
| Tenant export and deletion | Implemented | Compliance export (operator); purge with a two-person approval and 30-day grace; billing and audit retained |
| Data-processing records, subprocessors, breach records | **Documentation missing** | Subprocessors today: the hosting provider (unchosen), the email provider, Twilio, Meta WhatsApp Cloud, Google/Microsoft calendar, Zoom, Gemini/OpenAI (AI). Breach procedure: `docs/runbooks/security-incident.md` |
| Regional data location | **Missing** | One database; residency would need per-region deployments |
| Log and AI-egress redaction | Partial | Patterns are Indian-format numbers only |

## 4. AI governance assessment

| Control | Status |
|---|---|
| Tenant-level AI on/off | Implemented (`ai.assistant` entitlement, enforced at the gateway) |
| Human oversight | Implemented: AI write, external and high-impact actions need approval by a person holding `ai.actions.execute` (MFA-required); pending actions expire |
| Data minimisation | Implemented: egress guard, projector, redaction (`egress_mode` redact by default) |
| Provider and model identification | Partial: every call is logged with provider and model (`ai_usage_logs`), not linked to the individual message (PB-027) |
| Audit | Implemented: tool calls, action logs, usage logs |
| Candidate notice that AI is used | **Missing** (PB-027) |
| Consequential decisions | No LLM decides on a candidate. **But** Talent Signal (deterministic bands, no AI) can, through an automation rule, move a candidate to an early stage or **put them on hold automatically**. Rejection, offer and hire are never automated |

**Before EU, UK or US launch:**
- an assessment under the EU AI Act (recruitment is high-risk), NYC Local Law 144 (automated employment decision tools: bias audit and notice) and similar laws;
- until that assessment, consider disabling Talent-Signal conditions in automation for those tenants.

## 5. Accessibility (WCAG 2.2 AA target)

**Status: not verified.**
- There are no automated accessibility tests and minimal ARIA (9 attributes in 95 custom views).
- Careers and portal forms use labels.
- Filament's own components are largely accessible.

**Required** (PB-034):
1. An axe / Pa11y run on the careers site, the candidate portal and the key panels.
2. Keyboard and screen-reader checks.
3. Contrast of the custom theme.

## 6. Enterprise readiness matrix

| Item | Status | Recommendation |
|---|---|---|
| MFA | Implemented (TOTP and recovery codes). Required for operators and privileged roles; tenant-wide switch | Done. Preflight now blocks production without enforcement (PB-013) |
| Session controls | Global 120-minute idle timeout; revocation on credential changes | Per-tenant timeout when a customer asks |
| SSO (SAML/OIDC) | Missing | Build when a signed customer requires it (P3 until then) |
| SCIM | Missing | Same |
| Audit export | Partial (compliance export) | A tenant-side CSV export of its audit log (PB-038) |
| API and webhook documentation | Implemented (`docs/api/openapi-v1.json`, webhook signatures) | Publish with the plan packaging (OD-20) |
| Tenant security controls | MFA switch, support-access approval | — |
| Backup and recovery documentation | Runbooks exist; **no backups run** | INF-05 |
| Vendor and subprocessor documentation | Missing | §3 list, then a DPA template (legal) |

## 7. Market-specific unresolved requirements

| Market | Required before launch |
|---|---|
| **India** (DPDP Act 2023, GST) | Consent notice text and URL (OD-23); retention, erasure and grievance handling (OD-10); GST invoices with GSTIN, HSN/SAC, place of supply, CGST/SGST/IGST (OD-16); a payment provider (OD-16) |
| **EU / UK** (GDPR, EU AI Act) | All of the above plus: lawful-basis records, subject-access export, erasure, a DPA and subprocessors, possibly EU data residency, VAT, an AI high-risk assessment, translations, international phone and address formats, applied tenant time zones (OD-18) |
| **US** | NYC LL144 (AEDT bias audit and notice) if automated screening is used; state privacy laws; sales tax; US date and number formats |
| **Middle East / APAC** | Data-residency rules per country, local tax (VAT/GST), Arabic RTL if required (not supported) |

## 8. Exit criteria

The international **foundation** exists in billing:
- currency per record;
- minor units;
- authored per-currency prices;
- no hard-coded tax.

The tenant-facing product is **India-first**, and each market's gaps are listed above with an owner decision attached. The phase cannot complete until OD-10, OD-16, OD-18 and OD-23 are decided.
