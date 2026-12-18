<?php

/*
 * SaaS-5: the platform control plane (docs/saas-5-platform-control.md). Every duration and retention
 * here is a configurable safe default pending an owner decision (docs/saas-5-decision-register.md);
 * none is a legal retention period.
 */
return [

    /*
     * The platform's own brand — the SaaS operator, used on platform surfaces (the platform panel,
     * sign-in, staff invitations). Tenant-facing surfaces (careers, portal, candidate mail, offer
     * letters) use the tenant's own name (App\Services\Branding).
     */
    'brand' => [
        'name' => env('PLATFORM_BRAND_NAME', env('APP_NAME', 'Recruitment Edge')),
    ],

    /*
     * Where critical platform events are mailed (empty: the platform event feed only). D-S5-O8.
     */
    'notify_email' => env('PLATFORM_NOTIFY_EMAIL'),

    'support' => [
        // The longest a tenant may approve support access for (minutes). D-S5-O1.
        'max_minutes' => (int) env('PLATFORM_SUPPORT_MAX_MINUTES', 480),
        // An unanswered support request lapses after this many hours.
        'request_ttl_hours' => (int) env('PLATFORM_SUPPORT_REQUEST_TTL_HOURS', 72),
    ],

    'deletion' => [
        // Days between an approved deletion and its purge, during which it can be cancelled. D-S5-O4.
        'grace_days' => (int) env('PLATFORM_DELETION_GRACE_DAYS', 30),
        // Approval must come from a different operator than the request (two-person rule). D-S5-O9.
        'require_second_operator' => (bool) env('PLATFORM_DELETION_SECOND_OPERATOR', true),
        // A purge worker's claim; another worker resumes a purge whose lease expired.
        'lease_minutes' => 15,
        // Rows deleted per statement.
        'chunk' => 1000,
        /*
         * Tenant tables kept when a tenant is purged — commercial and payment evidence, the audit
         * trail and the record of platform access. Their own retention period is an owner decision
         * (D-S5-O5); nothing deletes them automatically.
         */
        'retain_tables' => [
            'audit_logs',
            'billing_agreements',
            'billing_customers',
            'billing_events',
            'billing_invoices',
            'billing_payments',
            'billing_subscriptions',
            'support_access_grants',
            'tenant_entitlement_overrides',
            'tenant_plan_assignments',
        ],
    ],

    'compliance_exports' => [
        // Days an export artifact is kept before it is deleted. D-S5-O6.
        'retention_days' => (int) env('PLATFORM_COMPLIANCE_EXPORT_RETENTION_DAYS', 7),
        'disk' => 'local',
        // Rows read per query while exporting.
        'chunk' => 1000,
    ],

    /*
     * The first sign-ins of a new install, created once by
     * `php artisan db:seed --class=PlatformBootstrapSeeder --force`: the platform administrator and,
     * when a slug is given, the first tenant with its owner (CHRO). Nothing has a default password —
     * an identity that already exists keeps its own. Remove the passwords from .env after the run.
     */
    /*
     * Programme PB-024: the internal demo / QA tenant (`db:seed --class=DemoTenantSeeder`), never in
     * production. Synthetic people at DEMO_EMAIL_DOMAIN (reserved, undeliverable by default), all
     * signing in with DEMO_PASSWORD (required; staff password policy). Keep the outbound guard on.
     */
    'demo' => [
        'slug' => env('DEMO_TENANT_SLUG', 'demo'),
        'password' => env('DEMO_PASSWORD'),
        'email_domain' => env('DEMO_EMAIL_DOMAIN', 'demo.invalid'),
    ],

    /*
     * Self-service sign-up at /signup: a visitor opens a trial workspace on this plan, and its owner
     * is invited by email (nobody signs in before accepting). Off unless enabled. The daily limit is
     * platform-wide, on top of the per-IP throttle. With a terms URL, visitors must accept it.
     */
    'signup' => [
        'enabled' => (bool) env('PLATFORM_SIGNUP_ENABLED', false),
        'plan' => env('PLATFORM_SIGNUP_PLAN', 'starter'),
        'trial_days' => (int) env('PLATFORM_SIGNUP_TRIAL_DAYS', 14),
        'daily_limit' => (int) env('PLATFORM_SIGNUP_DAILY_LIMIT', 25),
        'terms_url' => env('PLATFORM_SIGNUP_TERMS_URL'),
    ],

    'bootstrap' => [
        'administrator' => [
            'name' => env('PLATFORM_ADMIN_NAME', 'Platform Administrator'),
            'email' => env('PLATFORM_ADMIN_EMAIL'),
            'password' => env('PLATFORM_ADMIN_PASSWORD'),
        ],
        /*
         * The rest of the platform team: one sign-in per role (keyed by PlatformRole value), created
         * like the administrator. A role without an email is skipped; the name defaults to the
         * role's label.
         */
        'team' => [
            'sales' => [
                'name' => env('PLATFORM_SALES_NAME'),
                'email' => env('PLATFORM_SALES_EMAIL'),
                'password' => env('PLATFORM_SALES_PASSWORD'),
            ],
            'customer_success' => [
                'name' => env('PLATFORM_CUSTOMER_SUCCESS_NAME'),
                'email' => env('PLATFORM_CUSTOMER_SUCCESS_EMAIL'),
                'password' => env('PLATFORM_CUSTOMER_SUCCESS_PASSWORD'),
            ],
            'finance' => [
                'name' => env('PLATFORM_FINANCE_NAME'),
                'email' => env('PLATFORM_FINANCE_EMAIL'),
                'password' => env('PLATFORM_FINANCE_PASSWORD'),
            ],
            'support' => [
                'name' => env('PLATFORM_SUPPORT_NAME'),
                'email' => env('PLATFORM_SUPPORT_EMAIL'),
                'password' => env('PLATFORM_SUPPORT_PASSWORD'),
            ],
            'compliance' => [
                'name' => env('PLATFORM_COMPLIANCE_NAME'),
                'email' => env('PLATFORM_COMPLIANCE_EMAIL'),
                'password' => env('PLATFORM_COMPLIANCE_PASSWORD'),
            ],
        ],
        'tenant' => [
            'slug' => env('BOOTSTRAP_TENANT_SLUG'),
            'name' => env('BOOTSTRAP_TENANT_NAME'),
            'plan' => env('BOOTSTRAP_TENANT_PLAN', 'enterprise'),
            'owner_name' => env('BOOTSTRAP_OWNER_NAME', 'Administrator'),
            'owner_email' => env('BOOTSTRAP_OWNER_EMAIL'),
            // Empty: the owner is invited by email and chooses a password from the link instead.
            'owner_password' => env('BOOTSTRAP_OWNER_PASSWORD'),
        ],
    ],
];
