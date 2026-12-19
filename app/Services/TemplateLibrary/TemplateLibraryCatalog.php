<?php

namespace App\Services\TemplateLibrary;

use App\Enums\CandidateStage;
use App\Enums\RejectionCategory;
use App\Enums\StageRequirement;
use App\Enums\StageType;
use App\Enums\TemplateLibraryCategory;
use App\Models\CandidateSource;
use App\Services\Automation\AutomationTemplateCatalog;
use App\Services\InterviewerImportService;
use Illuminate\Support\Collection;

/**
 * What the Template Library offers, as data. Adding a template to a workspace is
 * TemplateLibraryService's job; nothing here touches the database.
 *
 * `key` is stable: it names the template on the page and, where the record has a key, slug or code
 * of its own, identifies it in the workspace. `aliases` are the names the same thing already has in
 * RecruitmentReferenceDataSeeder's starter data, so it is never added a second time.
 */
class TemplateLibraryCatalog
{
    /**
     * Stages a library pipeline uses beyond the canonical ones, defined as in the starter data.
     *
     * @var array<string, array<string, mixed>>
     */
    public const array EXTRA_STAGES = [
        'technical_assessment' => ['name' => 'Technical Assessment', 'stage_type' => StageType::Assessment, 'milestone' => CandidateStage::Screened, 'sla_hours' => 72, 'requires_candidate_action' => true, 'requirements' => [StageRequirement::Email->value], 'candidate_label' => 'Assessment'],
        'aptitude_test' => ['name' => 'Aptitude Test', 'stage_type' => StageType::Assessment, 'milestone' => CandidateStage::Screened, 'sla_hours' => 48, 'requires_candidate_action' => true, 'candidate_label' => 'Aptitude Test'],
        'group_discussion' => ['name' => 'Group Discussion', 'stage_type' => StageType::Interview, 'milestone' => CandidateStage::Interview1, 'is_interview_stage' => true, 'candidate_label' => 'Group Discussion'],
    ];

    public function __construct(
        private readonly MessageTemplateContent $messages,
        private readonly OfferLetterContent $offerLetters,
        private readonly JobDescriptionContent $jobDescriptions,
        private readonly AutomationTemplateCatalog $automations,
    ) {}

    /**
     * @return Collection<string, array<string, mixed>> keyed by template key; each has key, name and use_when
     */
    public function templates(TemplateLibraryCategory $category): Collection
    {
        return collect(match ($category) {
            TemplateLibraryCategory::JobDescriptions => $this->jobDescriptions->all(),
            TemplateLibraryCategory::CandidateSources => $this->candidateSources(),
            TemplateLibraryCategory::Pipelines => $this->pipelines(),
            TemplateLibraryCategory::Messages => $this->messages->all(),
            TemplateLibraryCategory::RejectionReasons => $this->rejectionReasons(),
            TemplateLibraryCategory::OfferLetters => $this->offerLetters->all(),
            TemplateLibraryCategory::Automation => $this->automations(),
            TemplateLibraryCategory::ImportFiles => $this->importFiles(),
        })->keyBy('key');
    }

    /**
     * @return array<int, array{key: string, name: string, use_when: string, records: array<int, array{code: string, name: string, aliases: array<int, string>}>}>
     */
    private function candidateSources(): array
    {
        $source = fn (string $name, string $code, array $aliases = []): array => compact('code', 'name', 'aliases');

        return [
            [
                'key' => 'job_portals',
                'name' => 'Job portals',
                'use_when' => 'Use these for applicants and profiles that come from a job site.',
                'records' => [
                    $source('Naukri', 'SRC-NAUKRI', ['Naukri.com']),
                    $source('LinkedIn', 'SRC-LINKEDIN'),
                    $source('Indeed', 'SRC-INDEED'),
                    $source('Apna', 'SRC-APNA'),
                    $source('Shine', 'SRC-SHINE', ['Shine.com']),
                    $source('Foundit', 'SRC-FOUNDIT', ['Monster', 'Foundit (Monster)']),
                ],
            ],
            [
                'key' => 'people_and_referrals',
                'name' => 'Referrals and internal moves',
                'use_when' => 'Use these for people your own employees bring, and for staff who move or come back.',
                'records' => [
                    // The application finds this source by its code (referrals), so it keeps that code.
                    $source('Employee Referral', CandidateSource::CODE_EMPLOYEE_REFERRAL),
                    $source('Internal Job Posting', 'SRC-INTERNAL-JOB'),
                    $source('Rehire', 'SRC-REHIRE'),
                ],
            ],
            [
                'key' => 'on_ground',
                'name' => 'Walk-ins, campus and events',
                'use_when' => 'Use these when you meet candidates face to face.',
                'records' => [
                    $source('Walk-in', 'SRC-WALK-IN', ['Walk in']),
                    $source('Campus', 'SRC-CAMPUS', ['Campus Hiring', 'Campus Placement']),
                    $source('Job Fair', 'SRC-JOB-FAIR'),
                ],
            ],
            [
                'key' => 'online_and_partners',
                'name' => 'Online and partners',
                'use_when' => 'Use these for your own careers page, social media posts and recruitment agencies.',
                'records' => [
                    // Careers-page applications look this source up by its code.
                    $source('Career Site', CandidateSource::CODE_WEBSITE, ['Website', 'Careers Page']),
                    $source('Social Media', 'SRC-SOCIAL-MEDIA'),
                    $source('Consultant / Agency', 'SRC-AGENCY', ['Agency', 'Consultant', 'Consultancy']),
                ],
            ],
        ];
    }

    /**
     * Stage codes in canonical order: PipelineTemplateService refuses a stage whose milestone comes
     * before the previous one's. Candidates move one stage at a time, so every stage listed is one
     * the team really works through.
     *
     * @return array<int, array{key: string, name: string, use_when: string, aliases: array<int, string>, stages: array<string, int|null>}>
     */
    private function pipelines(): array
    {
        return [
            [
                'key' => 'standard-hiring',
                'name' => 'Standard Hiring',
                'use_when' => 'Use it for most office roles: one screening call, two interviews and an offer.',
                'aliases' => [],
                'stages' => ['sourced' => null, 'connected' => 24, 'screened' => 48, 'shortlisted' => 48, 'interview_scheduled' => 48, 'interview_1' => 72, 'interview_2' => 72, 'selected' => 48, 'offer_released' => 72, 'offer_accepted' => null, 'joining_confirmed' => null, 'joined' => null],
            ],
            [
                'key' => 'high-volume-hiring',
                'name' => 'High-Volume Hiring',
                'use_when' => 'Use it for BPO, retail and field teams, where you hire many people quickly with one interview.',
                'aliases' => ['High Volume Hiring'],
                'stages' => ['sourced' => null, 'contact_attempted' => 24, 'connected' => 24, 'screened' => 24, 'interview_scheduled' => 24, 'interview_1' => 24, 'selected' => 24, 'offer_released' => 48, 'offer_accepted' => null, 'joining_confirmed' => null, 'joined' => null],
            ],
            [
                'key' => 'campus-hiring',
                'name' => 'Campus Hiring',
                'use_when' => 'Use it for freshers: an aptitude test and a group discussion before the final interview.',
                'aliases' => ['Campus / Fresher Hiring'],
                'stages' => ['sourced' => null, 'interested' => null, 'aptitude_test' => null, 'shortlisted' => 48, 'group_discussion' => null, 'final_interview' => 48, 'selected' => 48, 'offer_released' => 72, 'offer_accepted' => null, 'joined' => null],
            ],
            [
                'key' => 'technology-hiring',
                'name' => 'Technology Hiring',
                'use_when' => 'Use it for developers and other specialists, with an assessment before the interviews.',
                'aliases' => ['IT Hiring'],
                'stages' => ['sourced' => null, 'connected' => 24, 'interested' => null, 'screened' => 48, 'technical_assessment' => null, 'shortlisted' => 48, 'interview_scheduled' => 48, 'interview_1' => 72, 'interview_2' => 72, 'final_interview' => 72, 'selected' => 48, 'offer_released' => 72, 'offer_accepted' => null, 'joining_confirmed' => null, 'joined' => null],
            ],
            [
                'key' => 'leadership-hiring',
                'name' => 'Leadership Hiring',
                'use_when' => 'Use it for senior roles: three interviews, then a negotiated offer before release.',
                'aliases' => ['Leadership and Executive Hiring', 'Executive Hiring'],
                'stages' => ['sourced' => null, 'connected' => 48, 'interested' => null, 'screened' => 72, 'shortlisted' => 72, 'interview_scheduled' => 72, 'interview_1' => 120, 'interview_2' => 120, 'final_interview' => 120, 'selected' => 72, 'offer_initiated' => 72, 'offer_released' => 120, 'offer_accepted' => null, 'joining_confirmed' => null, 'joined' => null, 'documents_completed' => null, 'onboarding_completed' => null],
            ],
        ];
    }

    /**
     * @return array<int, array{key: string, name: string, use_when: string, records: array<int, array{code: string, name: string, category: RejectionCategory, aliases: array<int, string>}>}>
     */
    private function rejectionReasons(): array
    {
        $set = fn (string $key, string $name, string $useWhen, RejectionCategory $category, array $reasons): array => [
            'key' => $key,
            'name' => $name,
            'use_when' => $useWhen,
            'records' => array_map(fn (array $reason): array => ['code' => $reason[0], 'name' => $reason[1], 'category' => $category, 'aliases' => $reason[2] ?? []], $reasons),
        ];

        return [
            $set('screening', 'Screening reasons', 'Use these before the interview, when the profile or the expectations do not match.', RejectionCategory::General, [
                ['RSN-SKILLS', 'Skills Mismatch'],
                ['RSN-EXPERIENCE', 'Experience Mismatch'],
                ['RSN-QUALIFICATION', 'Qualification Mismatch'],
                ['RSN-SALARY', 'Salary Expectation Too High', ['Salary Issue']],
                ['RSN-LOCATION', 'Location Not Suitable', ['Location Issue']],
                ['RSN-NOTICE', 'Notice Period Too Long', ['Notice Period']],
                ['RSN-NOT-INTERESTED', 'Not Interested'],
                ['RSN-NO-RESPONSE', 'No Response'],
                ['RSN-POSITION-CLOSED', 'Position Filled or Closed'],
            ]),
            $set('interview', 'Interview reasons', 'Use these after an interview, so that managers see which skill was missing.', RejectionCategory::Interview, [
                ['RSN-INT-TECHNICAL', 'Technical Round Not Cleared'],
                ['RSN-INT-COMMUNICATION', 'Communication Skills'],
                ['RSN-INT-FIT', 'Not the Right Fit for the Role'],
                ['RSN-INT-NO-SHOW', 'Did Not Attend Interview'],
            ]),
            $set('offer', 'Offer reasons', 'Use these when a selected candidate says no, to learn how to improve your offers.', RejectionCategory::Offer, [
                ['RSN-OFR-SALARY', 'Offer Declined: Salary'],
                ['RSN-OFR-COUNTER', 'Offer Declined: Counter-Offer from Employer'],
                ['RSN-OFR-OTHER', 'Offer Declined: Joined Another Company', ['Selected Elsewhere']],
                ['RSN-OFR-EXPIRED', 'Offer Expired Without Reply'],
            ]),
            $set('joining', 'Joining reasons', 'Use these between offer acceptance and day one.', RejectionCategory::Joining, [
                ['RSN-JON-NO-SHOW', 'Did Not Join'],
                ['RSN-JON-BGV', 'Background Verification Not Cleared', ['Background Verification']],
                ['RSN-JON-DOCUMENTS', 'Documents Not Submitted'],
            ]),
        ];
    }

    /**
     * The recipes themselves live in the Automation Templates screen; the library only points there.
     *
     * @return array<int, array{key: string, name: string, use_when: string, recipes: array<int, array{name: string, description: string}>}>
     */
    private function automations(): array
    {
        $recipes = $this->automations->all()->values()->map(fn (array $template): array => ['name' => $template['name'], 'description' => $template['description']]);

        return [[
            'key' => 'automation_recipes',
            'name' => 'Ready-made automation rules',
            'use_when' => "Use these {$recipes->count()} recipes to chase interview feedback, waiting offers, joining dates and quiet candidates without remembering to.",
            'recipes' => $recipes->all(),
        ]];
    }

    /**
     * One entry per spreadsheet import the application has; the headings come from the import itself.
     *
     * @return array<int, array{key: string, name: string, use_when: string, filename: string, headings: array<int, string>}>
     */
    private function importFiles(): array
    {
        return [[
            'key' => 'interviewers',
            'name' => 'Interviewer list',
            'use_when' => 'Use it to add many interviewers at once. Each person must already be an employee; they are matched by Emp ID.',
            'filename' => 'interviewers-template.csv',
            'headings' => InterviewerImportService::HEADINGS,
        ]];
    }
}
