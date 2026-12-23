<?php

namespace App\Services\Automation;

use App\Filament\Resources\CandidateApplications\CandidateApplicationResource;
use App\Filament\Resources\CandidateCommunications\CandidateCommunicationResource;
use App\Filament\Resources\CandidateJoinings\CandidateJoiningResource;
use App\Filament\Resources\EmployeeReferrals\EmployeeReferralResource;
use App\Filament\Resources\HiringRisks\HiringRiskResource;
use App\Filament\Resources\InformationSheets\InformationSheetResource;
use App\Filament\Resources\Interviews\InterviewResource;
use App\Filament\Resources\JobPostings\JobPostingResource;
use App\Filament\Resources\JoiningAssetRequests\JoiningAssetRequestResource;
use App\Filament\Resources\Offers\OfferResource;
use App\Filament\Resources\RecruiterIncentiveCalculations\RecruiterIncentiveCalculationResource;
use App\Filament\Resources\RecruitmentDailyTargets\RecruitmentDailyTargetResource;
use App\Filament\Resources\RecruitmentRequisitions\RecruitmentRequisitionResource;
use App\Filament\Resources\SalaryApprovals\SalaryApprovalResource;
use App\Models\CandidateApplication;
use App\Models\CandidateCommunication;
use App\Models\CandidateInformationSheet;
use App\Models\CandidateJoining;
use App\Models\EmployeeReferral;
use App\Models\HiringRisk;
use App\Models\Interview;
use App\Models\JobPosting;
use App\Models\JoiningAssetRequest;
use App\Models\Offer;
use App\Models\RecruiterIncentiveCalculation;
use App\Models\RecruitmentDailyTarget;
use App\Models\RecruitmentRequisition;
use App\Models\SalaryApproval;
use Illuminate\Database\Eloquent\Model;

/**
 * The "take action" link for an automation subject: the existing resource page that already
 * manages that record (and applies its own authorization).
 */
final class AutomationLinks
{
    public static function for(?Model $subject): ?string
    {
        return match (true) {
            $subject instanceof CandidateApplication => CandidateApplicationResource::getUrl('view', ['record' => $subject]),
            $subject instanceof Interview => InterviewResource::getUrl('view', ['record' => $subject]),
            $subject instanceof Offer => OfferResource::getUrl('view', ['record' => $subject]),
            $subject instanceof SalaryApproval => SalaryApprovalResource::getUrl('view', ['record' => $subject]),
            $subject instanceof CandidateJoining => CandidateJoiningResource::getUrl('view', ['record' => $subject]),
            $subject instanceof JoiningAssetRequest => JoiningAssetRequestResource::getUrl('view', ['record' => $subject]),
            $subject instanceof RecruitmentRequisition => RecruitmentRequisitionResource::getUrl('view', ['record' => $subject]),
            $subject instanceof EmployeeReferral => EmployeeReferralResource::getUrl('view', ['record' => $subject]),
            $subject instanceof CandidateCommunication => CandidateCommunicationResource::getUrl('view', ['record' => $subject]),
            $subject instanceof RecruiterIncentiveCalculation => RecruiterIncentiveCalculationResource::getUrl('view', ['record' => $subject]),
            $subject instanceof RecruitmentDailyTarget => RecruitmentDailyTargetResource::getUrl('view', ['record' => $subject]),
            $subject instanceof CandidateInformationSheet => InformationSheetResource::getUrl('view', ['record' => $subject]),
            $subject instanceof JobPosting => JobPostingResource::getUrl('view', ['record' => $subject]),
            $subject instanceof HiringRisk => $subject->requisition_id !== null
                ? RecruitmentRequisitionResource::getUrl('intelligence', ['record' => $subject->requisition_id])
                : HiringRiskResource::getUrl('index'),
            default => null,
        };
    }
}
