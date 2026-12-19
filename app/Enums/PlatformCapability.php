<?php

namespace App\Enums;

/**
 * SaaS-5: what a platform operator may do in the platform control plane. Capabilities come from the
 * operator's existing platform roles (rolesGranting()), never from anything in a tenant — not CHRO,
 * not ownership, not a billing permission — and grant nothing inside any tenant.
 */
enum PlatformCapability: string
{
    case TenantsView = 'platform.tenants.view';
    case TenantsManage = 'platform.tenants.manage';
    case SupportManage = 'platform.support.manage';
    case ComplianceManage = 'platform.compliance.manage';
    case AuditView = 'platform.audit.view';
    case OperationsView = 'platform.operations.view';
    case DeletionManage = 'platform.deletion.manage';

    /**
     * Commercial V1: the plan catalog and prices, and creating, changing and cancelling
     * subscriptions. Owners and administrators.
     */
    case CommercialManage = 'platform.commercial.manage';

    /**
     * Programme Phase 2 (PD-02). Onboarding: create a tenant (which invites its owner) and extend a
     * trial — the sales and customer-success part of tenant management, without suspend or cancel.
     */
    case TenantsOnboard = 'platform.tenants.onboard';

    /**
     * Read the plan catalog, prices, agreements, subscriptions, invoices and payments.
     */
    case CommercialView = 'platform.commercial.view';

    /**
     * Money on existing invoices: record a payment, refund, void, reconcile.
     */
    case BillingManage = 'platform.billing.manage';

    /**
     * Propose a tenant's commercial agreement (negotiated price, discount, term).
     */
    case AgreementsPropose = 'platform.agreements.propose';

    /**
     * Approve or reject a proposed agreement — never one's own (two-person rule, configurable).
     */
    case AgreementsApprove = 'platform.agreements.approve';

    /**
     * Add platform staff and grant or revoke their platform roles.
     */
    case TeamManage = 'platform.team.manage';

    /**
     * Programme PB-015: open, work and close support cases (no access to any tenant's data — that
     * still needs the tenant's own support grant).
     */
    case SupportCasesManage = 'platform.support_cases.manage';

    /**
     * The public website and its CMS: pages, blog, media, SEO, tracking, publishing, the sign-in notice and the
     * website team (the marketing people who work in the Website studio). Owners and administrators.
     */
    case WebsiteManage = 'platform.website.manage';

    /**
     * The website's "talk to sales" enquiries (leads): see, update and export them. The sales side of the website.
     */
    case WebsiteLeads = 'platform.website.leads';

    /**
     * The smallest safe mapping of the SaaS-2 roles (docs/saas-5-decision-register.md D-S5-01),
     * extended by programme decision PD-02. Administrator keeps exactly what it had, plus the finer
     * capabilities its old ones covered; Owner is Administrator plus team management. Support and
     * compliance are unchanged. No capability grants anything inside a tenant.
     *
     * @return list<PlatformRole>
     */
    public function rolesGranting(): array
    {
        $owner = PlatformRole::Owner;
        $administrator = PlatformRole::Administrator;

        return match ($this) {
            self::TenantsView => [$owner, $administrator, PlatformRole::Support, PlatformRole::Compliance, PlatformRole::Sales, PlatformRole::CustomerSuccess, PlatformRole::Finance],
            self::TenantsManage => [$owner, $administrator],
            self::SupportManage => [PlatformRole::Support],
            self::ComplianceManage => [PlatformRole::Compliance],
            self::AuditView => [$owner, $administrator, PlatformRole::Compliance, PlatformRole::Finance],
            self::OperationsView => [$owner, $administrator, PlatformRole::Support, PlatformRole::CustomerSuccess],
            self::DeletionManage => [$owner, $administrator, PlatformRole::Compliance],
            self::CommercialManage => [$owner, $administrator],
            self::TenantsOnboard => [$owner, $administrator, PlatformRole::Sales, PlatformRole::CustomerSuccess],
            self::CommercialView => [$owner, $administrator, PlatformRole::Sales, PlatformRole::CustomerSuccess, PlatformRole::Finance],
            self::BillingManage => [$owner, $administrator, PlatformRole::Finance],
            self::AgreementsPropose => [$owner, $administrator, PlatformRole::Sales],
            self::AgreementsApprove => [$owner, $administrator, PlatformRole::Finance],
            self::TeamManage => [$owner],
            self::SupportCasesManage => [$owner, $administrator, PlatformRole::Support, PlatformRole::CustomerSuccess],
            self::WebsiteManage => [$owner, $administrator],
            self::WebsiteLeads => [$owner, $administrator, PlatformRole::Sales],
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::TenantsView => 'View tenants',
            self::TenantsManage => 'Manage tenants (lifecycle, ownership)',
            self::SupportManage => 'Request and use support access',
            self::ComplianceManage => 'Compliance exports',
            self::AuditView => 'View the platform audit',
            self::OperationsView => 'View operations',
            self::DeletionManage => 'Request, approve and cancel tenant deletion',
            self::CommercialManage => 'Manage the plan catalog, prices and subscriptions',
            self::TenantsOnboard => 'Create tenants and extend trials',
            self::CommercialView => 'View plans, prices, agreements, subscriptions, invoices and payments',
            self::BillingManage => 'Record payments, refunds and voids',
            self::AgreementsPropose => 'Propose commercial agreements',
            self::AgreementsApprove => 'Approve commercial agreements',
            self::TeamManage => 'Manage the platform team',
            self::SupportCasesManage => 'Work support cases',
            self::WebsiteManage => 'Manage the public website and its team',
            self::WebsiteLeads => 'Work the website\'s sales enquiries',
        };
    }
}
