# Recruitment Edge — Operator Handbook

**For:** the people who run the platform day to day. Platform administrators, sales, customer success, support and finance need no knowledge of Laravel. A short section at the end is for developers and deployment operators.

Sign in at `https://<your domain>/platform`. Everyone uses two-factor authentication. What you see depends on your role; if something is missing, ask the platform owner.

---

## Everyone

- **Never ask a customer for their password or a one-time code.** To look inside a customer's organisation, support requests access and the customer approves it.
- Every action asks for a **reason**. Write it as if the customer will read it: many actions appear in the customer's own audit log.
- The **Dashboard** shows what needs attention:
  - critical events and failed jobs;
  - open support cases;
  - overdue invoices, trials and contracts ending, deals awaiting approval;
  - customers who have not started, customers near a limit.

## Platform owner

| Task | Steps |
|---|---|
| Add a colleague | Settings → Platform team → *Grant a role*: their email, name, role, reason. New people use **Forgot password** on the sign-in page, then set up two-factor authentication |
| Change or remove a role | Platform team → *Revoke*, then grant the new role. You cannot change your own roles; another owner must |
| Keep two owners | Make sure a second trusted person holds Owner, so access is never lost |

**Roles:**
- **Owner**: everything, plus the team.
- **Administrator**: everything except the team.
- **Sales**: create customers, propose deals, see commercials.
- **Customer success**: create customers, extend trials, support cases, see commercials.
- **Support**: support cases and support access.
- **Finance**: payments, refunds, voids, approving deals, audit.
- **Compliance**: exports, audit, deletions.

## Sales

| Task | Steps |
|---|---|
| Start a trial for a new customer | Tenants → *Create tenant*: company, region (time zone, currency, country), owner's email, plan, trial days. The owner receives an invitation email to set up the account |
| Agree a special price | Commercial → Agreements → *Propose agreement*:<br>1. Choose the customer, contract reference and package (an offered plan, or the customer's own internal plan).<br>2. Choose the currency and billing interval.<br>3. Enter either the **negotiated amount** or a **discount %** off the list price.<br>4. Enter the start date, the term end (optional), auto-renew or expire, payment terms (days to pay), the notice period and a reason.<br>Finance approves it; it starts on the start date |
| Change a deal | Propose a **new** agreement (an amendment, with a new reference). Once approved it replaces the old one from the next billing period. Earlier invoices never change |
| Withdraw a proposal | Agreements → *Withdraw* (before it starts) |

## Customer success

| Task | Steps |
|---|---|
| Check onboarding | Dashboard → *Awaiting owner sign-up*; then the tenant's detail page → *Members* (administrators) or *Health* |
| Extend a trial | Tenant → Lifecycle → *Extend trial* (days, reason) |
| Customer near a limit | Dashboard → *Near a limit*. Talk to sales about an upgrade, or ask an administrator for a temporary limit (*Customise modules & limits*, with an end date) |

## Support

| Task | Steps |
|---|---|
| Log an issue | Support → Support cases → *Open a case*: customer, module, severity (S1 critical … S4 question), who reported it, description, steps to reproduce. S1 alerts the platform team by email |
| Investigate | The tenant's **Health** tab: subscription, limits, failed jobs, recent events. Need more? Tenant → *Request support access*: the customer approves what you may see and for how long |
| Reproduce | On **staging**, with test data, never the customer's real data. Write the steps in the case |
| Hand to engineering | *Update* → status *Fix in progress*, assign an engineer, add diagnostics. Never paste passwords, codes or secrets |
| Finish | When the fix is released, *Update* with the resolution and **fixed-in version**. Then *Verify fix* with the customer, then *Close*. A question or duplicate: *Close* → *without a fix*, with the reason |

## Finance

| Task | Steps |
|---|---|
| Approve a deal | Commercial → Agreements → *Approve* or *Reject* (you cannot approve your own proposal) |
| Record a bank transfer | Commercial → Invoices → *Record payment*: the bank reference (for example the UTR) and a reason. It always records the whole balance due; partial amounts need engineering (until OD-08) |
| Refund | Commercial → Payments → *Refund remaining* |
| Cancel an invoice issued in error | Invoices → *Void* (only if nothing was paid) |
| Follow up overdue money | Dashboard → *Overdue invoices*; Invoices → filter *Due date passed* |

Invoices are due after the agreement's payment terms (or on issue). **Tax is not calculated yet**: do not send these invoices as tax invoices until the tax decision (OD-16) is implemented.

## Administrators

**Change a customer's plan:** Tenant → Commercial → *Change plan*. With an agreement in force, propose an amended agreement instead.

**Customise modules or limits for one customer:**
1. Tenant → *Customise modules & limits*.
2. Set every value; anything equal to the plan follows the plan.
3. Optionally give an end date.

**Create or change plans:**
1. Commercial → Plan catalog: *Create plan* or *Publish new version*. Published versions never change; customers stay on their version until moved.
2. *Set price* per currency and interval. The **Prices** column shows what new subscriptions pay in each currency and interval:
   - *No price — set one*: the version is on sale but has no price yet. Nothing is priced automatically.
   - *Priced per customer (agreement)*: the plan is **internal**. Internal plans have no list price; each customer's price is in their agreement. To give the plan a list price, *Edit plan* → Offered.
   - *Version retired* / *Plan retired*: no new prices.

   When *Set price* is greyed out, hover over it for the reason. A new price never changes what existing customers pay or any issued invoice.

**Delete a plan:** only a plan **nothing has ever used** can be deleted:
- never priced;
- never assigned to a tenant;
- never subscribed, invoiced or named in an agreement;
- not part of the built-in catalog.

Plan catalog → ⋮ → *Delete plan*; type the plan's code and a reason. It is permanent; the platform audit keeps a record of what was deleted. When *Delete plan* is greyed out, hover over it for the reasons, and retire the plan instead (*Edit plan* → Retired, or *Retire version*).

**Suspend, reactivate or cancel a customer:** Tenant → Lifecycle. Cancelling is final. Deleting data needs a request and a second person's approval, then 30 days.

---

## Developers

- Read `CLAUDE.md` and `.ai/rules/` before changing code. They record the decisions every change must keep (tenant isolation, billing locks, audit, lifecycle guards).
- Business logic lives in services. Pages call the services through `TenantCommercialService` (platform) and the policies (tenant). Never write models from Filament.
- Every change needs a test, and every defect a regression test that fails before the fix. Run `vendor/bin/pint --dirty`.
- Programme records: `docs/programme/` (backlog, decision log, progress, phase reports).
- On the shared laptop, run tests in a separate worktree:
  - one memory-capped run at a time;
  - check `free -m` first;
  - never with `bootstrap/cache/config.php` present.

## Deployment operators

1. Environments and their `.env` templates: `docker/env/*.env.example`; rules in `phase-3-support-release.md` §1. Never copy production secrets to another environment.
2. Before a release, follow `docs/production-release-checklist.md`. Take a database **and** storage backup; rehearse migrations on a copy.
3. Deploy:
   - the `migrate` service (`ops:migrate`), then the app, workers and scheduler (`docker-compose.yml`);
   - the container runs `ops:preflight` and refuses to start on a blocker.
4. Verify:
   - `/health/ready`;
   - `php artisan ops:preflight`;
   - `php artisan ops:verify-integrity`;
   - `php artisan queue:health-check`.
5. Roll back: the previous image tag. If a migration ran, restore the backup; never `migrate:rollback` (`docs/runbooks/failed-deployment.md`, `failed-migration.md`).
6. First install:
   1. Set `PLATFORM_ADMIN_*` (and optionally `BOOTSTRAP_*`).
   2. Run `php artisan db:seed --class=PlatformBootstrapSeeder --force`.
   3. Remove the passwords from `.env`.
   4. Run `php artisan config:cache`.
