<?php

use App\Enums\AutomationActionStatus;
use App\Enums\AutomationExecutionStatus;
use App\Enums\AutomationFailureBehavior;
use App\Enums\AutomationScope;
use App\Enums\CandidateStage;
use App\Enums\TimelineVisibility;
use App\Events\InterviewScheduled;
use App\Jobs\RunAutomationExecutionJob;
use App\Models\AuditLog;
use App\Models\AutomationExecution;
use App\Models\AutomationRule;
use App\Models\CandidateApplication;
use App\Models\CandidateTimelineEvent;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Interview;
use App\Models\Interviewer;
use App\Models\RecruiterAction;
use App\Models\RecruitmentRequisition;
use App\Models\User;
use App\Services\Automation\AutomationEngine;
use App\Services\Automation\AutomationRuleService;
use App\Services\CandidateTimelineService;
use App\Services\InterviewService;
use App\Services\StageTransitionService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    informationFormsReceived();
    $this->seed(RolePermissionSeeder::class);
    $this->manager = Employee::factory()->create();
    User::factory()->create(['employee_id' => $this->manager->id])->assignRole('manager');
    $this->recruiter = Employee::factory()->reportingTo($this->manager)->create();
    User::factory()->create(['employee_id' => $this->recruiter->id])->assignRole('recruiter');
});

function engineApplication(Employee $recruiter, array $attributes = []): CandidateApplication
{
    return CandidateApplication::factory()->create(['recruiter_id' => $recruiter->id, 'current_stage' => CandidateStage::Shortlisted, ...$attributes]);
}

function engineInterview(CandidateApplication $application, array $data = []): Interview
{
    return app(InterviewService::class)->schedule($application, ['interviewer_id' => Interviewer::factory()->create()->employee_id, 'scheduled_at' => now()->addDays(3), 'mode' => 'video_call', ...$data]);
}

test('an interview scheduled event runs an active rule and records what happened, against the rule version', function (): void {
    $rule = AutomationRule::factory()->active()->create();

    $interview = engineInterview(engineApplication($this->recruiter));

    $execution = AutomationExecution::query()->sole();
    $action = RecruiterAction::query()->sole();

    expect($execution->status)->toBe(AutomationExecutionStatus::Completed)
        ->and($execution->automation_rule_version_id)->toBe($rule->currentVersion->id)
        ->and($execution->subject_id)->toBe($interview->id)
        ->and($execution->conditions_passed)->toBeTrue()
        ->and($execution->actionExecutions->sole()->status)->toBe(AutomationActionStatus::Completed)
        ->and($action->owner_id)->toBe($this->recruiter->id)
        ->and($action->automation_execution_id)->toBe($execution->id)
        ->and($this->recruiter->user->notifications()->where('data->viewData->execution_id', $execution->id)->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'automation_executed')->exists())->toBeTrue();
});

test('draft and paused rules never execute', function (): void {
    AutomationRule::factory()->create();
    AutomationRule::factory()->create(['status' => 'paused']);

    engineInterview(engineApplication($this->recruiter));

    expect(AutomationExecution::query()->count())->toBe(0);
});

test('a duplicate event creates only one execution and one action', function (): void {
    AutomationRule::factory()->active()->create();
    $interview = engineInterview(engineApplication($this->recruiter));

    InterviewScheduled::dispatch($interview);
    InterviewScheduled::dispatch($interview);

    expect(AutomationExecution::query()->count())->toBe(1)
        ->and(RecruiterAction::query()->count())->toBe(1);
});

test('delivering the same execution job again does not repeat its actions (Phase 8.3)', function (): void {
    AutomationRule::factory()->active()->create();
    engineInterview(engineApplication($this->recruiter));
    $execution = AutomationExecution::query()->sole();

    (new RunAutomationExecutionJob($execution->id))->handle(app(AutomationEngine::class));
    (new RunAutomationExecutionJob($execution->id))->handle(app(AutomationEngine::class));

    expect(RecruiterAction::query()->count())->toBe(1)
        ->and($execution->fresh()->status)->not->toBe(AutomationExecutionStatus::Pending);
});

test('conditions that are not met skip the run with a readable trace', function (): void {
    AutomationRule::factory()->active()->create(['conditions' => ['match' => 'all', 'rules' => [
        ['field' => 'interview.mode_unknown', 'operator' => 'equals', 'value' => 'x'],
    ]]]);
    AutomationRule::factory()->active()->create(['conditions' => ['match' => 'all', 'rules' => [
        ['field' => 'application.stage', 'operator' => 'equals', 'value' => CandidateStage::Selected->value],
    ]]]);

    engineInterview(engineApplication($this->recruiter));

    $executions = AutomationExecution::query()->get();

    expect($executions)->toHaveCount(2)
        ->and($executions->every(fn (AutomationExecution $e) => $e->status === AutomationExecutionStatus::Skipped && $e->skip_reason === 'Conditions not met.'))->toBeTrue()
        ->and($executions->last()->condition_results[0])->toMatchArray(['label' => 'Application: Stage (milestone)', 'passed' => false])
        ->and(RecruiterAction::query()->count())->toBe(0);
});

test('a rule scoped to a department ignores records from other departments', function (): void {
    $department = Department::factory()->create();
    AutomationRule::factory()->active()->create(['scope_type' => AutomationScope::Department, 'scope_id' => $department->id]);

    engineInterview(engineApplication($this->recruiter));
    engineInterview(engineApplication($this->recruiter, ['requisition_id' => RecruitmentRequisition::factory()->create(['department_id' => $department->id])->id]));

    expect(AutomationExecution::query()->count())->toBe(1);
});

test('one failing action leaves the run partially completed and a retry only re-runs the failed action', function (): void {
    AutomationRule::factory()->active()->withActions([
        ['type' => 'create_action', 'action_type' => 'confirm_interview', 'owner' => 'recruiter', 'priority' => 'high', 'title' => 'Confirm'],
        ['type' => 'notify', 'recipient' => 'requisition_manager', 'priority' => 'medium', 'title' => 'Heads up'],
    ])->create();
    $managerWithoutLogin = Employee::factory()->create();

    engineInterview(engineApplication($this->recruiter, ['requisition_id' => RecruitmentRequisition::factory()->create(['manager_id' => $managerWithoutLogin->id])->id]));
    $execution = AutomationExecution::query()->sole();

    expect($execution->status)->toBe(AutomationExecutionStatus::PartiallyCompleted)
        ->and($execution->actionExecutions[1]->status)->toBe(AutomationActionStatus::Failed)
        ->and($execution->failure_reason)->toContain('No active recipient');

    User::factory()->create(['employee_id' => $managerWithoutLogin->id]);

    app(AutomationEngine::class)->retry($execution);

    expect($execution->fresh()->status)->toBe(AutomationExecutionStatus::Completed)
        ->and($execution->fresh()->retry_count)->toBe(1)
        ->and(RecruiterAction::query()->count())->toBe(1)
        ->and($execution->actionExecutions()->pluck('attempts')->all())->toBe([1, 2]);
});

test('a rule set to stop on failure skips the remaining actions', function (): void {
    AutomationRule::factory()->active()->withActions([
        ['type' => 'notify', 'recipient' => 'requisition_manager', 'priority' => 'medium', 'title' => 'Heads up'],
        ['type' => 'create_action', 'action_type' => 'confirm_interview', 'owner' => 'recruiter', 'priority' => 'high', 'title' => 'Confirm'],
    ])->create(['failure_behavior' => AutomationFailureBehavior::Stop]);

    engineInterview(engineApplication($this->recruiter, ['requisition_id' => RecruitmentRequisition::factory()->create(['manager_id' => Employee::factory()->create()->id])->id]));
    $execution = AutomationExecution::query()->sole();

    expect($execution->status)->toBe(AutomationExecutionStatus::Failed)
        ->and($execution->actionExecutions[1]->status)->toBe(AutomationActionStatus::Skipped)
        ->and(RecruiterAction::query()->count())->toBe(0);
});

test('cooldown stops the same rule running again for the same record', function (): void {
    AutomationRule::factory()->active()->create(['trigger' => 'interview.rescheduled', 'cooldown_minutes' => 1440]);
    $interview = engineInterview(engineApplication($this->recruiter));

    app(InterviewService::class)->reschedule($interview, now()->addDays(4));
    $this->travel(1)->minutes();
    app(InterviewService::class)->reschedule($interview->fresh(), now()->addDays(5));

    $statuses = AutomationExecution::query()->orderBy('id')->get();

    expect($statuses->pluck('status')->all())->toBe([AutomationExecutionStatus::Completed, AutomationExecutionStatus::Skipped])
        ->and($statuses->last()->skip_reason)->toContain('Cooldown')
        ->and(RecruiterAction::query()->count())->toBe(1);
});

test('the daily execution limit stops a rule from running more than allowed', function (): void {
    AutomationRule::factory()->active()->create(['max_executions_per_day' => 1]);

    engineInterview(engineApplication($this->recruiter));
    engineInterview(engineApplication($this->recruiter));

    expect(AutomationExecution::query()->orderBy('id')->pluck('status')->all())->toBe([AutomationExecutionStatus::Completed, AutomationExecutionStatus::Skipped])
        ->and(AutomationExecution::query()->latest('id')->first()->skip_reason)->toContain('Daily limit');
});

test('a rule whose action re-triggers itself is stopped by loop prevention and audited', function (): void {
    AutomationRule::factory()->active()->on('candidate.stage_changed')->withActions([
        ['type' => 'move_stage', 'stage' => CandidateStage::Connected->value],
    ])->create();

    $application = engineApplication($this->recruiter, ['current_stage' => CandidateStage::Sourced]);
    app(StageTransitionService::class)->transitionTo($application, CandidateStage::ContactAttempted);

    $executions = AutomationExecution::query()->orderBy('id')->get();

    expect($application->fresh()->current_stage)->toBe(CandidateStage::Connected)
        ->and($executions)->toHaveCount(2)
        ->and($executions[1]->status)->toBe(AutomationExecutionStatus::Skipped)
        ->and($executions[1]->skip_reason)->toContain('Loop prevented')
        ->and($executions[1]->parent_execution_id)->toBe($executions[0]->id)
        ->and($executions[1]->depth)->toBe(1)
        ->and(AuditLog::query()->where('action', 'automation_loop_prevented')->exists())->toBeTrue();
});

test('chains of different rules stop at the maximum chain depth', function (): void {
    config(['automation.max_chain_depth' => 1]);
    $stageIs = fn (CandidateStage $stage): array => ['match' => 'all', 'rules' => [['field' => 'event.new_stage', 'operator' => 'equals', 'value' => $stage->value]]];

    AutomationRule::factory()->active()->on('candidate.stage_changed', $stageIs(CandidateStage::ContactAttempted))->withActions([['type' => 'move_stage', 'stage' => CandidateStage::Connected->value]])->create();
    AutomationRule::factory()->active()->on('candidate.stage_changed', $stageIs(CandidateStage::Connected))->withActions([['type' => 'move_stage', 'stage' => CandidateStage::Interested->value]])->create();

    $application = engineApplication($this->recruiter, ['current_stage' => CandidateStage::Sourced]);
    app(StageTransitionService::class)->transitionTo($application, CandidateStage::ContactAttempted);

    expect($application->fresh()->current_stage)->toBe(CandidateStage::Connected)
        ->and(AutomationExecution::query()->where('skip_reason', 'like', '%maximum automation chain depth%')->exists())->toBeTrue();
});

test('a run the editor chose to keep uses the rule version it was created with after the rule is edited', function (): void {
    $admin = User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('chro');
    $rule = AutomationRule::factory()->create(['timing' => ['mode' => 'delay', 'amount' => 2, 'unit' => 'hours', 'anchor' => 'event']]);
    app(AutomationRuleService::class)->activate($rule, $admin, 'Reviewed and approved');

    engineInterview(engineApplication($this->recruiter));
    $execution = AutomationExecution::query()->sole();

    app(AutomationRuleService::class)->update($rule, ['actions' => [['type' => 'add_audit_event', 'note' => 'changed']]], $admin, 'Record differently', keepPendingRuns: true);
    $this->travel(3)->hours();
    $this->artisan('recruitment:automation:process')->assertSuccessful();

    expect($rule->fresh()->version)->toBe(2)
        ->and($execution->fresh()->status)->toBe(AutomationExecutionStatus::Completed)
        ->and($execution->fresh()->ruleVersion->version)->toBe(1)
        ->and(RecruiterAction::query()->count())->toBe(1);
});

test('a run timed before an interview waits, and is dropped if the interview is rescheduled', function (): void {
    AutomationRule::factory()->active()->create(['timing' => ['mode' => 'delay', 'amount' => 24, 'unit' => 'hours', 'direction' => 'before', 'anchor' => 'interview.scheduled_at']]);
    $interview = engineInterview(engineApplication($this->recruiter), ['scheduled_at' => now()->addDays(3)->startOfHour()]);
    $execution = AutomationExecution::query()->sole();

    expect($execution->status)->toBe(AutomationExecutionStatus::Pending)
        ->and($execution->scheduled_for->equalTo($interview->scheduled_at->copy()->subDay()))->toBeTrue();

    app(InterviewService::class)->reschedule($interview, now()->addDays(5));
    $this->travel(2)->days();
    $this->artisan('recruitment:automation:process')->assertSuccessful();

    expect($execution->fresh()->status)->toBe(AutomationExecutionStatus::Skipped)
        ->and($execution->fresh()->skip_reason)->toContain('rescheduled')
        ->and(RecruiterAction::query()->count())->toBe(0);
});

test('pausing a rule cancels its runs that have not happened yet', function (): void {
    $admin = User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('chro');
    $rule = AutomationRule::factory()->active()->create(['timing' => ['mode' => 'delay', 'amount' => 1, 'unit' => 'hours', 'anchor' => 'event']]);
    engineInterview(engineApplication($this->recruiter));

    app(AutomationRuleService::class)->pause($rule, $admin, 'Paused for review');
    $this->travel(2)->hours();
    $this->artisan('recruitment:automation:process')->assertSuccessful();

    expect(AutomationExecution::query()->sole()->status)->toBe(AutomationExecutionStatus::Cancelled)
        ->and(RecruiterAction::query()->count())->toBe(0);
});

test('a run whose worker died after an action started is marked failed so it can be retried', function (): void {
    $execution = AutomationExecution::factory()->create(['status' => AutomationExecutionStatus::Running]);
    $execution->forceFill(['started_at' => now()->subHours(2)])->save();
    $execution->actionExecutions()->create(['position' => 0, 'action_type' => 'create_action']);

    $this->artisan('recruitment:automation:process')->assertSuccessful();

    expect($execution->fresh()->status)->toBe(AutomationExecutionStatus::Failed)
        ->and($execution->fresh()->isRetryable())->toBeTrue();
});

test('timeline notes written by automation stay internal and never reach the candidate portal', function (): void {
    AutomationRule::factory()->active()->withActions([['type' => 'add_timeline_event', 'title' => 'Automation: recruiter chased interviewer']])->create();

    $interview = engineInterview(engineApplication($this->recruiter));
    $candidate = $interview->candidateApplication->candidate;

    expect(CandidateTimelineEvent::query()->where('title', 'Automation: recruiter chased interviewer')->sole()->visibility)->toBe(TimelineVisibility::Internal)
        ->and(app(CandidateTimelineService::class)->forPortal($candidate)->pluck('title')->all())->not->toContain('Automation: recruiter chased interviewer');
});

test('a rule that already reached its daily limit records the skip when the event happens and queues no job (Phase 8.9)', function (): void {
    Queue::fake();
    $rule = AutomationRule::factory()->active()->create(['max_executions_per_day' => 1]);
    AutomationExecution::query()->forceCreate([
        'automation_rule_id' => $rule->id, 'automation_rule_version_id' => $rule->currentVersion->id, 'trigger' => $rule->trigger,
        'subject_type' => (new Interview)->getMorphClass(), 'subject_id' => 999999, 'idempotency_key' => 'earlier-run-today',
        'status' => AutomationExecutionStatus::Completed, 'scheduled_for' => now(), 'triggered_at' => now(), 'started_at' => now()->subMinute(), 'completed_at' => now(), 'depth' => 0,
    ]);

    engineInterview(engineApplication($this->recruiter));
    engineInterview(engineApplication($this->recruiter));

    $skipped = AutomationExecution::query()->where('subject_id', '!=', 999999)->get();

    expect($skipped)->toHaveCount(2)
        ->and($skipped->pluck('status')->unique()->all())->toBe([AutomationExecutionStatus::Skipped])
        ->and($skipped->every(fn (AutomationExecution $run) => str_starts_with((string) $run->skip_reason, 'Daily limit: this rule already ran 1 time(s) today (limit 1).')))->toBeTrue()
        ->and($skipped->every(fn (AutomationExecution $run) => $run->completed_at !== null))->toBeTrue();
    Queue::assertNotPushed(RunAutomationExecutionJob::class);
});

test('below its daily limit a rule still queues its run (Phase 8.9)', function (): void {
    Queue::fake();
    AutomationRule::factory()->active()->create(['max_executions_per_day' => 5]);

    engineInterview(engineApplication($this->recruiter));

    expect(AutomationExecution::query()->sole()->status)->toBe(AutomationExecutionStatus::Pending);
    Queue::assertPushed(RunAutomationExecutionJob::class, 1);
});

test('cleanup prunes old runs skipped by the daily limit in batches and keeps runs that acted (Phase 8.9)', function (): void {
    $rule = AutomationRule::factory()->active()->create();
    $make = fn (string $key, AutomationExecutionStatus $status, ?string $reason, int $daysAgo) => AutomationExecution::query()->forceCreate([
        'automation_rule_id' => $rule->id, 'trigger' => $rule->trigger, 'subject_type' => (new Interview)->getMorphClass(), 'subject_id' => 1,
        'idempotency_key' => $key, 'status' => $status, 'skip_reason' => $reason, 'scheduled_for' => now(), 'triggered_at' => now(), 'depth' => 0,
        'created_at' => now()->subDays($daysAgo),
    ]);
    $oldLimitSkip = $make('old-limit', AutomationExecutionStatus::Skipped, 'Daily limit: this rule already ran 500 time(s) today (limit 500).', 120);
    $recentLimitSkip = $make('recent-limit', AutomationExecutionStatus::Skipped, 'Daily limit: this rule already ran 500 time(s) today (limit 500).', 3);
    $oldCompleted = $make('old-completed', AutomationExecutionStatus::Completed, null, 120);

    $this->artisan('recruitment:automation:cleanup')->assertSuccessful();

    expect(AutomationExecution::query()->whereKey($oldLimitSkip->id)->exists())->toBeFalse()
        ->and(AutomationExecution::query()->whereKey($recentLimitSkip->id)->exists())->toBeTrue()
        ->and(AutomationExecution::query()->whereKey($oldCompleted->id)->exists())->toBeTrue();
});

test('a cancel that loses the race to a worker claim leaves the run to the worker (Phase 8.9, P89-DQ-010)', function (): void {
    AutomationRule::factory()->active()->create(['timing' => ['mode' => 'delay', 'amount' => 1, 'unit' => 'hours', 'anchor' => 'event']]);
    engineInterview(engineApplication($this->recruiter));
    $seenAsPending = AutomationExecution::query()->sole();

    AutomationExecution::query()->whereKey($seenAsPending->id)->update(['status' => AutomationExecutionStatus::Running, 'started_at' => now()]);

    expect(fn () => app(AutomationEngine::class)->cancel($seenAsPending, reason: 'Stop it'))->toThrow(DomainException::class)
        ->and($seenAsPending->fresh()->status)->toBe(AutomationExecutionStatus::Running)
        ->and(AuditLog::query()->where('action', 'automation_cancelled')->exists())->toBeFalse();
});

test('a run the stuck-work sweep failed meanwhile is not overwritten when its worker finishes (Phase 8.9, P89-DQ-010)', function (): void {
    AutomationRule::factory()->active()->create(['timing' => ['mode' => 'delay', 'amount' => 1, 'unit' => 'hours', 'anchor' => 'event']]);
    engineInterview(engineApplication($this->recruiter));
    $execution = AutomationExecution::query()->sole();
    $this->travel(2)->hours();

    $sweptOnce = true;
    AutomationExecution::saved(function (AutomationExecution $saved) use (&$sweptOnce): void {
        if ($sweptOnce && $saved->status === AutomationExecutionStatus::Running && $saved->conditions_passed !== null) {
            $sweptOnce = false;
            AutomationExecution::query()->whereKey($saved->id)->update(['status' => AutomationExecutionStatus::Failed, 'failure_reason' => 'The run was interrupted (worker stopped).']);
        }
    });

    app(AutomationEngine::class)->run($execution->id);

    expect($execution->fresh()->status)->toBe(AutomationExecutionStatus::Failed)
        ->and($execution->fresh()->failure_reason)->toContain('interrupted');
});
