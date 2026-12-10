<?php

namespace App\Enums;

/**
 * Programme PB-015: which part of the product a support case is about.
 */
enum SupportModule: string
{
    case Requisitions = 'requisitions';
    case Candidates = 'candidates';
    case Pipeline = 'pipeline';
    case Interviews = 'interviews';
    case Offers = 'offers';
    case Joinings = 'joinings';
    case Communications = 'communications';
    case Automation = 'automation';
    case Ai = 'ai';
    case CareersPortal = 'careers_portal';
    case Integrations = 'integrations';
    case Reports = 'reports';
    case AccessAndSignIn = 'access';
    case Billing = 'billing';
    case Platform = 'platform';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Requisitions => 'Requisitions',
            self::Candidates => 'Candidates',
            self::Pipeline => 'Pipeline and applications',
            self::Interviews => 'Interviews',
            self::Offers => 'Offers',
            self::Joinings => 'Joinings',
            self::Communications => 'Email, SMS and WhatsApp',
            self::Automation => 'Automation',
            self::Ai => 'AI features',
            self::CareersPortal => 'Careers site and candidate portal',
            self::Integrations => 'API, webhooks and integrations',
            self::Reports => 'Reports and analytics',
            self::AccessAndSignIn => 'Users, roles and sign-in',
            self::Billing => 'Billing and subscription',
            self::Platform => 'Platform-wide',
            self::Other => 'Other',
        };
    }
}
