<?php

namespace App\Enums;

/**
 * Why an incentive's amount changed after it was priced. A recovery is written by the rule's retention or attrition
 * clause when the hire leaves (and returned the same way if the separation is withdrawn); it always names the
 * separation (recruiter_incentive_adjustments.hire_separation_id).
 */
enum IncentiveAdjustmentType: string
{
    case Correction = 'correction';
    case Reversal = 'reversal';
    case Recovery = 'recovery';

    public function label(): string
    {
        return match ($this) {
            self::Correction => 'Correction',
            self::Reversal => 'Reversal',
            self::Recovery => 'Hire left (retention / attrition)',
        };
    }
}
