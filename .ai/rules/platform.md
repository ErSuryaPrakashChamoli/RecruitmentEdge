---
paths:
  - 'app/Services/Platform/**'
  - app/Services/Platform/PlatformDirectory.php
---

# Platform

## Platform services: authorise first, queue tenant-less, read across tenants only in reviewed classes
SaaS-5: every platform service calls PlatformAuthorization::authorize(operator, PlatformCapability) before anything else; pages only mirror it. Platform jobs (PurgeTenantJob, GenerateComplianceExport) and PlatformEventMail are queued inside TenantContext::runWithoutTenant(fn () => Bus::dispatch(new Job(...))) — Job::dispatch() would carry whatever tenant is current and a closed tenant's queue guard would refuse it (PlatformArchitectureTest). Cross-tenant reads live only in PlatformDirectory, SupportWorkspace and SupportAccessService (TenancyArchitectureTest allow-list). Lifecycle state is still written only by SaaS-3's TenantLifecycleService, under AuditLog::asPlatformOperator attribution.

## PLATFORM_ACTIONS must list every commercial/billing audit action
The platform audit view (and tenant Audit tab) only shows actions in PlatformDirectory::PLATFORM_ACTIONS. When a SaaS-3/SaaS-4 service starts writing a new audit action that a platform operator, the console or billing processes cause (e.g. plan_changed, subscription_{status}, payment_recorded_manually), add it there or it is recorded but invisible. Tenant-side billing details and high-volume provider traffic (webhooks, payment_attempted) stay out. Billing state in the tenant list follows billing's verdict (live subscription past_due/unpaid), not invoice due_at — manual invoices are due at issue.

## Platform roles: seven roles on one capability map; team changes only via PlatformTeamService
PD-02: PlatformRole has owner, administrator, sales, customer_success, finance, support, compliance; what each may do is only PlatformCapability::rolesGranting() (tests pin each role's exact list — update them deliberately). Administrator keeps every pre-programme power; owner = administrator + team.manage. Granting/revoking in the panel goes through PlatformTeamService (owner only, never one's own roles, last owner re-checked under a lock, attributed via AuditLog::asPlatformOperator); platform:operator stays the console path. No platform role ever grants tenant access.

## Self-service sign-up is the only public path into provisioning
SelfServiceSignupService (allow-listed in CommercialArchitectureTest) provisions a trial via TenantProvisioningService with no operator, inside AuditLog::asActor('self_service'). Plan and trial length come only from config('platform.signup'), never from the request. Off unless PLATFORM_SIGNUP_ENABLED (routes 404). Bounded by the 'signup' route throttle plus a platform-wide daily RateLimiter key; refusals are SignupRefused with a visitor-safe message. The owner is invited (never given a login), so the answer is identical whether the email already has an identity (S1-01).
