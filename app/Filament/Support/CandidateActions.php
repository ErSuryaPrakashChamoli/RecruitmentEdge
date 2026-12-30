<?php

namespace App\Filament\Support;

use App\Filament\Resources\CandidateApplications\Actions\ApplicationActions;
use App\Filament\Resources\CandidateApplications\CandidateApplicationResource;
use App\Filament\Resources\CandidateApplications\Tables\CandidateApplicationsTable;
use App\Filament\Resources\CandidateJoinings\Actions\AskForHandOverAction;
use App\Filament\Resources\CandidateJoinings\Actions\HandOverToHumiqAction;
use App\Filament\Resources\CandidateJoinings\Actions\RequestPreboardingAction;
use App\Filament\Resources\CandidateJoinings\Actions\SendLateDocumentsAction;
use App\Filament\Resources\CandidateJoinings\Actions\SendSignedLetterAction;
use App\Filament\Resources\CandidateJoinings\Actions\VerifyJoiningDetailsAction;
use App\Filament\Resources\CandidateJoinings\Tables\CandidateJoiningsTable;
use App\Filament\Resources\Candidates\CandidateResource;
use App\Filament\Resources\Interviews\Tables\InterviewsTable;
use App\Filament\Resources\JoiningAssetRequests\Actions\JoinerAssetActions;
use App\Filament\Resources\Offers\Actions\SalaryApprovalActions;
use App\Filament\Resources\Offers\Tables\OffersTable;
use App\Filament\Resources\RecruitmentFollowups\Tables\RecruitmentFollowupsTable;
use App\Models\CandidateApplication;
use App\Models\CandidateJoining;
use App\Models\Interview;
use App\Models\Offer;
use App\Models\RecruitmentFollowup;
use App\Services\SalaryApprovals\SalaryApprovals;
use Filament\Actions\Action;
use Illuminate\Database\Eloquent\Model;

/**
 * Everything that can be done with a candidate, in one list (owner, 2026-12-18: "all the details and action to be taken
 * on the candidate in that page only"). The application cards on the candidate page (App\Livewire\ApplicationWorkspace)
 * render these actions, and the command search (App\Livewire\CommandPalette) offers them by name. The actions are the
 * same builders as on the module lists, so each rule stays in one place.
 *
 * An action's name here is its own name, prefixed with the kind of record it works on unless that is the application.
 *
 * @phpstan-type Entry array{type: string, title: string, keywords: string, permission: string, action: Action}
 */
class CandidateActions
{
    /**
     * The kinds of record below an application, each with the ability that shows its actions.
     *
     * @var array<string, array{model: class-string<Model>, relation: ?string, ability: string}>
     */
    public const array TYPES = [
        'application' => ['model' => CandidateApplication::class, 'relation' => null, 'ability' => 'view'],
        'interview' => ['model' => Interview::class, 'relation' => 'interviews', 'ability' => 'update'],
        'offer' => ['model' => Offer::class, 'relation' => 'offers', 'ability' => 'view'],
        'joining' => ['model' => CandidateJoining::class, 'relation' => 'joining', 'ability' => 'update'],
        'followup' => ['model' => RecruitmentFollowup::class, 'relation' => 'followups', 'ability' => 'update'],
    ];

    /**
     * Actions on an application and its interviews, offers, joining and follow-ups, by name.
     *
     * @return array<string, Entry>
     */
    public static function all(): array
    {
        // Whoever manages an offer releases it once its salary is approved, where the administrator set who approves.
        $salariesAreApproved = app(SalaryApprovals::class)->areNeeded();

        return [
            ...self::entries('application', [
                [CandidateApplicationsTable::advanceStageAction(), 'Move to next stage', 'advance progress shortlist screening pipeline stage', 'pipeline.transition'],
                [ApplicationActions::scheduleInterview(), 'Schedule interview', 'book new create interview round meeting', 'interviews.manage'],
                [ApplicationActions::inviteToSelfSchedule(), 'Invite to self-schedule an interview', 'slot link candidate picks time', 'interview-slots.manage'],
                [InterviewRatings::action(), 'See interview ratings', 'score factors weightage pass mark rounds feedback review', 'interviews.manage'],
                [InterviewRatings::allowAction(), 'Let a low-rated candidate go ahead', 'allow permission override exception rating pass mark', 'pipeline.override'],
                [ApplicationActions::selectCandidate(), 'Select candidate', 'final choose hire selected', 'pipeline.transition'],
                [CandidateApplicationsTable::raiseOfferAction(), 'Raise offer', 'new create make offer letter salary ctc', 'offers.manage'],
                [ApplicationActions::addFollowup(), 'Add follow-up', 'new create reminder call task callback', 'followups.manage'],
                [ApplicationActions::updateNextFollowup(), 'Change next follow-up date', 'update reminder remarks', 'candidates.update'],
                [CandidateApplicationsTable::holdAction(), 'Put application on hold', 'pause wait', 'candidates.update'],
                [CandidateApplicationsTable::reactivateAction(), 'Reactivate application', 'resume reopen restart', 'candidates.update'],
                [CandidateApplicationsTable::rejectAction(), 'Reject candidate', 'decline not suitable unfit regret', 'candidates.update'],
                [CandidateApplicationsTable::dropoutAction(), 'Mark candidate as dropout', 'withdrew backed out not interested', 'candidates.update'],
                [CandidateApplicationsTable::moveToRequisitionAction(), 'Move to another requisition', 'transfer change position', 'candidates.update'],
                [CandidateApplicationsTable::reassignRecruiterAction(), 'Reassign recruiter', 'change owner transfer', 'candidates.reassign'],
                [ApplicationActions::talentSignal(), 'See Talent Signal', 'match fit score intelligence', 'intelligence.view'],
            ]),
            ...self::entries('interview', [
                // Confirming has no form; on this page it asks first.
                [InterviewsTable::confirmAction()->requiresConfirmation(), 'Confirm interview', 'attendance accepted', 'interviews.manage'],
                [InterviewsTable::rescheduleAction(), 'Reschedule interview', 'change date time postpone', 'interviews.manage'],
                [InterviewsTable::addFeedbackAction(), 'Add interview feedback', 'rating score review comments', 'interviews.manage'],
                [InterviewsTable::completeAction(), 'Complete interview', 'result pass fail done cleared', 'interviews.manage'],
                [InterviewsTable::holdAction(), 'Put interview on hold', 'pause', 'interviews.manage'],
                [InterviewsTable::noShowAction(), 'Mark interview as no-show', 'absent did not attend', 'interviews.manage'],
                [InterviewsTable::cancelAction(), 'Cancel interview', 'call off', 'interviews.manage'],
            ]),
            ...self::entries('offer', [
                ...($salariesAreApproved ? [
                    [SalaryApprovalActions::send(), 'Send salary for approval', 'approve ctc breakup salary manager offer hierarchy levels', 'offers.manage'],
                    [SalaryApprovalActions::addProofs(), 'Add supporting documents to the salary', 'payslip salary slip bank statement proof upload update approval', 'offers.manage'],
                    [SalaryApprovalActions::takeBack(), 'Take salary back from approval', 'change approved salary cancel approval ctc', 'offers.manage'],
                ] : []),
                [OffersTable::releaseAction(), 'Release offer', 'send approve issue offer letter', $salariesAreApproved ? 'offers.manage' : 'offers.release'],
                [OffersTable::sendOfferLinkAction(), 'Send offer link again', 'resend email candidate accept decline answer', 'offers.manage'],
                [OffersTable::copyOfferLinkAction(), 'Copy offer link', 'share whatsapp url candidate accept decline', 'offers.manage'],
                [OffersTable::changeStatusAction(), 'Update offer status', 'change accepted rejected declined negotiation', 'offers.manage'],
                [OffersTable::chooseOfferLetterAction(), 'Choose offer letter', 'select template format', 'offers.manage'],
                [OffersTable::customizeOfferLetterAction(), 'Edit offer letter', 'customize customise wording template', 'offer-letters.manage'],
                [OffersTable::requestRevisionAction(), 'Revise offer', 'request revision change salary ctc terms', 'offers.manage'],
                [OffersTable::downloadOfferLetterAction(), 'Download offer letter', 'pdf print', 'offers.manage'],
            ]),
            ...self::entries('joining', [
                [CandidateJoiningsTable::onboardingDetailsAction(), 'Onboarding details', 'kyc pan aadhaar passport national id family address education experience shift manager employment joining', 'joining.confirm'],
                [RequestPreboardingAction::make(), 'Send preboarding link', 'ask candidate joining form details documents kyc email', 'joining.confirm'],
                [VerifyJoiningDetailsAction::make(), 'Verify joining details', 'check approve kyc onboarding preboarding documentation', 'joining.confirm'],
                [JoinerAssetActions::askAction(), 'Ask the asset team for assets', 'laptop system email account id card access seat it assets ready joining', 'joining.confirm'],
                [CandidateJoiningsTable::confirmAction()->requiresConfirmation(), 'Confirm joining', 'joining date doj confirmed', 'joining.confirm'],
                [CandidateJoiningsTable::markJoinedAction(), 'Mark candidate as joined', 'onboard joined doj', 'joining.confirm'],
                [CandidateJoiningsTable::markDocumentsCompletedAction(), 'Mark documents completed', 'verified papers joining', 'joining.confirm'],
                [CandidateJoiningsTable::markOnboardingCompletedAction(), 'Mark onboarding completed', 'induction joining', 'joining.confirm'],
                [CandidateJoiningsTable::convertToEmployeeAction(), 'Convert to employee', 'create employee record', 'employees.convert'],
                [HandOverToHumiqAction::make(), 'Hand over to HumIQ', 'handover hcm hrms send employee', 'joining.confirm'],
                [SendSignedLetterAction::make(), 'Send signed letter to HumIQ', 'handover hcm hrms signature signed offer letter', 'joining.confirm'],
                [SendLateDocumentsAction::make(), 'Send missing documents to HumIQ', 'handover hcm hrms experience letter proof not received', 'joining.confirm'],
                [AskForHandOverAction::make(), 'Ask to hand over to HumIQ', 'handover hcm hrms request manager send again correction corrected', 'joining.confirm'],
                [CandidateJoiningsTable::markNoShowAction(), 'Mark joining as no-show', 'did not join absent', 'joining.confirm'],
                [CandidateJoiningsTable::markDropoutAction(), 'Mark dropout before joining', 'backed out did not join', 'joining.confirm'],
            ]),
            ...self::entries('followup', [
                [RecruitmentFollowupsTable::completeAction(), 'Complete follow-up', 'done called outcome', 'followups.manage'],
                [RecruitmentFollowupsTable::markMissedAction(), 'Mark follow-up as missed', 'not done', 'followups.manage'],
                [RecruitmentFollowupsTable::cancelAction(), 'Cancel follow-up', 'remove reminder', 'followups.manage'],
            ]),
        ];
    }

    /**
     * The record an action works on when it isn't the application itself: its relation on the application.
     */
    public static function typeOf(string $actionName): string
    {
        foreach (array_keys(self::TYPES) as $type) {
            if ($type !== 'application' && str_starts_with($actionName, $type) && ctype_upper(substr($actionName, strlen($type), 1))) {
                return $type;
            }
        }

        return 'application';
    }

    /**
     * Where the action is ready to use: the candidate's page, with the action open on the right application. An action
     * that is a page of its own (Raise offer) links there; one without a form or question only opens the page.
     */
    public static function url(string $name, Action $action, Model $record): string
    {
        $application = $record instanceof CandidateApplication ? $record : $record->getRelationValue('candidateApplication');

        if (filled($url = $action->getUrl())) {
            return $url;
        }

        return CandidateResource::getUrl('view', [
            'record' => $application->candidate_id,
            'action' => $name,
            'actionComponent' => "application-{$application->getKey()}",
            ...($record instanceof CandidateApplication ? [] : ['actionArguments' => ['record' => $record->getKey()]]),
        ]);
    }

    /**
     * Whether the signed-in person sees the applications these actions belong to at all.
     */
    public static function available(): bool
    {
        return CandidateApplicationResource::canAccess() && CandidateResource::canAccess();
    }

    /**
     * @param  list<array{0: Action, 1: string, 2: string, 3: string}>  $definitions
     * @return array<string, Entry>
     */
    private static function entries(string $type, array $definitions): array
    {
        $entries = [];

        foreach ($definitions as [$action, $title, $keywords, $permission]) {
            $name = $type === 'application' ? $action->getName() : $type.ucfirst($action->getName());

            $entries[$name] = [
                'type' => $type,
                'title' => $title,
                'keywords' => $keywords,
                'permission' => $permission,
                'action' => $action->name($name)->authorize(self::TYPES[$type]['ability']),
            ];
        }

        return $entries;
    }
}
