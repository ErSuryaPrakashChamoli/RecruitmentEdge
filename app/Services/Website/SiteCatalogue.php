<?php

namespace App\Services\Website;

/**
 * What RecruitmentEdge does, as the default website describes it: one entry per product area, in the order hiring
 * happens — from the requisition to the hand-over to HumIQ HCM — then the areas that run the hiring engine. The
 * default menus, the product pages (product/{slug}), the lifecycle section and the footer are all built from here, so
 * they always agree. Every sentence describes something the product does today; nothing here is a customer claim.
 *
 * Entry: title, menu (short line), icon (SiteIcons), hue, stage (lifecycle position, null for engine areas),
 * headline/highlight/intro (the page hero), visual (an illustration), features [icon, title, text], spotlight
 * [heading, text, bullets].
 */
final class SiteCatalogue
{
    /**
     * @return array<string, array<string, mixed>>
     */
    public static function modules(): array
    {
        return [
            'requisitions' => [
                'title' => 'Requisitions & approvals',
                'menu' => 'Raise, approve and track every open position',
                'icon' => 'clipboard-document-check', 'hue' => 'teal', 'stage' => 1, 'visual' => 'requisition',
                'headline' => 'Every hire starts', 'highlight' => 'with an approved requisition.',
                'intro' => 'Hiring managers raise a requisition with the role, headcount, budget and location; approvers decide in order, and recruiting starts only when it is approved.',
                'features' => [
                    ['clipboard-document-check', 'Structured requisitions', 'Department, designation, location, positions, budget and target dates on every request.'],
                    ['check-badge', 'Approval trail', 'Every decision is recorded with who, when and why — and nobody approves their own request.'],
                    ['view-columns', 'Pipeline templates', 'Each requisition follows the stages your process defines, version by version.'],
                    ['clock', 'SLA tracking', 'See which positions are ageing and which approvals are waiting too long.'],
                    ['user-group', 'Hiring team', 'Assign recruiters and the hiring manager so everyone sees the same position.'],
                    ['chart-bar', 'Open positions at a glance', 'Filled, open and on-hold positions for every department.'],
                ],
                'spotlight' => ['From request to approved in one place', 'No more e-mail chains: the requisition carries its own history, and approvers see exactly what they are agreeing to.', ['Approve or send back with remarks', 'Hold, reopen or close a position as plans change', 'A complete audit of every status change']],
            ],
            'job-distribution' => [
                'title' => 'Job posting & distribution',
                'menu' => 'Career site, job boards and campaigns',
                'icon' => 'megaphone', 'hue' => 'sky', 'stage' => 2, 'visual' => 'careers',
                'headline' => 'Publish once,', 'highlight' => 'reach candidates everywhere.',
                'intro' => 'Turn an approved requisition into a job posting for your own career site and job boards, and track which channels bring the candidates you hire.',
                'features' => [
                    ['globe-alt', 'Your own career site', 'A branded careers page and job feed for every organisation, with an application form that feeds the pipeline.'],
                    ['megaphone', 'Job-board connectors', 'Connectors for LinkedIn, Indeed, Naukri, Apna and WorkIndia, plus an XML feed for other boards.'],
                    ['rocket-launch', 'Recruitment campaigns', 'Group postings into campaigns for drives, walk-ins and seasonal hiring.'],
                    ['funnel', 'Source tracking', 'Every application keeps its source, so you know which channels work.'],
                    ['banknotes', 'Cost per hire', 'Record what each channel costs and compare it with the hires it brings.'],
                    ['document-text', 'Reusable job content', 'Descriptions and requirements carried from the requisition, ready to publish.'],
                ],
                'spotlight' => ['Know where your best candidates come from', 'Applications from the career site and job boards land in one pipeline with their source attached.', ['Duplicate applicants are detected before they reach recruiters', 'Close a posting when the position is filled', 'Campaign results side by side']],
            ],
            'sourcing' => [
                'title' => 'Sourcing, referrals & talent pools',
                'menu' => 'Referrals, talent pools and rediscovery',
                'icon' => 'user-plus', 'hue' => 'mint', 'stage' => 3, 'visual' => 'sourcing',
                'headline' => 'Find people', 'highlight' => 'before you need them.',
                'intro' => 'Employee referrals, talent pools and talent rediscovery bring back the people you already know, so every new opening starts with a shortlist.',
                'features' => [
                    ['user-plus', 'Employee referrals', 'Employees refer people they know; referral status and rewards stay visible.'],
                    ['users', 'Talent pools', 'Keep silver-medallists and future fits in pools you can search and reuse.'],
                    ['magnifying-glass', 'Talent rediscovery', 'Surface past candidates who match a new requisition.'],
                    ['identification', 'One candidate record', 'Every application, interview and message for a person in one profile.'],
                    ['document-magnifying-glass', 'Duplicate detection', 'Matching by e-mail, phone and name keeps the database clean.'],
                    ['table-cells', 'Bulk import', 'Bring candidate lists across from spreadsheets with checked imports.'],
                ],
                'spotlight' => ['Your past applicants are your fastest source', 'Talent pools and rediscovery put people you have already met in front of recruiters when a matching role opens.', ['Pool members carry their history and notes', 'Referral rewards follow your rules', 'Consent-aware communication preferences']],
            ],
            'pipeline' => [
                'title' => 'Screening & pipeline',
                'menu' => 'Stages, screening and the recruiter workspace',
                'icon' => 'view-columns', 'hue' => 'violet', 'stage' => 4, 'visual' => 'pipeline',
                'headline' => 'A pipeline every recruiter', 'highlight' => 'can read at a glance.',
                'intro' => 'Candidates move through the stages your process defines, with screening, follow-ups and the next best action for every application.',
                'features' => [
                    ['view-columns', 'Configurable stages', 'Pipeline templates per role type, with the stages and rules you choose.'],
                    ['funnel', 'Screening', 'Shortlist, hold, reject with a reason or reactivate — every move recorded.'],
                    ['bell-alert', 'Follow-ups', 'Due follow-ups and stalled candidates surface before they go cold.'],
                    ['light-bulb', 'Next best action', 'A recruiter action centre that says what to do next, and why.'],
                    ['clock', 'Stage history', 'Time in stage and every transition, for coaching and reporting.'],
                    ['user-circle', 'Assignment', 'Applications assigned to recruiters, with hierarchy-aware visibility.'],
                ],
                'spotlight' => ['Move fast without losing the thread', 'Every transition goes through one service that checks the rules, so the pipeline you see is the pipeline that happened.', ['Rejection reasons that make reports meaningful', 'Move a candidate to another requisition without losing history', 'Hierarchy-aware visibility for managers']],
            ],
            'interviews' => [
                'title' => 'Interviews & scorecards',
                'menu' => 'Scheduling, panels and structured feedback',
                'icon' => 'calendar-days', 'hue' => 'amber', 'stage' => 5, 'visual' => 'interviews',
                'headline' => 'Interviews that run', 'highlight' => 'on time, with real feedback.',
                'intro' => 'Schedule rounds with interviewer availability and calendars, let candidates pick a slot, and collect structured feedback before anyone decides.',
                'features' => [
                    ['calendar-days', 'Calendar connections', 'Interviewers connect Google or Microsoft calendars to keep schedules in sync.'],
                    ['video-camera', 'Video meetings', 'Google Meet, Microsoft Teams or Zoom links on every invitation.'],
                    ['clock', 'Self-scheduling', 'Candidates choose from available slots in the candidate portal.'],
                    ['clipboard-document-list', 'Scorecards', 'Structured feedback and a recommendation from every interviewer.'],
                    ['user-group', 'Interview panels', 'Rounds, panels and interviewer load in one workspace.'],
                    ['check-badge', 'Feedback before decisions', 'An interview completes only when its feedback is in.'],
                ],
                'spotlight' => ['The interview workspace', 'Today\'s interviews, pending feedback and interviewer load on one screen for recruiters and panel members.', ['Reschedules, holds and no-shows recorded', 'Confirmations to candidates by message and in their portal', 'Feedback summaries for the hiring decision']],
            ],
            'offers' => [
                'title' => 'Offers & offer letters',
                'menu' => 'Approvals, revisions and letters from templates',
                'icon' => 'document-check', 'hue' => 'coral', 'stage' => 6, 'visual' => 'offer',
                'headline' => 'Offers that are right', 'highlight' => 'the first time.',
                'intro' => 'Create offers with compensation and joining date, revise them with a full history, and issue offer letters from your own Word templates as PDFs.',
                'features' => [
                    ['document-check', 'Offer lifecycle', 'From draft to released, accepted, declined, expired or withdrawn — every step recorded.'],
                    ['document-text', 'Letter templates', 'Upload your Word templates; letters are generated as PDFs with the offer\'s details.'],
                    ['pencil-square', 'Revisions', 'Renegotiate with a versioned history of what changed.'],
                    ['lock-closed', 'Compensation privacy', 'Pay details are visible only to people allowed to see them.'],
                    ['device-phone-mobile', 'Candidate portal', 'Candidates view and respond to their offer online.'],
                    ['clock', 'Offer expiry', 'Released offers past their validity expire on their own.'],
                ],
                'spotlight' => ['Your letter, your wording', 'Offer letters come from the organisation\'s own templates, so legal and HR keep control of the words while recruiters fill in nothing by hand.', ['Placeholders for candidate, role and pay', 'PDFs generated in the background', 'Accepted offers create the joining record automatically']],
            ],
            'joining' => [
                'title' => 'Joining & HumIQ handover',
                'menu' => 'Pre-joining, day one and hand-over to HCM',
                'icon' => 'arrows-right-left', 'hue' => 'navy', 'stage' => 7, 'visual' => 'handover',
                'headline' => 'From accepted offer', 'highlight' => 'to employee, without retyping.',
                'intro' => 'Track every accepted candidate to their joining date, collect documents, flag joining risks, and hand each joiner to HumIQ HCM as an employee.',
                'features' => [
                    ['arrow-right-end-on-rectangle', 'Joining tracker', 'Expected and actual joining dates, with a risk level for every joiner.'],
                    ['document-text', 'Documents', 'Candidates upload joining documents in the candidate portal.'],
                    ['bell-alert', 'Joining risk', 'Follow-ups before the date and an early warning when a joiner goes quiet.'],
                    ['arrows-right-left', 'HumIQ HCM handover', 'Joined candidates are handed to HumIQ HCM to become employees.'],
                    ['identification', 'Employee record', 'Each employee keeps a link back to the candidate they were.'],
                    ['clipboard-document-check', 'Back to the requisition', 'Every joiner stays linked to the requisition they were hired for.'],
                ],
                'spotlight' => ['Hiring ends where employment begins', 'RecruitmentEdge finishes the job hiring started: the joiner is linked to their requisition, the position can be closed, and HumIQ HCM receives the new employee.', ['No-shows and later joining dates recorded with a reason', 'Hand-over status visible to recruiters and HR', 'One audit trail from request to employee']],
            ],
            'candidate-experience' => [
                'title' => 'Candidate experience',
                'menu' => 'Candidate portal, messages and self-service',
                'icon' => 'device-phone-mobile', 'hue' => 'sky', 'stage' => null, 'visual' => 'portal',
                'headline' => 'Treat every candidate', 'highlight' => 'like your next great hire.',
                'intro' => 'A candidate portal for applications, interviews, documents and offers, with messages that reach people on e-mail, SMS or WhatsApp.',
                'features' => [
                    ['device-phone-mobile', 'Candidate portal', 'Applications, interview slots, documents and offers in one place.'],
                    ['chat-bubble-left-right', 'E-mail, SMS and WhatsApp', 'Templates for every stage, sent through your configured providers.'],
                    ['lock-closed', 'Secure sign-in', 'Password sign-in with step-up verification for sensitive actions.'],
                    ['bell-alert', 'Timely updates', 'Status changes and reminders at the right moments.'],
                    ['heart', 'Preferences respected', 'Candidates choose how they want to be contacted.'],
                    ['globe-alt', 'Branded career site', 'Your organisation\'s name and job feed, not ours.'],
                ],
                'spotlight' => ['Fewer "any update?" calls', 'Candidates see where they stand and what happens next, so recruiters spend their time on conversations that matter.', ['Self-scheduling for interviews', 'Document upload before joining', 'Offer view and response online']],
            ],
            'automation' => [
                'title' => 'Automation & messaging',
                'menu' => 'Rules, templates and escalations',
                'icon' => 'bolt', 'hue' => 'violet', 'stage' => null, 'visual' => 'automation',
                'headline' => 'Let the routine', 'highlight' => 'run itself.',
                'intro' => 'Automation rules react to hiring events — send a message, create a follow-up, escalate a stalled step — with safeguards and a record of every run.',
                'features' => [
                    ['bolt', 'Event-driven rules', 'When something happens in hiring, the right action follows.'],
                    ['squares-2x2', 'Ready-made templates', 'Start from automation templates for common hiring moments.'],
                    ['bell-alert', 'Escalations', 'Overdue approvals and stalled candidates escalate to the right person.'],
                    ['chat-bubble-left-right', 'Message templates', 'Reusable e-mail, SMS and WhatsApp templates with placeholders.'],
                    ['clock', 'Send-time guard', 'Messages to candidates respect sensible sending hours.'],
                    ['document-magnifying-glass', 'Execution history', 'Every automated action recorded with its outcome.'],
                ],
                'spotlight' => ['Automation with guard-rails', 'Rules act on the owner\'s authority, daily limits stop runaway sends, and every execution can be traced.', ['Retries for temporary failures', 'Daily caps per rule', 'Pause or stop a rule at any time']],
            ],
            'intelligence' => [
                'title' => 'EDGE Intelligence',
                'menu' => 'AI insights, hiring risks and the copilot',
                'icon' => 'sparkles', 'hue' => 'mint', 'stage' => null, 'visual' => 'intelligence',
                'headline' => 'AI that knows your hiring,', 'highlight' => 'and shows its evidence.',
                'intro' => 'EDGE Intelligence spots hiring risks, rediscovers talent, learns from hiring outcomes and answers questions in an AI copilot — with the evidence behind every insight.',
                'search' => 'EDGE Intelligence spots hiring risks, rediscovers talent and answers hiring questions in an AI copilot, with the evidence behind every insight.',
                'features' => [
                    ['bell-alert', 'Hiring risk radar', 'Ageing requisitions, stalled pipelines and joining risks, flagged early.'],
                    ['sparkles', 'AI copilot', 'Ask about your pipeline in plain language and get answers from your data.'],
                    ['light-bulb', 'Outcome insights', 'What worked in past hires — sources, stages and timelines.'],
                    ['magnifying-glass', 'Talent rediscovery', 'Past candidates matched to new openings.'],
                    ['book-open', 'Knowledge base', 'Your own policies and playbooks, available to the copilot.'],
                    ['shield-check', 'Data boundary', 'Privacy controls decide what may leave for an AI provider.'],
                ],
                'spotlight' => ['Evidence, not guesses', 'Every insight links to the records it came from, and the copilot proposes actions for a person to approve — it never acts on its own.', ['Actions need human approval', 'Personal data redacted by policy', 'Usage recorded per organisation']],
            ],
            'analytics' => [
                'title' => 'Reports & analytics',
                'menu' => 'Funnels, SLAs, sources and cost per hire',
                'icon' => 'presentation-chart-line', 'hue' => 'teal', 'stage' => null, 'visual' => 'analytics',
                'headline' => 'Know exactly', 'highlight' => 'how hiring is going.',
                'intro' => 'Dashboards and reports on funnels, time to hire, SLA compliance, sources and cost per hire, built from one consistent set of metric definitions.',
                'features' => [
                    ['funnel', 'Hiring funnel', 'Conversion from application to joining, by stage and source.'],
                    ['clock', 'Time to hire & SLAs', 'Where time goes, and which steps miss their targets.'],
                    ['banknotes', 'Cost per hire', 'Channel and campaign costs set against the hires they bring.'],
                    ['trophy', 'Leaderboards', 'Recruiter performance against targets, fairly measured.'],
                    ['table-cells', 'Exports', 'Governed CSV exports for finance and leadership.'],
                    ['chart-pie', 'Dashboards', 'The numbers each role needs on its own home screen.'],
                ],
                'spotlight' => ['One definition of every number', 'Metrics come from a single catalogue, so the dashboard, the report and the export always agree.', ['Business dates in your time zone', 'Hierarchy-aware for managers', 'Exports audited and capped']],
            ],
            'performance' => [
                'title' => 'Targets & incentives',
                'menu' => 'Recruiter targets, performance and payouts',
                'icon' => 'trophy', 'hue' => 'amber', 'stage' => null, 'visual' => 'incentives',
                'headline' => 'Reward the work', 'highlight' => 'that fills positions.',
                'intro' => 'Set daily targets for recruiters, measure performance against them, and calculate incentives from slabs and rules — approved and paid with a full trail.',
                'features' => [
                    ['trophy', 'Daily targets', 'Targets by recruiter, team or role, with daily activity tracking.'],
                    ['chart-bar', 'Performance rules', 'Scorecards built from the activities that matter to you.'],
                    ['banknotes', 'Incentive slabs', 'Payout rules by slab, trigger event and beneficiary.'],
                    ['check-badge', 'Approvals', 'Calculations approved before anything is paid.'],
                    ['document-text', 'Statements', 'Each recruiter sees their own incentive statement.'],
                    ['currency-rupee', 'Payments & adjustments', 'Record payouts and adjustments with reasons.'],
                ],
                'spotlight' => ['Incentives everyone trusts', 'Calculations come from recorded hiring events, so recruiters, managers and finance see the same numbers.', ['Approval before payment', 'Clawbacks and adjustments recorded', 'Statements recruiters can check themselves']],
            ],
            'integrations' => [
                'title' => 'Integrations & API',
                'menu' => 'HumIQ HCM, job boards, calendars and the API',
                'icon' => 'puzzle-piece', 'hue' => 'slate', 'stage' => null, 'visual' => 'handover',
                'headline' => 'Fits the tools', 'highlight' => 'you already use.',
                'intro' => 'RecruitmentEdge connects to HumIQ HCM, job boards, calendars, video meetings and messaging providers, and offers a REST API and webhooks for everything else.',
                'features' => [
                    ['arrows-right-left', 'HumIQ HCM', 'Hand joined candidates to HumIQ as employees.'],
                    ['megaphone', 'Job boards', 'LinkedIn, Indeed, Naukri, Apna, WorkIndia and XML feeds.'],
                    ['calendar-days', 'Calendars', 'Google and Microsoft calendar connections for interviewers.'],
                    ['video-camera', 'Video', 'Google Meet, Microsoft Teams and Zoom interview links.'],
                    ['code-bracket', 'REST API', 'Scoped API credentials per organisation.'],
                    ['bolt', 'Webhooks', 'Outbound events and inbound webhooks with signatures.'],
                ],
                'spotlight' => ['Built to connect, safely', 'Every connection belongs to one organisation, credentials are scoped, and inbound calls are verified before anything is processed.', ['Signed webhooks', 'Per-organisation credentials', 'Delivery history and retries']],
            ],
        ];
    }

    /**
     * The hiring lifecycle, in order: the modules that are a stage of it.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function lifecycle(): array
    {
        $stages = array_filter(self::modules(), fn (array $module): bool => $module['stage'] !== null);
        uasort($stages, fn (array $a, array $b): int => $a['stage'] <=> $b['stage']);

        return $stages;
    }
}
