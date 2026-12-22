<?php

namespace App\Enums;

/**
 * What just happened to a request to approve a salary (SalaryApprovalMoved).
 */
enum SalaryApprovalMove: string
{
    /** Sent by the recruiter, or approved at one level: it waits at the next one now. */
    case WaitsAtLevel = 'waits_at_level';

    /** The last level approved it. */
    case Approved = 'approved';

    case SentBack = 'sent_back';
}
