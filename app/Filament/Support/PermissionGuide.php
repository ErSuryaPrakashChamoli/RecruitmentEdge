<?php

namespace App\Filament\Support;

use Illuminate\Support\HtmlString;

/**
 * The role form's permissions in plain words: each permission sits in the area of work it belongs to, with a short name
 * and one line saying what it lets a person do. A permission not described here (one added later) still shows, under
 * "Other", by its key, so no permission can drop out of the form.
 */
class PermissionGuide
{
    public const string OTHER = 'other';

    /**
     * Area key => its heading and its permissions (key => [short name, what it is for]), in the order a role is read.
     *
     * @var array<string, array{label: string, permissions: array<string, array{0: string, 1: string}>}>
     */
    public const array AREAS = [
        'requisitions' => [
            'label' => 'Requisitions',
            'permissions' => [
                'requisitions.viewAny' => ['See requisitions', 'Open the list of requisitions (job openings) and their details.'],
                'requisitions.create' => ['Raise requisitions', 'Create a new requisition, with AI help for the job description.'],
                'requisitions.update' => ['Edit requisitions', 'Change a requisition\'s details, openings and job description.'],
                'requisitions.approve' => ['Approve requisitions', 'Approve or reject requisitions that are waiting for approval.'],
            ],
        ],
        'candidates' => [
            'label' => 'Candidates',
            'permissions' => [
                'candidates.viewAny' => ['See candidates', 'Open candidates, their applications, information forms and the pipeline board.'],
                'candidates.create' => ['Add candidates', 'Add a new candidate or apply an existing one to a requisition.'],
                'candidates.update' => ['Edit candidates', 'Change a candidate\'s details, documents and information form.'],
                'candidates.reassign' => ['Reassign candidates', 'Hand a candidate\'s application over to another recruiter.'],
                'candidates.override-duplicate' => ['Save duplicates anyway', 'Keep a candidate even when the same person seems to exist already.'],
                'portal.manage' => ['Manage portal access', 'Give candidates a login to the candidate portal, or take it away.'],
            ],
        ],
        'pipeline' => [
            'label' => 'Hiring pipeline',
            'permissions' => [
                'pipeline.transition' => ['Move candidates', 'Move a candidate to the next stage, or reject them.'],
                'pipeline.override' => ['Let a candidate go ahead', 'Pass a candidate past a stage rule (such as a low interview rating), with a reason.'],
                'pipeline.configure' => ['Set up hiring stages', 'Change the hiring stages, pipeline templates and a requisition\'s own stages.'],
                'activities.log' => ['Log activities', 'Record calls, messages and other daily recruiting work.'],
                'followups.manage' => ['Manage follow-ups', 'Schedule, reschedule and close follow-ups with candidates.'],
                'actions.manage' => ['Work the Action Center', 'Complete, reassign or dismiss Action Center items.'],
            ],
        ],
        'interviews' => [
            'label' => 'Interviews',
            'permissions' => [
                'interviews.manage' => ['Manage interviews', 'Schedule, reschedule, cancel and complete interviews.'],
                'interview-slots.manage' => ['Manage interview slots', 'Open time slots that candidates can book for their interview.'],
                'calendar.connect' => ['Connect own calendar', 'Link one\'s own calendar so interviews appear in it.'],
            ],
        ],
        'offers' => [
            'label' => 'Offers & pay',
            'permissions' => [
                'offers.manage' => ['Prepare offers', 'Create and edit offers; send one once its salary is approved.'],
                'offers.release' => ['Release offers', 'Send any offer, or a revised offer, to the candidate.'],
                'offer-letters.manage' => ['Manage offer letter formats', 'Change offer letter formats and signing authorities; others only choose one.'],
                'compensation.view' => ['See salaries', 'See CTC and pay amounts on offers, offer letters and incentives.'],
            ],
        ],
        'joining' => [
            'label' => 'Joining & employees',
            'permissions' => [
                'joining.confirm' => ['Confirm joining', 'Mark a candidate as joined and verify their joining documents.'],
                'assets.prepare' => ['Prepare joiners\' assets', 'See who is joining when (with their photo), their team, manager and the assets asked for, and say when the assets are ready; see the hires holding assets, their employee ID, official email and exit date. Nothing else in the joining can be seen or changed.'],
                'employees.convert' => ['Make employees', 'Turn a joined candidate into an employee record.'],
                'separations.raise' => ['Raise separations', 'Record that a person who joined has left; HumIQ\'s HR approves it and settles the full and final.'],
                'employees.separation.view' => ['See separations', 'See employees who are leaving and their last working day.'],
                'employees.separation.manage' => ['Record separations', 'Record an employee\'s exit; their login ends after the last working day.'],
                'employees.separation.cancel' => ['Cancel separations', 'Cancel an exit that was recorded.'],
            ],
        ],
        'sourcing' => [
            'label' => 'Sourcing',
            'permissions' => [
                'jobs.publish' => ['Publish jobs', 'Publish a requisition as a public job advert that people can apply to.'],
                'campaigns.manage' => ['Run campaigns', 'Create and run recruitment campaigns.'],
                'talent-pools.viewAny' => ['See talent pools', 'Open talent pools and the candidates in them.'],
                'talent-pools.manage' => ['Manage talent pools', 'Create talent pools and add or remove candidates.'],
                'referrals.submit' => ['Refer candidates', 'Refer a friend or contact for a job (meant for every employee).'],
                'referrals.review' => ['Review referrals', 'Accept or reject candidates referred by employees.'],
            ],
        ],
        'communications' => [
            'label' => 'Candidate messages',
            'permissions' => [
                'communications.view' => ['See messages', 'Read the messages sent to and received from candidates.'],
                'communications.send' => ['Send messages', 'Send email, SMS and WhatsApp messages to candidates.'],
                'communications.templates' => ['Manage message templates', 'Create and edit the ready-made message templates.'],
                'communications.preferences' => ['Change message preferences', 'Change how a candidate may be contacted, or stop messages to them.'],
            ],
        ],
        'automation' => [
            'label' => 'Automation',
            'permissions' => [
                'automation.view' => ['See automation rules', 'Open automation rules, templates and the automation dashboard.'],
                'automation.manage' => ['Write automation rules', 'Create and edit automation rules.'],
                'automation.activate' => ['Switch rules on', 'Turn automation rules on or off.'],
                'automation.organization' => ['Rules for everyone', 'Write rules for the whole organisation, a department or a location, not only one\'s team.'],
                'automation.executions' => ['See rule runs', 'See each time a rule ran, what it did and what it escalated.'],
                'automation.retry' => ['Retry failed runs', 'Run a failed automation step once more.'],
                'automation.escalations' => ['Handle escalations', 'Take up and close escalations raised by automation rules.'],
                'automation.analytics' => ['See automation figures', 'See how often rules run and what they achieve.'],
            ],
        ],
        'performance' => [
            'label' => 'Targets, performance & reports',
            'permissions' => [
                'targets.configure' => ['Set targets', 'Set daily, weekly and monthly targets for recruiters and teams.'],
                'performance.view' => ['See performance', 'Open reports, the leaderboard and performance dashboards.'],
                'performance.configure' => ['Set performance rules', 'Change the rules that score recruiter performance.'],
                'reports.export' => ['Download reports', 'Export lists and reports as files.'],
            ],
        ],
        'incentives' => [
            'label' => 'Incentives',
            'permissions' => [
                'incentives.view' => ['See incentives', 'Open the incentive dashboard and incentive statements.'],
                'incentives.configureRules' => ['Set incentive rules', 'Change incentive rules and slabs.'],
                'incentives.calculate' => ['Calculate incentives', 'Run the incentive calculation for a period.'],
                'incentives.approve' => ['Approve incentives', 'Approve or reject calculated incentives.'],
                'incentives.pay' => ['Pay incentives', 'Mark approved incentives as paid.'],
            ],
        ],
        'ai' => [
            'label' => 'AI assistant',
            'permissions' => [
                'ai.query' => ['Use the AI Copilot', 'Ask the AI Copilot questions about recruitment.'],
                'ai.actions.execute' => ['Let AI do tasks', 'Let the AI Copilot carry out tasks, such as moving candidates, after confirming each one.'],
                'ai.conversations.view' => ['Read team\'s AI chats', 'Read other people\'s AI conversations and AI actions in one\'s team.'],
                'ai.manage' => ['Manage AI knowledge', 'Manage the AI\'s knowledge articles and documents, and see AI usage.'],
            ],
        ],
        'intelligence' => [
            'label' => 'Intelligence & outcomes',
            'permissions' => [
                'intelligence.view' => ['See intelligence', 'Open EDGE Intelligence: hiring risks, insights and candidate matches.'],
                'intelligence.role-dna.manage' => ['Define Role DNA', 'Write and confirm what a role needs (its Role DNA).'],
                'intelligence.rediscover' => ['Rediscover candidates', 'Find earlier candidates who fit a requisition and bring them back.'],
                'intelligence.risks.manage' => ['Handle hiring risks', 'Acknowledge and resolve hiring risks.'],
                'intelligence.memory.view' => ['See hiring memory', 'Open what was learned from earlier hiring.'],
                'intelligence.memory.manage' => ['Correct hiring memory', 'Correct a hiring memory record that is wrong.'],
                'outcomes.view' => ['See hiring outcomes', 'See how hires turned out after joining.'],
                'outcomes.manage' => ['Record hiring outcomes', 'Record or correct how a hire turned out.'],
                'outcomes.review' => ['Review outcome lessons', 'Accept or dismiss lessons drawn from hiring outcomes.'],
            ],
        ],
        'team' => [
            'label' => 'Team & hierarchy',
            'permissions' => [
                'hierarchy.view-all' => ['See everyone\'s records', 'See the whole organisation\'s records, not only one\'s own team.'],
                'hierarchy.reassign' => ['Change reporting lines', 'Change who reports to whom.'],
            ],
        ],
        'access' => [
            'label' => 'Users, roles & security',
            'permissions' => [
                'users.manage' => ['Manage users', 'Invite members, edit users and employees, and give roles.'],
                'roles.manage' => ['Manage roles', 'Create roles and choose their permissions on this page.'],
                'users.access.manage' => ['Manage logins & security', 'Suspend or restore logins, reset authenticators, set the security policy and support access.'],
                'access.review' => ['Review access', 'Check who can do what and spot access that should end.'],
                'audit.view' => ['See the audit log', 'Read the record of who changed what, and when.'],
            ],
        ],
        'administration' => [
            'label' => 'Settings, integrations & billing',
            'permissions' => [
                'settings.manage' => ['Manage settings', 'Change settings and masters: departments, locations, salary structures, scorecards, email, sign-in page.'],
                'integrations.manage' => ['Manage integrations', 'Connect HumIQ and other systems: API keys, webhooks and staff calendars.'],
                'billing.view' => ['See billing', 'See the subscription, invoices and payments.'],
                'billing.manage' => ['Manage billing', 'Change billing details and contact, cancel or resume the subscription.'],
            ],
        ],
    ];

    /**
     * The areas that hold any of the given permissions, in the guide's order, followed by "Other" for any permission
     * the guide does not know. Each option is keyed by the permission's id, as the role form stores it.
     *
     * @param  array<int|string, string>  $permissionNamesById
     * @return array<string, array{label: string, options: array<int|string, HtmlString>, descriptions: array<int|string, string>}>
     */
    public static function areas(array $permissionNamesById): array
    {
        $idsByName = array_flip($permissionNamesById);
        $areas = [];

        foreach (self::AREAS as $areaKey => $area) {
            foreach ($area['permissions'] as $name => [$label, $description]) {
                if (! isset($idsByName[$name])) {
                    continue;
                }

                $areas[$areaKey]['label'] = $area['label'];
                $areas[$areaKey]['options'][$idsByName[$name]] = self::optionLabel($label, $name);
                $areas[$areaKey]['descriptions'][$idsByName[$name]] = $description;
            }
        }

        foreach ($permissionNamesById as $id => $name) {
            if (self::areaOf($name) === self::OTHER) {
                $areas[self::OTHER]['label'] = 'Other';
                $areas[self::OTHER]['options'][$id] = self::optionLabel($name, $name);
                $areas[self::OTHER]['descriptions'][$id] = 'Not described yet.';
            }
        }

        return $areas;
    }

    public static function areaOf(string $permissionName): string
    {
        foreach (self::AREAS as $areaKey => $area) {
            if (array_key_exists($permissionName, $area['permissions'])) {
                return $areaKey;
            }
        }

        return self::OTHER;
    }

    /**
     * The role form's state for a role holding the given permissions: their ids (as strings) sorted into areas.
     *
     * @param  array<int|string, string>  $permissionNamesById
     * @param  iterable<int|string>  $heldPermissionIds
     * @return array<string, list<string>>
     */
    public static function sortIntoAreas(array $permissionNamesById, iterable $heldPermissionIds): array
    {
        $state = array_fill_keys(array_keys(self::areas($permissionNamesById)), []);

        foreach ($heldPermissionIds as $id) {
            if (isset($permissionNamesById[$id])) {
                $state[self::areaOf($permissionNamesById[$id])][] = (string) $id;
            }
        }

        return $state;
    }

    /**
     * The permission ids ticked across all areas, or null when no area was sent: the lists are disabled for a
     * protected role, and its permissions must then stay as they are.
     *
     * @param  array<string, mixed>  $data
     * @return list<string>|null
     */
    public static function chosenPermissionIds(array $data, string $statePath): ?array
    {
        $areas = $data[$statePath] ?? [];

        if (! is_array($areas) || $areas === []) {
            return null;
        }

        return array_values(array_unique(array_map('strval', array_merge(...array_values(array_map(
            fn (mixed $ids): array => is_array($ids) ? array_values($ids) : [],
            $areas,
        ))))));
    }

    private static function optionLabel(string $label, string $permissionName): HtmlString
    {
        return new HtmlString(e($label).' <span class="ms-1 font-mono text-xs text-gray-400 dark:text-gray-500">'.e($permissionName).'</span>');
    }
}
