<?php

use App\Enums\CandidateStage;
use App\Enums\Entitlement;
use App\Enums\EscalationStatus;
use App\Models\AuditLog;
use App\Models\AutomationEscalation;
use App\Models\AutomationRule;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\Interviewer;
use App\Models\Tenant;
use App\Models\TenantEntitlementOverride;
use App\Models\User;
use App\Services\Automation\AutomationRuleService;
use App\Services\Automation\EscalationService;
use App\Services\Entitlements\EntitlementService;
use App\Services\InterviewService;
use App\Services\Platform\Commercial\EntitlementOverrideService;
use Database\Seeders\RolePermissionSeeder;

/*
 * Programme Phase 2 (PB-009): entitlement gaps found in the Phase 1 audit — escalations kept running
 * after a downgrade removed automation (D-01), the XML job feed ignored job-board distribution (D-02)
 * and an override's end was never recorded (D-03). Hiding a menu is not enforcement: each is checked
 * where the work happens.
 */
function enforcementGapsSwitchOff(Tenant $tenant, Entitlement $entitlement): void
{
    app(EntitlementOverrideService::class)->set($tenant, $entitlement, false, 'Downgraded');
}

test('the XML job feed follows job-board distribution, not the careers site', function (): void {
    $this->get('/careers/acme/feed.xml')->assertOk();

    enforcementGapsSwitchOff($this->tenant, Entitlement::DistributionJobBoards);

    $this->get('/careers/acme/feed.xml')->assertNotFound();
    // The careers site itself is always included.
    $this->get('/careers/acme')->assertOk();
});

test('after automation leaves the plan, a due escalation is cancelled and nothing is sent; built-in alerts take over again', function (): void {
    informationFormsReceived();
    $this->seed(RolePermissionSeeder::class);
    $manager = Employee::factory()->create();
    User::factory()->create(['employee_id' => $manager->id])->assignRole('manager');
    $recruiter = Employee::factory()->reportingTo($manager)->create();
    User::factory()->create(['employee_id' => $recruiter->id])->assignRole('recruiter');

    AutomationRule::factory()->active()->create(['template_key' => 'interview_confirmation_reminder', 'escalation' => ['steps' => [['after' => 2, 'unit' => 'hours', 'target' => 'role:manager']], 'stop_conditions' => null]]);
    $application = CandidateApplication::factory()->create(['recruiter_id' => $recruiter->id, 'current_stage' => CandidateStage::Shortlisted]);
    app(InterviewService::class)->schedule($application, ['interviewer_id' => Interviewer::factory()->create()->employee_id, 'scheduled_at' => now()->addDays(3), 'mode' => 'video_call']);
    $escalation = AutomationEscalation::query()->sole();
    $superseded = app(AutomationRuleService::class)->supersededAlertChecks();

    enforcementGapsSwitchOff($this->tenant, Entitlement::AutomationRules);
    $this->travel(3)->hours();
    app(EscalationService::class)->process($escalation->id);

    expect($escalation->fresh())->status->toBe(EscalationStatus::Cancelled)->outcome->toBe('Automation is not part of the current plan.')
        ->and(AuditLog::query()->where('action', 'automation_escalated')->exists())->toBeFalse()
        ->and(app(AutomationRuleService::class)->supersededAlertChecks())->toBe([]);

    // With automation in the plan, the same active template rule does replace a built-in alert.
    expect($superseded)->not->toBe([]);
});

test('an override\'s end is recorded by the hourly sweep: no longer current, audited, entitlements renewed', function (): void {
    app(EntitlementOverrideService::class)->set($this->tenant, Entitlement::AiAssistant, false, 'Pilot without AI', now()->addHour());

    expect(app(EntitlementService::class)->allows(Entitlement::AiAssistant))->toBeFalse();
    $version = $this->tenant->fresh()->entitlement_version;

    $this->travel(2)->hours();
    $this->artisan('tenants:lifecycle-sweep')->expectsOutputToContain('Overrides ended: 1')->assertSuccessful();

    expect(TenantEntitlementOverride::query()->where('key', Entitlement::AiAssistant->value)->sole()->is_current)->toBeNull()
        ->and($this->tenant->fresh()->entitlement_version)->toBe($version + 1)
        ->and(AuditLog::query()->where('action', 'entitlement_override_expired')->sole()->changes['key'])->toBe(Entitlement::AiAssistant->value)
        ->and(app(EntitlementService::class)->allows(Entitlement::AiAssistant))->toBeTrue();

    $this->artisan('tenants:lifecycle-sweep')->expectsOutputToContain('Overrides ended: 0')->assertSuccessful();
});
