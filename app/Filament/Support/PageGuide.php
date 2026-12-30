<?php

namespace App\Filament\Support;

use App\Filament\Pages\AiCopilot;
use App\Filament\Pages\EmailServerCheck;
use App\Filament\Pages\EmployeeAssets;
use App\Filament\Pages\HumiqIntegration;
use App\Filament\Pages\IncentiveDashboard;
use App\Filament\Pages\InterviewWorkspace;
use App\Filament\Pages\Leaderboard;
use App\Filament\Pages\Pipeline;
use App\Filament\Pages\RecruitmentReports;
use App\Filament\Pages\SalaryApprovalLevelsPage;
use App\Filament\Pages\StatutoryRulesPage;
use App\Filament\Pages\TemplateLibrary;
use App\Filament\Pages\UpcomingJoiners;
use App\Filament\Resources\AutomationRules\AutomationRuleResource;
use App\Filament\Resources\CandidateApplications\CandidateApplicationResource;
use App\Filament\Resources\CandidateCommunications\CandidateCommunicationResource;
use App\Filament\Resources\CandidateJoinings\CandidateJoiningResource;
use App\Filament\Resources\Candidates\CandidateResource;
use App\Filament\Resources\CandidateSources\CandidateSourceResource;
use App\Filament\Resources\CommunicationTemplates\CommunicationTemplateResource;
use App\Filament\Resources\Departments\DepartmentResource;
use App\Filament\Resources\Designations\DesignationResource;
use App\Filament\Resources\EmployeeReferrals\EmployeeReferralResource;
use App\Filament\Resources\HireSeparations\HireSeparationResource;
use App\Filament\Resources\InformationSheets\InformationSheetResource;
use App\Filament\Resources\Interviewers\InterviewerResource;
use App\Filament\Resources\Interviews\InterviewResource;
use App\Filament\Resources\InterviewScorecards\InterviewScorecardResource;
use App\Filament\Resources\JobPostings\JobPostingResource;
use App\Filament\Resources\JoiningAssetRequests\JoiningAssetRequestResource;
use App\Filament\Resources\Locations\LocationResource;
use App\Filament\Resources\OfferLetterTemplates\OfferLetterTemplateResource;
use App\Filament\Resources\Offers\OfferResource;
use App\Filament\Resources\RecruiterActions\RecruiterActionResource;
use App\Filament\Resources\RecruiterIncentiveCalculations\RecruiterIncentiveCalculationResource;
use App\Filament\Resources\RecruiterIncentivePayments\RecruiterIncentivePaymentResource;
use App\Filament\Resources\RecruitmentDailyActivities\RecruitmentDailyActivityResource;
use App\Filament\Resources\RecruitmentDailyTargets\RecruitmentDailyTargetResource;
use App\Filament\Resources\RecruitmentFollowups\RecruitmentFollowupResource;
use App\Filament\Resources\RecruitmentIncentiveRules\RecruitmentIncentiveRuleResource;
use App\Filament\Resources\RecruitmentPipelineTemplates\RecruitmentPipelineTemplateResource;
use App\Filament\Resources\RecruitmentRejectionReasons\RecruitmentRejectionReasonResource;
use App\Filament\Resources\RecruitmentRequisitions\RecruitmentRequisitionResource;
use App\Filament\Resources\RecruitmentStages\RecruitmentStageResource;
use App\Filament\Resources\SalaryApprovals\SalaryApprovalResource;
use App\Filament\Resources\SalaryStructures\SalaryStructureResource;
use App\Filament\Resources\Shifts\ShiftResource;
use App\Filament\Resources\SigningAuthorities\SigningAuthorityResource;
use App\Filament\Resources\TalentPools\TalentPoolResource;
use App\Filament\Resources\Users\UserResource;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Resources\Resource;

/**
 * What each page is for and how it is used, in plain words, so nobody needs a manual (owner, 2026-12-18). One place
 * feeds three things: the line under a page's title with its "How it works" steps, the hiring journey in the top bar,
 * and the Hiring Guide page. Keyed by resource (its list page) or page class; a page without an entry shows nothing.
 *
 * @phpstan-type Guide array{purpose: string, steps: list<string>, next?: class-string<resource|Page>}
 */
class PageGuide
{
    /**
     * The hiring journey in order: the short name of the step, its page and the other pages that belong to it.
     *
     * @return list<array{label: string, page: class-string<resource|Page>, also: list<class-string<resource|Page>>}>
     */
    public static function journey(): array
    {
        return [
            ['label' => 'Requisition', 'page' => RecruitmentRequisitionResource::class, 'also' => [JobPostingResource::class]],
            ['label' => 'Candidates', 'page' => CandidateResource::class, 'also' => [InformationSheetResource::class, EmployeeReferralResource::class, TalentPoolResource::class]],
            ['label' => 'Screening', 'page' => CandidateApplicationResource::class, 'also' => [Pipeline::class]],
            ['label' => 'Interview', 'page' => InterviewResource::class, 'also' => [InterviewWorkspace::class]],
            ['label' => 'Offer', 'page' => OfferResource::class, 'also' => [SalaryApprovalResource::class]],
            ['label' => 'Joining', 'page' => CandidateJoiningResource::class, 'also' => [HireSeparationResource::class, JoiningAssetRequestResource::class, UpcomingJoiners::class, EmployeeAssets::class]],
        ];
    }

    /**
     * The journey's steps the signed-in person may open, with the one the given URL path belongs to marked.
     *
     * @return list<array{number: int, label: string, url: string, purpose: string, current: bool}>
     */
    public static function journeyFor(string $path): array
    {
        // Tenant-less pages (profile, MFA) have no organisation to link into.
        if (Filament::getTenant() === null) {
            return [];
        }

        $isOn = function (string $page) use ($path): bool {
            $own = trim((string) parse_url($page::getUrl(), PHP_URL_PATH), '/');

            return trim($path, '/') === $own || str_starts_with(trim($path, '/').'/', $own.'/');
        };

        $steps = [];

        foreach (self::journey() as $index => $step) {
            if (! $step['page']::canAccess()) {
                continue;
            }

            $steps[] = [
                'number' => $index + 1,
                'label' => $step['label'],
                'url' => $step['page']::getUrl(),
                'purpose' => self::for($step['page'])['purpose'] ?? '',
                'current' => collect([$step['page'], ...$step['also']])->contains($isOn),
            ];
        }

        return $steps;
    }

    /**
     * @param  class-string  $page
     * @return Guide|null
     */
    public static function for(string $page): ?array
    {
        return self::all()[$page] ?? null;
    }

    /**
     * The guide for the page being rendered: a list page shows its resource's guide, any other resource page none (a
     * record or a form speaks for itself).
     *
     * @param  array<int, string>  $scopes  the page's render-hook scopes: its own class, then its resource
     * @return Guide|null
     */
    public static function forScopes(array $scopes): ?array
    {
        foreach ($scopes as $scope) {
            if (is_subclass_of($scope, Resource::class)) {
                return is_a($scopes[0], $scope::getPages()['index']?->getPage() ?? '', true) ? self::for($scope) : null;
            }
        }

        return self::for($scopes[0] ?? '');
    }

    /**
     * The Hiring Guide's chapters after the journey itself.
     *
     * @return array<string, list<class-string<resource|Page>>>
     */
    public static function chapters(): array
    {
        return [
            'Every day' => [RecruiterActionResource::class, RecruitmentFollowupResource::class, RecruitmentDailyActivityResource::class, CandidateCommunicationResource::class, Pipeline::class, InterviewWorkspace::class, SalaryApprovalResource::class],
            'More ways to find people' => [InformationSheetResource::class, JobPostingResource::class, EmployeeReferralResource::class, TalentPoolResource::class],
            'Targets and incentives' => [RecruitmentDailyTargetResource::class, RecruitmentIncentiveRuleResource::class, RecruiterIncentiveCalculationResource::class, RecruiterIncentivePaymentResource::class],
            'Set up once' => [TemplateLibrary::class, DepartmentResource::class, DesignationResource::class, LocationResource::class, ShiftResource::class, InterviewerResource::class, InterviewScorecardResource::class, RecruitmentPipelineTemplateResource::class, CommunicationTemplateResource::class, OfferLetterTemplateResource::class, SigningAuthorityResource::class, SalaryStructureResource::class, StatutoryRulesPage::class, SalaryApprovalLevelsPage::class, UserResource::class],
        ];
    }

    /**
     * @return array<class-string, Guide>
     */
    public static function all(): array
    {
        return [
            // Requisition & sourcing
            RecruitmentRequisitionResource::class => [
                'purpose' => 'Every hire starts here: say which position you need, get it approved and open it.',
                'steps' => [
                    'Click "New requisition" and fill in the position, openings, skills, experience and budget.',
                    'Submit it for approval. Someone other than the requester approves it.',
                    'Use "Open" on the approved requisition. Recruiters can now add candidates to it.',
                    'Several recruiters can work on it. "Free" shows the openings no candidate takes up yet, and the requisition itself shows who holds the others.',
                    'When the last person has joined, use "Close".',
                    'The newest requisition is at the top. The tabs above the list show only the open, overdue, pending, closed or cancelled ones.',
                ],
                'next' => CandidateResource::class,
            ],
            JobPostingResource::class => [
                'purpose' => 'Put an open requisition on your career site so people can apply.',
                'steps' => [
                    'Create a posting for an open requisition and write the job description.',
                    'Publish it. The career site shows it at once.',
                    'People who apply appear under Applications & Screening.',
                    'Pause or unpublish the posting when you have enough applicants.',
                ],
                'next' => CandidateApplicationResource::class,
            ],
            EmployeeReferralResource::class => [
                'purpose' => 'Candidates recommended by employees, from referral to bonus.',
                'steps' => [
                    'Click "New referral", choose the position and enter the candidate\'s details and resume.',
                    'A recruiter starts the review, then accepts or rejects the referral.',
                    'An accepted referral continues as an application. Bonus eligibility is shown on the referral.',
                ],
                'next' => CandidateApplicationResource::class,
            ],
            TalentPoolResource::class => [
                'purpose' => 'Groups of good candidates to come back to when a similar position opens.',
                'steps' => [
                    'Create a pool, for example "Java developers, Pune".',
                    'Add candidates from the pool itself or from the Candidates list.',
                    'When a position opens, look here first and add the matching people to it.',
                ],
                'next' => RecruitmentRequisitionResource::class,
            ],

            // Candidates & screening
            CandidateResource::class => [
                'purpose' => 'Every person you may hire. Add each one once, then apply them to a position.',
                'steps' => [
                    'Click "New candidate". Fields with a red star are needed to shortlist someone.',
                    'If the person is already here, you are warned and can use the existing record.',
                    'Open the person and click "Apply to a position". Their page then holds every next step: stage, interview, offer and joining.',
                    'The phone, WhatsApp and email buttons beside a candidate open your own apps, with a message ready to send. Then say how it went, and it is saved in the timeline. Save your number and email in My Profile first.',
                ],
                'next' => CandidateApplicationResource::class,
            ],
            InformationSheetResource::class => [
                'purpose' => 'Let candidates fill in their own details on their phone. What they send comes straight to you.',
                'steps' => [
                    'Click "Send form to a candidate" to email or text them the link, or share "My form link" with anyone.',
                    'A link sent to one person works for 24 hours and closes once the form is in. Expired? Click "Send again".',
                    'The candidate fills in the form, takes a photo and signs. You get a notification.',
                    'Something missing or wrong, like the photo or the resume? Click "Ask for changes" and choose what. The link opens again for that only.',
                    'They are added to your candidates. If you chose a position, they are already applied to it.',
                    '"Check needed" means the mobile number or email already belongs to a candidate: say whether it is the same person.',
                    'Open the candidate and take them forward to interview.',
                ],
                'next' => CandidateApplicationResource::class,
            ],
            CandidateApplicationResource::class => [
                'purpose' => 'One row per candidate and position. Move each one forward a stage at a time.',
                'steps' => [
                    'Click "New application" to link a candidate to an open requisition.',
                    'Point at a row and choose "Move to next stage". Only the next stage is offered; save it to unlock the one after. After an interview the interviewer\'s feedback comes first, then choose: another round, the final round, or no further round. The offer stages change by themselves with the offer.',
                    'Once the profile is shortlisted, click "Schedule Interview". Before the first interview the candidate has to fill in the information form: send it from there, and schedule when it comes back. Later rounds do not ask for it.',
                    'Not going ahead? Put the application on hold, reject it or mark a dropout, always with a reason.',
                ],
                'next' => InterviewResource::class,
            ],
            Pipeline::class => [
                'purpose' => 'The same applications as a board: one column per stage, one card per candidate.',
                'steps' => [
                    'Narrow the board with the filters at the top.',
                    'Drag a card to the next column, or use "Move to next stage" on the card. Only interview rounds that are not needed can be skipped, the first interview needs the candidate\'s information form, and an interview stage needs the interviewer\'s feedback first.',
                    'Open a card to see the candidate\'s full history.',
                ],
                'next' => InterviewResource::class,
            ],

            // Interviews
            InterviewResource::class => [
                'purpose' => 'One row per candidate, showing the round to act on now. Schedule, record what happened and select the right person.',
                'steps' => [
                    'Click "New interview" and choose the application, round, interviewer, date and mode. For a first interview, the candidate\'s information form must be in.',
                    'Confirm it. "Reschedule" changes the time, the interviewer, or both, if someone cannot make it.',
                    'After the interview only its interviewer can add the feedback; they are told and reminded. On the interview\'s page they see where the candidate is now (stage, offer, joining date, never the salary offered), read the candidate\'s information form and resume (phone numbers, email and Aadhaar hidden) and the feedback of the other rounds, before and after theirs. In any round they can also propose the monthly net pay, as a reference for HR. Then complete it with the result.',
                    'Point at the row and choose "Schedule Next Round" to book the following one. The rounds go in turn, and the Final can follow any of them: after the first round you may book the second or the final, not the fourth. Finished rounds leave the list; the Rounds filter shows them again.',
                    'Use "Select Candidate" for the person you want to hire. They take up one opening of the requisition; when none is free, nobody else can be selected.',
                ],
                'next' => OfferResource::class,
            ],
            InterviewWorkspace::class => [
                'purpose' => 'Your interviews by day, with who is free and who is busy.',
                'steps' => [
                    'Check today\'s and the coming interviews.',
                    'Open a card to see the candidate. "Add Feedback" is there for the interviewer only, on their own interviews.',
                    'Use the calendar to find a free slot before you schedule.',
                ],
                'next' => InterviewResource::class,
            ],

            // Offer, joining & handover
            OfferResource::class => [
                'purpose' => 'Make the offer to a selected candidate and follow it until it is accepted.',
                'steps' => [
                    'Click "New offer" and enter the CTC (per year or per month), the valid-until date and the expected joining date.',
                    'Where your administrator has set who approves salaries, the whole salary goes to them first. They can change it. You are told once it is approved.',
                    'Check the offer letter and fill in what it still asks for, then use "Release Offer": the candidate gets an email with a private link. Without salary approval, releasing needs its own permission.',
                    'The candidate accepts or declines on that link, and the offer and the stage change by themselves. Use "Change Status" only for an answer given on paper or by phone, and "Request revision" if the terms change.',
                    'To send the link yourself, for example on WhatsApp, use "Copy offer link". Before answering, the candidate then enters a code we email them.',
                    'An accepted offer creates the joining record for you, and the candidate is emailed the form for their joining details.',
                ],
                'next' => CandidateJoiningResource::class,
            ],
            SalaryApprovalResource::class => [
                'purpose' => 'The salaries of selected candidates, approved level by level before the offer goes out.',
                'steps' => [
                    'Open a salary that waits for you: you see the CTC, every component, the company\'s contributions and the statutory items.',
                    'Use "Approve", or "Change and approve" to correct the pay first. "Send back" returns it to the recruiter with your reason.',
                    'It then goes to the next level. After the last one, the recruiter sends the offer with exactly the approved salary.',
                ],
                'next' => OfferResource::class,
            ],
            CandidateJoiningResource::class => [
                'purpose' => 'From accepted offer to first day, documents and hand-over to HR.',
                'steps' => [
                    '"Next step" says what each person needs now; point at a row for its buttons. The steps go in order. First the preboarding link: it is emailed when the offer is accepted; if it was not, use "Send preboarding link". Then "Confirm" the joining date.',
                    'Always use "Ask for assets" so the asset team gets the laptop, accounts and ID card ready. "Mark Joined" appears only when they say the assets are ready; someone with "Let a candidate go ahead" can let the person join first, with a reason.',
                    'The candidate fills in their details and uploads their documents by an emailed link, with reminders until they submit. The Documentation column shows how far they are.',
                    'Open "Onboarding details" and compare. A file sent under the wrong name, or one PDF with several papers: use "Sort documents". View each document: "Verify" it, or mark it as "Not correct" with the reason. Once all are checked, "Send back" asks the candidate for the wrong ones in one email. Then use "Verify details".',
                    'On the first day use "Mark Joined" with the date. It appears once everything is verified, and "Hand over to HumIQ" after it. If the person does not come, use "No Show" or "Dropout" under the three dots, with a reason.',
                    'Then hand the person over to HumIQ, or ask the manager who may do it. That is the last step: a button comes back only when HumIQ needs something once more.',
                    'Without HumIQ: mark the documents completed and use "Convert to Employee".',
                    'When every opening is filled, close the requisition.',
                ],
                'next' => RecruitmentRequisitionResource::class,
            ],
            HireSeparationResource::class => [
                'purpose' => 'People who joined and have left: how early (high alert within 10 days, medium within a month), and where HumIQ is with their exit.',
                'steps' => [
                    'Use "Raise separation" here or on the joining once the person has left: their last working day and why.',
                    'HumIQ\'s HR approves it, closes the employment and settles the full and final. You are told when they do, or why they did not.',
                    'Recorded by mistake, or the person stays? Use "Withdraw separation" while HumIQ has not acted on it.',
                    'An exit raised in HumIQ (a resignation, or by HR) appears here by itself, and the recruiter and hiring manager are told.',
                ],
                'next' => CandidateJoiningResource::class,
            ],
            JoiningAssetRequestResource::class => [
                'purpose' => 'The assets to get ready for each new joiner: who joins when, in which team, and what they need.',
                'steps' => [
                    '"To prepare" lists the joiners still waiting for their assets, the soonest joining first in the summary above.',
                    'Open one to see the person\'s position, team, manager, joining date and the assets asked for.',
                    'Use "Assets ready" when everything is ready, with what you gave (for example the laptop\'s serial number). The recruiter is told and may mark the person joined.',
                    'If something cannot be ready in time, use "Not ready yet" with the reason and the date it will be ready.',
                    'When a joiner drops out or does not come, the request is revoked and you are told: take back anything already given.',
                    'When someone you prepared assets for leaves, you are told their last working day and why, and again if the day moves or they stay after all. "Leaving" lists them: collect what was given.',
                    'Use "Update what was given" once the assets are ready to add a serial number or the official email you set up later.',
                ],
                'next' => UpcomingJoiners::class,
            ],
            UpcomingJoiners::class => [
                'purpose' => 'Everybody who accepted an offer and is still to join: when, in which team and department, under which manager, and whether their assets were asked for.',
                'steps' => [
                    '"Next 7 days" shows who joins in the coming week; "Assets not asked" shows those the recruiter has not asked you to prepare for yet.',
                    'Ask the recruiter of anyone you need to prepare for: the request comes to you in Joiner Assets.',
                    'Open a row with assets asked for to answer the request.',
                ],
                'next' => EmployeeAssets::class,
            ],
            EmployeeAssets::class => [
                'purpose' => 'The people hired through RMS who have joined: what they were given, their employee ID and official email, and when those leaving go.',
                'steps' => [
                    '"With assets" lists everyone you handed assets to, with the tag or serial number you noted.',
                    '"Leaving" lists everybody whose separation stands with a last working day ahead, assets recorded or not: collect their assets by the exit date. You are also told when a separation is raised in RMS or HumIQ.',
                    '"Left" lists those whose last working day has passed.',
                    'People hired before RMS, and assets given outside it, are in HumIQ\'s asset register.',
                ],
                'next' => JoiningAssetRequestResource::class,
            ],

            // Daily work
            RecruiterActionResource::class => [
                'purpose' => 'What needs your attention now.',
                'steps' => ['Start with the Critical and Overdue tabs. Within a tab the newest is at the top.', 'Open the record, do what it asks, then mark the action complete.', 'Dismiss what no longer applies, with a reason.'],
                'next' => RecruitmentFollowupResource::class,
            ],
            RecruitmentFollowupResource::class => [
                'purpose' => 'Calls and messages you promised to make, with their due time.',
                'steps' => ['Add a follow-up with a date whenever you agree to get back to someone.', 'Complete it once done and note the outcome.', 'Overdue follow-ups also show on the dashboard.'],
                'next' => CandidateApplicationResource::class,
            ],
            RecruitmentDailyActivityResource::class => [
                'purpose' => 'Your calls, line-ups and other work, day by day. Targets are measured against it.',
                'steps' => ['Log an activity right after it happens.', 'Compare the day with your target under Recruiter Targets.'],
                'next' => RecruitmentDailyTargetResource::class,
            ],
            CandidateCommunicationResource::class => [
                'purpose' => 'Every message sent to candidates and whether it arrived.',
                'steps' => ['Send a message from a ready template.', 'Check the status. Resend a message that failed.', 'Change the wording under Message Templates.'],
                'next' => CommunicationTemplateResource::class,
            ],

            // Targets & incentives
            RecruitmentDailyTargetResource::class => [
                'purpose' => 'What each recruiter is expected to achieve per day, week or month.',
                'steps' => ['Create a target for a recruiter and period.', 'Progress is counted from recorded activities and results.'],
                'next' => Leaderboard::class,
            ],
            RecruitmentIncentiveRuleResource::class => [
                'purpose' => 'How much a recruiter earns for a result, and when it becomes due.',
                'steps' => ['Create a rule: what triggers it, who gets it and the amount or slabs.', 'Under "Retention and attrition", say how long the hire must stay, and what is taken back from a hire who leaves early.', 'Activate it. New results are calculated with it automatically.'],
                'next' => RecruiterIncentiveCalculationResource::class,
            ],
            RecruiterIncentiveCalculationResource::class => [
                'purpose' => 'Incentives earned, from calculation to approval to payment.',
                'steps' => ['Check the calculated amounts and adjust one with a reason if needed.', 'When a hire leaves, the rule\'s retention or attrition clause takes its share back by itself, with the reason.', 'Approve them. Nobody approves their own.', 'Once paid, use "Record payment". It then shows in Payout History.'],
                'next' => RecruiterIncentivePaymentResource::class,
            ],
            RecruiterIncentivePaymentResource::class => [
                'purpose' => 'What has been paid to whom. Read only: payments are recorded on an approved incentive.',
                'steps' => ['To add a payment, open Incentive Calculations, choose an approved one and use "Record payment".'],
                'next' => RecruiterIncentiveCalculationResource::class,
            ],
            Leaderboard::class => [
                'purpose' => 'How recruiters compare on joinings, interviews and other results for a period.',
                'steps' => ['Choose the period.', 'Open Recruiter Targets to see what was expected of each person.'],
                'next' => RecruitmentDailyTargetResource::class,
            ],
            IncentiveDashboard::class => [
                'purpose' => 'Your earned, approved and paid incentives at a glance.',
                'steps' => ['Choose the period.', 'Open Incentive Calculations for the detail behind a figure.'],
                'next' => RecruiterIncentiveCalculationResource::class,
            ],

            // Insight
            RecruitmentReports::class => [
                'purpose' => 'Hiring numbers for any period: funnel, sources, time to hire and recruiter results.',
                'steps' => ['Choose a report and a period.', 'Filter by department or recruiter.', 'Export it if you need the figures elsewhere.'],
            ],
            AiCopilot::class => [
                'purpose' => 'Ask about your hiring data in your own words. It asks before it changes anything.',
                'steps' => ['Type a question, for example "Which offers expire this week?"', 'Check any action it proposes, then approve or decline it.'],
            ],

            // Templates & setup
            TemplateLibrary::class => [
                'purpose' => 'Ready-made templates for every step of hiring. Read one, add it with one click, then make it your own.',
                'steps' => ['Choose a kind: job descriptions, pipelines, messages, offer letters and more.', 'Open the preview, then use "Add to workspace". What you already have is never changed.', 'Open the added template and adapt the wording. Messages arrive as drafts: set them to Active when you are ready.'],
                'next' => CommunicationTemplateResource::class,
            ],
            CommunicationTemplateResource::class => [
                'purpose' => 'Ready wording for emails and messages to candidates.',
                'steps' => ['Write the message once and insert fields such as the candidate\'s name.', 'Activate it. It can then be picked when a message is sent.'],
                'next' => CandidateCommunicationResource::class,
            ],
            OfferLetterTemplateResource::class => [
                'purpose' => 'The design and wording of your offer letters.',
                'steps' => ['Start from the standard letter, add a ready one such as the "Full Employment Offer Letter" from the Template Library, or upload your own Word file.', 'Fill in the usual details once: probation, notice, working days. Say how many people sign, and who.', 'Keep the fields in ${…}; they are filled in for each offer. The "Placeholder guide" button lists every one, sorted into words, tables and pictures, and can be downloaded.', 'Say which positions get it. An offer takes the right letter by itself, and another one can be chosen for one person.'],
                'next' => OfferResource::class,
            ],
            SigningAuthorityResource::class => [
                'purpose' => 'The people who sign offer letters for the company, with their designation and signature.',
                'steps' => ['Add each person who may sign, with a photo or scan of the signature.', 'Open an offer letter template and say how many people sign it, and who they usually are.', 'Their signatures go into the letter when an offer is released. A draft shows only who will sign.'],
                'next' => OfferLetterTemplateResource::class,
            ],
            SalaryStructureResource::class => [
                'purpose' => 'How a CTC is split into Basic, HRA, allowances and statutory items. Offers work it out by themselves.',
                'steps' => ['Start from a ready structure, a copy of one of yours, or an empty list. Say whether an offer begins with a yearly CTC or with the amounts.', 'Choose the components and work out each one as a percentage, an amount or a formula.', 'Switch each statutory item on or off, and say which ones may be left out for one person.', 'Say which positions get it, or make it the default. Try it before you save.'],
                'next' => StatutoryRulesPage::class,
            ],
            StatutoryRulesPage::class => [
                'purpose' => 'The PF, ESI, gratuity, bonus, professional tax and labour welfare fund rules the salary breakup uses.',
                'steps' => ['Check the rules of your states with your payroll adviser: the figures come with the system and are not legal advice.', 'When a law changes, use "Change from a date" and enter the new figures.', 'Offers already released keep their breakup.'],
                'next' => SalaryStructureResource::class,
            ],
            SalaryApprovalLevelsPage::class => [
                'purpose' => 'Who approves a salary before it is offered, and in which order.',
                'steps' => ['Add a level for each approval and choose who decides there: people, a role, the recruiter\'s manager, or the interviewer of the final round.', 'Drag the levels into order. A salary goes to level 1 first.', 'Save. From then on, a recruiter can only offer a salary that every level has approved.'],
                'next' => SalaryApprovalResource::class,
            ],
            RecruitmentPipelineTemplateResource::class => [
                'purpose' => 'The stages a position goes through. Use different ones for different kinds of roles.',
                'steps' => ['Create a template and put the stages in order.', 'Set the one you use most as default.', 'Apply it to a requisition. Candidates then move through those stages one by one.'],
                'next' => RecruitmentStageResource::class,
            ],
            RecruitmentStageResource::class => [
                'purpose' => 'The building blocks for pipeline templates.',
                'steps' => ['Add a stage and link it to the standard stage it stands for.', 'Say what must be done before a candidate can enter it.', 'Use it in a pipeline template.'],
                'next' => RecruitmentPipelineTemplateResource::class,
            ],
            InterviewerResource::class => [
                'purpose' => 'The people who may be chosen as interviewers.',
                'steps' => ['Add an employee as interviewer.', 'They can now be picked when you schedule an interview.'],
                'next' => InterviewResource::class,
            ],
            InterviewScorecardResource::class => [
                'purpose' => 'What each kind of interview round is rated on, and the rating a candidate needs to go ahead.',
                'steps' => ['Open a round type, such as the HR Round, and set its factors and their weightage. Together they make 100%.', 'Say how much the round counts in the final rating, and a minimum of its own if it needs one.', 'Set the pass mark. Below it, a candidate cannot go to the next round or be selected, unless someone with override permission allows it with a reason.', 'Choose the round type when you schedule an interview. The interviewer then rates exactly those factors.'],
                'next' => InterviewResource::class,
            ],
            CandidateSourceResource::class => [
                'purpose' => 'Where candidates come from, such as job portals, referrals or walk-ins.',
                'steps' => ['Add each source you use.', 'Deactivate one you no longer use; old records keep it.'],
            ],
            RecruitmentRejectionReasonResource::class => [
                'purpose' => 'The reasons offered when a candidate is rejected or drops out.',
                'steps' => ['Keep the list short and clear, so reports stay meaningful.'],
            ],
            AutomationRuleResource::class => [
                'purpose' => 'Let the system do routine steps: when something happens, do this.',
                'steps' => ['Start from a ready automation or create a rule.', 'Choose the trigger, the conditions and the actions.', 'Try it with a dry run before you activate it.'],
            ],

            // Organisation
            DepartmentResource::class => ['purpose' => 'Your departments, used on requisitions and employees.', 'steps' => ['Add each department once.', 'Archive one that is no longer used; history keeps its name.']],
            DesignationResource::class => ['purpose' => 'Job titles, used on requisitions, offers and employees.', 'steps' => ['Add each title once.', 'Archive one that is no longer used; history keeps its name.']],
            LocationResource::class => ['purpose' => 'Your offices, used on requisitions and offers.', 'steps' => ['Add each office with its city.', 'Archive one that is no longer used; history keeps its name.']],
            ShiftResource::class => ['purpose' => 'Working hours people are hired for, chosen on a requisition.', 'steps' => ['Add each shift with the same code and timings it has in HumIQ.', 'Archive one that is no longer used; history keeps its name.']],
            UserResource::class => ['purpose' => 'Who can sign in and what they may do.', 'steps' => ['Invite a person by email and give them a role.', 'Change the role when their work changes.', 'Suspend access when someone leaves.']],
            EmailServerCheck::class => ['purpose' => 'Checks that the mail settings of this install are right and that email goes out.', 'steps' => ['Check the settings in use: they come from the server\'s .env file.', 'Use "Test connection" to connect and sign in to the mail server, then "Send test email" to an address you can open.', 'Read the answer in the list below. A line with an error says what to check; click it for the mail server\'s whole answer.']],
            HumiqIntegration::class => ['purpose' => 'Connects RecruitmentEdge to HumIQ, so people who join are handed over to HR.', 'steps' => ['Enter the connection details from HumIQ and test them.', 'Hand over a selected candidate from their joining record, once their documents and details are verified.'], 'next' => CandidateJoiningResource::class],
        ];
    }
}
