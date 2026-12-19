<?php

namespace Database\Seeders;

use App\Enums\ApplicationStatus;
use App\Enums\CandidateStage;
use App\Enums\EmployeeStatus;
use App\Enums\EmploymentType;
use App\Enums\InvitationStatus;
use App\Enums\Priority;
use App\Enums\RequisitionStatus;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\CandidateSource;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\Interviewer;
use App\Models\Location;
use App\Models\RecruitmentRequisition;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantInvitation;
use App\Models\User;
use App\Services\Identity\CredentialService;
use App\Services\Identity\TenantInvitationService;
use App\Services\Platform\Commercial\PlanCatalogService;
use App\Services\Platform\Commercial\ProvisioningRequest;
use App\Services\Platform\Commercial\TenantProvisioningService;
use App\Services\RequisitionService;
use App\Services\SequenceCodeGenerator;
use App\Services\StageTransitionService;
use App\Services\Tenancy\TenantContext;
use DomainException;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Programme Phase 3 (PB-024): the internal demo / QA tenant — synthetic people for each kind of user
 * and a small recruitment story, built through the services the product itself uses (provisioning,
 * invitations, RequisitionService, StageTransitionService), never Faker (staging images ship without
 * dev packages). For sales demonstrations and UAT; never real customer data.
 *
 * Refused in production. Idempotent: an existing demo tenant keeps everything it has; a second run
 * adds only what is missing. Configured by DEMO_* (config/platform.php demo); every person signs in
 * with DEMO_PASSWORD at the reserved DEMO_EMAIL_DOMAIN.
 *
 * `php artisan db:seed --class=DemoTenantSeeder`
 */
class DemoTenantSeeder extends Seeder
{
    /**
     * The demo team: who they are and their role (by key). The base `employee` role is read-only
     * for recruitment (it may only submit referrals); interviewers are employees on the panel.
     *
     * @var list<array{first: string, last: string, local: string, role: string, designation: string, interviewer?: bool}>
     */
    private const array TEAM = [
        ['first' => 'Priya', 'last' => 'Nair', 'local' => 'hrhead', 'role' => 'vp_hr', 'designation' => 'DSG-VPHR'],
        ['first' => 'Meera', 'last' => 'Iyer', 'local' => 'manager', 'role' => 'manager', 'designation' => 'DSG-MGR'],
        ['first' => 'Arjun', 'last' => 'Mehta', 'local' => 'recruiter', 'role' => 'recruiter', 'designation' => 'DSG-RCT'],
        ['first' => 'Sara', 'last' => 'Khan', 'local' => 'recruiter2', 'role' => 'recruiter', 'designation' => 'DSG-RCT'],
        ['first' => 'Vikram', 'last' => 'Rao', 'local' => 'interviewer', 'role' => 'employee', 'designation' => 'DSG-AM', 'interviewer' => true],
        ['first' => 'Lina', 'last' => 'George', 'local' => 'viewer', 'role' => 'employee', 'designation' => 'DSG-AM'],
    ];

    /**
     * The story: open roles and candidates at different points of the pipeline.
     *
     * @var list<array{designation: string, openings: int, priority: Priority, candidates: list<array{name: string, stage: CandidateStage}>}>
     */
    private const array STORY = [
        ['designation' => 'DSG-RCT', 'openings' => 3, 'priority' => Priority::High, 'candidates' => [
            ['name' => 'Ananya Sharma', 'stage' => CandidateStage::Sourced],
            ['name' => 'Rohan Gupta', 'stage' => CandidateStage::Connected],
            ['name' => 'Priya Nair', 'stage' => CandidateStage::Screened],
            ['name' => 'Kabir Singh', 'stage' => CandidateStage::Shortlisted],
        ]],
        ['designation' => 'DSG-AM', 'openings' => 1, 'priority' => Priority::Medium, 'candidates' => [
            ['name' => 'Neha Joshi', 'stage' => CandidateStage::Interested],
            ['name' => 'Aditya Verma', 'stage' => CandidateStage::Shortlisted],
        ]],
        ['designation' => 'DSG-MGR', 'openings' => 1, 'priority' => Priority::Urgent, 'candidates' => [
            ['name' => 'Farah Ali', 'stage' => CandidateStage::Sourced],
        ]],
    ];

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('The demo tenant is never seeded in production: it holds synthetic people with a shared password.');
        }

        $config = (array) config('platform.demo');
        $password = (string) ($config['password'] ?? '');
        $domain = trim((string) ($config['email_domain'] ?? 'demo.invalid'));
        $slug = trim((string) ($config['slug'] ?? 'demo'));

        try {
            CredentialService::assertAcceptablePassword($password);
        } catch (DomainException $e) {
            throw new DomainException("DEMO_PASSWORD: {$e->getMessage()}", previous: $e);
        }

        $tenant = TenantContext::current()->runWithoutTenant(fn (): Tenant => $this->tenant($slug, "owner@{$domain}", $password));

        TenantContext::current()->run($tenant, function () use ($tenant, $domain, $password): void {
            (new OrganizationSeeder)->run();
            $owner = User::query()->whereEmailIs("owner@{$domain}")->firstOrFail();
            $team = collect(self::TEAM)->mapWithKeys(fn (array $person): array => [$person['local'] => $this->member($person, $domain, $password, $owner)]);

            if (RecruitmentRequisition::query()->doesntExist()) {
                $this->story($owner, $team);
            }

            $this->command?->info("Demo tenant {$tenant->slug}: owner@{$domain} and ".implode(', ', array_map(fn (array $person): string => "{$person['local']}@{$domain}", self::TEAM)).' sign in with DEMO_PASSWORD.');
        });
    }

    private function tenant(string $slug, string $ownerEmail, string $password): Tenant
    {
        $tenant = Tenant::query()->where('slug', $slug)->first();

        if ($tenant === null) {
            app(PlanCatalogService::class)->sync();
            $tenant = app(TenantProvisioningService::class)->provision(new ProvisioningRequest(slug: $slug, name: 'Demo Hiring Co', ownerEmail: $ownerEmail, planCode: 'enterprise', ownerName: 'Dana Demo'));
        }

        TenantContext::current()->run($tenant, function () use ($ownerEmail, $password): void {
            $invitation = TenantInvitation::query()->where('email', $ownerEmail)->where('grants_ownership', true)->where('status', InvitationStatus::Pending->value)->latest('id')->first();

            if ($invitation !== null && User::query()->whereEmailIs($ownerEmail)->doesntExist()) {
                app(TenantInvitationService::class)->acceptAsNewIdentity($invitation, 'Dana Demo', $password);
            }
        });

        return $tenant->fresh();
    }

    /**
     * One team member: their employee record, then their login through an invitation the owner
     * sends and they accept — exactly how a customer adds a colleague.
     *
     * @param  array{first: string, last: string, local: string, role: string, designation: string, interviewer?: bool}  $person
     */
    private function member(array $person, string $domain, string $password, User $owner): Employee
    {
        $email = "{$person['local']}@{$domain}";
        $employee = Employee::query()->where('email', $email)->first() ?? Employee::query()->create([
            'employee_code' => app(SequenceCodeGenerator::class)->next('EMP'),
            'first_name' => $person['first'],
            'last_name' => $person['last'],
            'email' => $email,
            'department_id' => Department::query()->where('code', 'TA')->value('id'),
            'designation_id' => Designation::query()->where('code', $person['designation'])->value('id'),
            'location_id' => Location::query()->where('code', 'HO')->value('id'),
            'date_of_joining' => now()->subYear()->toDateString(),
            'status' => EmployeeStatus::Active,
        ]);

        if (($person['interviewer'] ?? false) && Interviewer::query()->where('employee_id', $employee->id)->doesntExist()) {
            Interviewer::query()->create(['employee_id' => $employee->id, 'is_active' => true]);
        }

        if (User::query()->whereEmailIs($email)->doesntExist()) {
            $invitations = app(TenantInvitationService::class);
            $invitation = $invitations->invite(['email' => $email, 'name' => "{$person['first']} {$person['last']}", 'roles' => [Role::byKeyOrFail($person['role'])->id], 'employee_id' => $employee->id], $owner);
            $invitations->acceptAsNewIdentity($invitation, "{$person['first']} {$person['last']}", $password);
        }

        return $employee;
    }

    /**
     * @param  Collection<string, Employee>  $team
     */
    private function story(User $owner, Collection $team): void
    {
        $codes = app(SequenceCodeGenerator::class);
        $source = CandidateSource::query()->orderBy('id')->value('id');
        $recruiters = [$team['recruiter'], $team['recruiter2']];
        $index = 0;

        foreach (self::STORY as $role) {
            $requisition = app(RequisitionService::class)->create($owner, fn (): RecruitmentRequisition => RecruitmentRequisition::query()->create([
                'code' => $codes->next('REQ'),
                'department_id' => Department::query()->where('code', 'TA')->value('id'),
                'designation_id' => Designation::query()->where('code', $role['designation'])->value('id'),
                'location_id' => Location::query()->where('code', 'HO')->value('id'),
                'openings' => $role['openings'],
                'employment_type' => EmploymentType::Permanent,
                'salary_min' => 600000,
                'salary_max' => 1200000,
                'experience_min' => 2,
                'experience_max' => 6,
                'qualification' => 'Any Graduate',
                'skills' => ['Sourcing', 'Communication', 'Stakeholder management'],
                'priority' => $role['priority'],
                'manager_id' => $team['manager']->id,
                'target_joining_date' => now()->addMonth()->toDateString(),
                'opening_date' => now()->toDateString(),
                'status' => RequisitionStatus::Open,
            ]));
            $recruiter = $recruiters[$index++ % 2];
            $requisition->recruiters()->attach($recruiter->id, ['assigned_at' => now()]);

            foreach ($role['candidates'] as $person) {
                $local = str($person['name'])->lower()->replace(' ', '.')->toString();
                $candidate = Candidate::query()->create([
                    'candidate_code' => $codes->next('CAND'),
                    'full_name' => $person['name'],
                    'email' => "{$local}@candidates.demo.invalid",
                    'mobile' => '90000'.str_pad((string) (Candidate::query()->count() + 1), 5, '0', STR_PAD_LEFT),
                    'current_city' => 'Bengaluru',
                    'qualification' => 'Any Graduate',
                    'total_experience' => 4,
                    'relevant_experience' => 3,
                    'skills' => ['Sourcing', 'Communication'],
                    'source_id' => $source,
                ]);
                $application = CandidateApplication::query()->create([
                    'application_code' => $codes->next('APP'),
                    'candidate_id' => $candidate->id,
                    'requisition_id' => $requisition->id,
                    'recruiter_id' => $recruiter->id,
                    'current_stage' => CandidateStage::Sourced,
                    'application_date' => now()->toDateString(),
                    'priority' => Priority::Medium,
                    'status' => ApplicationStatus::Active,
                ]);

                // One stage at a time, as a recruiter would.
                while ($application->current_stage !== $person['stage']) {
                    $next = app(StageTransitionService::class)->nextCanonicalStage($application);
                    app(StageTransitionService::class)->advance($application, $next, $recruiter, 'Demo story');
                    $application->refresh();
                }
            }
        }
    }
}
