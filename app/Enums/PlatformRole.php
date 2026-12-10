<?php

namespace App\Enums;

/**
 * SaaS-2: the platform plane's roles — people who operate Recruitment Edge itself. They are never
 * tenant roles: holding one grants no membership, no tenant role and no access to any tenant's
 * data. Tenant data is reached only through a tenant's own, time-bound support grant (SaaS-5 builds
 * the console that uses it).
 *
 * Programme Phase 2 (PD-02): Owner, Sales, Customer Success and Finance complete the business team.
 * What each may do is PlatformCapability::rolesGranting(); none of them reaches candidate data.
 */
enum PlatformRole: string
{
    case Administrator = 'administrator';
    case Support = 'support';
    case Compliance = 'compliance';
    case Owner = 'owner';
    case Sales = 'sales';
    case CustomerSuccess = 'customer_success';
    case Finance = 'finance';

    public function label(): string
    {
        return match ($this) {
            self::Administrator => 'Platform administrator',
            self::Support => 'Support operator',
            self::Compliance => 'Compliance operator',
            self::Owner => 'Platform owner',
            self::Sales => 'Sales',
            self::CustomerSuccess => 'Customer success',
            self::Finance => 'Finance',
        };
    }

    /**
     * Roles only an owner may grant or revoke, and that two people should hold before either is
     * removed: they carry every commercial and tenant-lifecycle power.
     */
    public function isPrivileged(): bool
    {
        return in_array($this, [self::Owner, self::Administrator], true);
    }
}
