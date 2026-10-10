---
paths:
  - 'database/seeders/**'
---

# Seeders

## Production seeds only through ProductionBaselineSeeder (additive only)
Never run DatabaseSeeder on a live install: RolePermissionSeeder syncPermissions() resets admin role edits, AdminUserSeeder creates a default-password login. Production uses `db:seed --class=ProductionBaselineSeeder --force`, which must stay additive: create missing permissions/default roles (by key), only top up CHRO, never claim a keyless role with a default name, never create users/memberships/role assignments, seed email templates as Draft (RecruitmentReferenceDataSeeder activateEmailTemplates: false) so candidates are not auto-emailed, and repair employee_hierarchy only where it disagrees with reports_to_id (cycles: report, don't touch).

## First logins of a new install only through PlatformBootstrapSeeder
The platform administrator and first tenant owner of a fresh install (production included) come only from `db:seed --class=PlatformBootstrapSeeder --force`, configured by PLATFORM_ADMIN_* / BOOTSTRAP_* env (config/platform.php bootstrap). No default password: each new identity's password must pass CredentialService::assertAcceptablePassword, and an existing identity is never given a new password. The tenant goes through TenantProvisioningService and the owner joins by accepting the owner invitation (TenantInvitationService), never via a direct membership. An existing (non-Provisioning) tenant is never provisioned again. When the owner is accepted in the seeder, the invitation mail is sent to the in-memory `array` mailer, so a link that is already dead is never emailed. Keep it out of ProductionBaselineSeeder, which runs on every deploy and never creates logins.

## The demo / QA tenant only through DemoTenantSeeder, never in production
Programme PB-024: synthetic demo data is built by DemoTenantSeeder through the product's services (TenantProvisioningService, TenantInvitationService invite + acceptAsNewIdentity, RequisitionService::create, StageTransitionService::advance) — no Faker (staging images are --no-dev), no direct memberships. It throws in production, needs DEMO_PASSWORD (staff password policy), uses the reserved DEMO_EMAIL_DOMAIN (demo.invalid) and is idempotent (an existing tenant keeps its data; the story is added only to a tenant without requisitions). Keep the outbound guard on wherever it runs.
