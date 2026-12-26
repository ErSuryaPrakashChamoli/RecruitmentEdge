<?php

use App\Enums\CandidateStage;
use App\Enums\InterviewStatus;
use App\Enums\OfferStatus;
use App\Enums\SalaryApprovalStatus;
use App\Enums\SalaryApprovalStepStatus;
use App\Enums\SalaryApprover;
use App\Models\AuditLog;
use App\Models\CandidateApplication;
use App\Models\CandidateDocument;
use App\Models\Employee;
use App\Models\Interview;
use App\Models\Location;
use App\Models\Offer;
use App\Models\SalaryApproval;
use App\Models\SalaryApprovalLevel;
use App\Models\SalaryStructure;
use App\Models\User;
use App\Services\OfferService;
use App\Services\SalaryApprovals\SalaryApprovalLevels;
use App\Services\SalaryApprovals\SalaryApprovals;
use App\Services\SalaryApprovals\SalaryApprovalService;
use Database\Seeders\RolePermissionSeeder;

beforeEach(function (): void {
    salaryDocumentsOnFile();
    $this->seed(RolePermissionSeeder::class);

    $person = fn (string $role, ?Employee $manager = null, string $name = ''): User => User::factory()->create([
        'name' => $name ?: fake()->unique()->name(),
        'employee_id' => Employee::factory()->create(['reports_to_id' => $manager?->id])->id,
    ])->assignRole($role);

    $this->head = $person('vp_hr', name: 'Head');
    $this->manager = $person('manager', $this->head->employee, 'Manager');
    $this->recruiter = $person('recruiter', $this->manager->employee, 'Recruiter');
    $this->finance = $person('employee', name: 'Finance');

    SalaryStructure::factory()->default()->create(['name' => 'Standard']);
    $this->mumbai = Location::factory()->create(['state' => 'Maharashtra', 'country' => 'India']);
    $this->application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::Selected, 'recruiter_id' => $this->recruiter->employee_id]);
    // Somebody who has worked before: their salary goes for approval with proof of what they earn now.
    CandidateDocument::factory()->payProof($this->application->candidate)->create();
    $this->offers = app(OfferService::class);
    $this->decisions = app(SalaryApprovalService::class);
});

/**
 * @param  array<string, mixed>  $with
 * @return array<string, mixed>
 */
function termsToApprove(array $with = []): array
{
    return [
        'offer_code' => fake()->unique()->bothify('OFR-####'),
        'candidate_application_id' => test()->application->id,
        'designation_id' => test()->application->requisition->designation_id,
        'location_id' => test()->mumbai->id,
        'offer_date' => now()->toDateString(),
        'offer_expiry' => now()->addMonth()->toDateString(),
        'expected_joining_date' => now()->addWeeks(3)->toDateString(),
        'offered_ctc' => 600000,
        'joining_bonus' => 20000,
        ...$with,
    ];
}

function managerThenFinance(): void
{
    SalaryApprovalLevel::factory()->create(['name' => 'Reporting manager', 'approver' => SalaryApprover::Manager]);
    SalaryApprovalLevel::factory()->people(test()->finance)->create(['name' => 'Finance']);
}

/**
 * @param  array<string, mixed>  $with
 */
function sentSalary(array $with = []): SalaryApproval
{
    return test()->offers->propose(termsToApprove($with), test()->recruiter)->latestSalaryApproval();
}

function approveAs(User $user, SalaryApproval $approval, array $pay = [], ?string $remarks = null): SalaryApproval
{
    return test()->decisions->approve($approval->refresh()->currentStep(), $user, $pay, $remarks);
}

test('a salary goes through every level in order, and the recruiter then sends out exactly that salary', function (): void {
    managerThenFinance();

    $approval = sentSalary();
    $offer = $approval->offer;

    expect($offer->status)->toBe(OfferStatus::Draft)
        ->and($this->application->refresh()->current_stage)->toBe(CandidateStage::Selected)
        // Everything goes: components, the company's contributions, deductions and statutory items.
        ->and($approval->current()->breakup->row('pf_employer')['monthly'])->toBeGreaterThan(0)
        ->and($approval->current()->breakup->row('pf_employee')['monthly'])->toBeGreaterThan(0)
        ->and($approval->current()->breakup->toArray())->toEqual($offer->breakup()->toArray())
        ->and(fn () => approveAs($this->finance, $approval))->toThrow(DomainException::class, 'not waiting for your approval');

    approveAs($this->manager, $approval);

    expect($approval->refresh()->status)->toBe(SalaryApprovalStatus::Pending)
        ->and($approval->currentStep()->name)->toBe('Finance')
        ->and(fn () => $this->offers->sendOut($offer, $this->recruiter->employee))->toThrow(DomainException::class);

    approveAs($this->finance, $approval);

    expect($approval->refresh()->status)->toBe(SalaryApprovalStatus::Approved);

    $approved = $offer->refresh()->breakup()->toArray();
    // The structure changes after the approval: the offer still goes out as approved.
    SalaryStructure::query()->first()->update(['statutory' => array_replace_recursive(SalaryStructure::query()->first()->statutory, ['pf' => ['on' => false]])]);
    $this->offers->sendOut($offer, $this->recruiter->employee);

    expect($offer->refresh()->status)->toBe(OfferStatus::Released)
        ->and($offer->breakup()->toArray())->toEqual($approved)
        ->and((float) $offer->offered_ctc)->toEqual(600000)
        ->and($this->application->refresh()->current_stage)->toBe(CandidateStage::OfferReleased);
});

test('each level may change the salary before approving it, and says why', function (): void {
    managerThenFinance();
    $approval = sentSalary();

    expect(fn () => approveAs($this->manager, $approval, ['offered_ctc' => 540000]))->toThrow(DomainException::class, 'why')
        ->and((float) $approval->offer->refresh()->offered_ctc)->toEqual(600000);

    approveAs($this->manager, $approval, ['offered_ctc' => 540000], 'Above the band');
    approveAs($this->finance, $approval, ['joining_bonus' => 0, 'offered_ctc' => 540000], 'No bonus this year');

    $offer = $approval->refresh()->offer->refresh();

    expect($approval->status)->toBe(SalaryApprovalStatus::Approved)
        ->and((float) $offer->offered_ctc)->toEqual(540000)
        ->and((float) $offer->joining_bonus)->toEqual(0)
        ->and($offer->breakup()->ctc)->toEqual(540000)
        ->and($approval->sent()->ctc)->toEqual(600000)
        ->and($approval->steps[0]->changedTo()->ctc)->toEqual(540000)
        ->and($approval->steps[0]->remarks)->toBe('Above the band')
        ->and($approval->steps[1]->changedTo()->changesFrom($approval->steps[0]->changedTo()))->toHaveCount(1)
        ->and($approval->current()->isSameAs($approval->steps[1]->changedTo()))->toBeTrue();
});

test('an approver cannot change what is not pay', function (): void {
    managerThenFinance();
    $approval = sentSalary();
    $offer = $approval->offer;

    approveAs($this->manager, $approval, ['offered_ctc' => 540000, 'candidate_application_id' => 0, 'designation_id' => null, 'status' => 'released'], 'Band');

    expect($offer->refresh())->status->toBe(OfferStatus::Draft)
        ->designation_id->toBe($this->application->requisition->designation_id)
        ->candidate_application_id->toBe($this->application->id);
});

test('nobody approves a salary they sent themselves', function (): void {
    SalaryApprovalLevel::factory()->people($this->manager)->create(['name' => 'Manager']);

    expect(fn () => $this->offers->propose(termsToApprove(), $this->manager))
        ->toThrow(DomainException::class, 'Nobody else can approve this salary at "Manager"')
        ->and(Offer::query()->count())->toBe(0);

    SalaryApprovalLevel::query()->sole()->update(['user_ids' => [$this->manager->id, $this->head->id]]);
    $approval = $this->offers->propose(termsToApprove(), $this->manager)->latestSalaryApproval();

    expect(fn () => approveAs($this->manager, $approval))->toThrow(DomainException::class)
        ->and(approveAs($this->head, $approval)->status)->toBe(SalaryApprovalStatus::Approved);
});

test('while a salary is with the approvers, and once it is approved, the recruiter cannot change it, nor anything else on the approved offer', function (): void {
    managerThenFinance();
    $approval = sentSalary();
    $offer = $approval->offer;
    $changesPay = fn () => $this->offers->updateTerms($offer->refresh(), ['offered_ctc' => 900000], $this->recruiter);

    expect($changesPay)->toThrow(DomainException::class, 'with the approvers');

    // While the approvers look at it the rest may still change, and saving the form as it is does not touch the salary.
    $before = $offer->refresh()->salary_breakup;
    $this->offers->updateTerms($offer, [...$offer->only(['designation_id', 'location_id', 'offered_ctc', 'variable_salary', 'joining_bonus', 'salary_structure_id', 'salary_options', 'expected_joining_date']), 'offer_expiry' => now()->addWeeks(6)->toDateString()], $this->recruiter);

    expect($offer->refresh()->offer_expiry->toDateString())->toBe(now()->addWeeks(6)->toDateString())
        ->and($offer->salary_breakup)->toEqual($before);

    approveAs($this->manager, $approval);
    approveAs($this->finance, $approval);

    expect($changesPay)->toThrow(DomainException::class, 'nothing on this offer can change')
        ->and(fn () => $this->offers->updateTerms($offer->refresh(), ['offer_expiry' => now()->addWeeks(8)->toDateString()], $this->recruiter))->toThrow(DomainException::class, 'nothing on this offer can change')
        ->and(fn () => $this->offers->updateTerms($offer->refresh(), ['remarks' => 'Changed'], $this->recruiter))->toThrow(DomainException::class, 'nothing on this offer can change')
        ->and($offer->refresh()->offer_expiry->toDateString())->toBe(now()->addWeeks(6)->toDateString());
});

test('a salary that is sent back is changed and starts again at the first level', function (): void {
    managerThenFinance();
    $approval = sentSalary();
    approveAs($this->manager, $approval);

    expect(fn () => $this->decisions->sendBack($approval->refresh()->currentStep(), $this->finance, ' '))->toThrow(DomainException::class);
    $this->decisions->sendBack($approval->currentStep(), $this->finance, 'Over budget');
    $offer = $approval->offer->refresh();

    expect($approval->refresh()->status)->toBe(SalaryApprovalStatus::SentBack)
        ->and($approval->close_reason)->toBe('Over budget')
        ->and(fn () => $this->offers->sendOut($offer, $this->recruiter->employee))->toThrow(DomainException::class, 'sent back');

    $this->offers->updateTerms($offer, ['offered_ctc' => 500000], $this->recruiter);
    $again = $this->offers->sendForApproval($offer->refresh(), $this->recruiter);

    expect($again->currentStep()->position)->toBe(1)
        ->and($again->current()->ctc)->toEqual(500000)
        ->and($approval->refresh()->current()->ctc)->toEqual(600000);
});

test('the recruiter can take a salary back, also after the approval, and it then needs approval again', function (): void {
    managerThenFinance();
    $approval = sentSalary();
    $this->decisions->takeBack($approval, $this->recruiter, 'Typed the wrong figure');

    expect($approval->refresh()->status)->toBe(SalaryApprovalStatus::Closed)
        ->and($approval->steps->pluck('status')->unique()->all())->toBe([SalaryApprovalStepStatus::Closed]);

    $second = $this->offers->sendForApproval($approval->offer->refresh(), $this->recruiter);
    approveAs($this->manager, $second);
    approveAs($this->finance, $second);
    $this->decisions->takeBack($second->refresh(), $this->recruiter, 'The candidate wants more');

    expect(fn () => $this->offers->sendOut($second->offer->refresh(), $this->recruiter->employee))->toThrow(DomainException::class, 'has to be approved first')
        ->and(fn () => $this->decisions->takeBack($second->refresh(), $this->recruiter, 'Again'))->toThrow(DomainException::class);
});

test('a decision is on the level that was shown, and only once', function (): void {
    SalaryApprovalLevel::factory()->people($this->finance)->create(['name' => 'First']);
    SalaryApprovalLevel::factory()->people($this->finance)->create(['name' => 'Second']);
    $approval = sentSalary();
    $first = $approval->currentStep();
    $this->decisions->approve($first, $this->finance);

    // The second click of a double click does not approve the next level too.
    expect(fn () => $this->decisions->approve($first->fresh(), $this->finance))->toThrow(DomainException::class, '"First" has decided')
        ->and($approval->refresh()->currentStep()->name)->toBe('Second');
});

test('without levels nothing changes: the offer is raised and released as before', function (): void {
    $offer = $this->offers->raise(termsToApprove(), $this->recruiter->employee);

    expect($offer->status)->toBe(OfferStatus::Initiated)
        ->and(fn () => $this->offers->moveTo($offer, OfferStatus::Released, $this->recruiter->employee))->toThrow(DomainException::class, 'offers.release')
        ->and($this->offers->moveTo($offer, OfferStatus::Released, $this->manager->employee)->status)->toBe(OfferStatus::Released)
        ->and(fn () => $this->offers->sendForApproval($offer, $this->recruiter))->toThrow(DomainException::class);
});

test('with levels no offer gets around the approval', function (): void {
    $old = $this->offers->raise(termsToApprove(), $this->recruiter->employee);
    managerThenFinance();

    // An offer raised before the levels were set, by somebody who may release.
    expect(fn () => $this->offers->moveTo($old, OfferStatus::Released, $this->manager->employee))->toThrow(DomainException::class, 'has to be approved first');

    $other = ['candidate_application_id' => CandidateApplication::factory()->create(['current_stage' => CandidateStage::Selected, 'recruiter_id' => $this->recruiter->employee_id])->id];

    expect(fn () => $this->offers->raise(termsToApprove($other), $this->manager->employee))->toThrow(DomainException::class)
        ->and(fn () => $this->offers->create(termsToApprove([...$other, 'status' => OfferStatus::Initiated]), $this->manager->employee))->toThrow(DomainException::class);

    $approval = $this->offers->sendForApproval($old->refresh(), $this->recruiter);
    approveAs($this->manager, $approval);
    approveAs($this->finance, $approval);

    expect($this->offers->sendOut($old->refresh(), $this->recruiter->employee)->status)->toBe(OfferStatus::Released);
});

test('a salary without its breakup is not sent', function (): void {
    managerThenFinance();
    // Applies to no position by itself, so the offer has nothing to be split with.
    SalaryStructure::query()->update(['is_default' => false]);

    expect(fn () => sentSalary())->toThrow(DomainException::class, 'no breakup');
});

test('a withdrawn offer ends its request', function (): void {
    managerThenFinance();
    $approval = sentSalary();
    $this->offers->moveTo($approval->offer, OfferStatus::Withdrawn, $this->recruiter->employee);

    expect($approval->refresh()->status)->toBe(SalaryApprovalStatus::Closed)
        ->and(fn () => $this->decisions->approve($approval->steps->first(), $this->manager))->toThrow(DomainException::class);
});

test('levels: a role, the manager above, and changes while a salary is on its way', function (): void {
    $this->actingAs($this->head);
    $levels = app(SalaryApprovalLevels::class);
    $this->head->givePermissionTo('settings.manage');
    $levels->save([
        ['name' => 'Second manager', 'approver' => 'second_manager'],
        ['name' => 'HR heads', 'approver' => 'role', 'role_key' => 'vp_hr'],
        ['name' => 'Finance', 'approver' => 'people', 'user_ids' => [$this->finance->id]],
    ], $this->head);

    $approval = sentSalary();
    $names = fn (int $index) => $levels->approversOf($approval->steps[$index]->level, $this->application, $this->recruiter->id)->pluck('name')->all();

    expect($names(0))->toBe(['Head'])->and($names(1))->toBe(['Head'])->and($names(2))->toBe(['Finance']);

    // Taking a level away and turning the order round counts for the next salary, not for this one.
    [$second, , $finance] = $levels->all()->all();
    $levels->save([
        ['id' => $finance->id, 'name' => 'Finance', 'approver' => 'people', 'user_ids' => [$this->finance->id]],
        ['id' => $second->id, 'name' => 'Second manager', 'approver' => 'second_manager'],
    ], $this->head);
    approveAs($this->head, $approval);
    approveAs($this->head, $approval);

    expect($approval->refresh()->currentStep()->name)->toBe('Finance')
        ->and($levels->all()->pluck('name')->all())->toBe(['Finance', 'Second manager'])
        ->and(fn () => $levels->save([], $this->recruiter))->toThrow(DomainException::class)
        ->and(fn () => $levels->save([['name' => 'X', 'approver' => 'people', 'user_ids' => []]], $this->head))->toThrow(DomainException::class);
});

/**
 * Somebody with a login and no permission for offers: an interviewer.
 */
function finalRoundPerson(string $name): User
{
    return User::factory()->create(['name' => $name, 'employee_id' => Employee::factory()->create()->id])->assignRole('employee');
}

function interviewedBy(User $interviewer, int $round, InterviewStatus $status = InterviewStatus::Completed): Interview
{
    return Interview::factory()->for(test()->application)->create(['round_number' => $round, 'status' => $status, 'interviewer_id' => $interviewer->employee_id]);
}

test('the interviewer of the final round approves the salary, and nobody of an earlier round', function (): void {
    SalaryApprovalLevel::factory()->create(['name' => 'Final interviewer', 'approver' => SalaryApprover::FinalRoundInterviewer]);
    [$first, $second, $final, $missed] = array_map(finalRoundPerson(...), ['First', 'Second', 'Final', 'Missed']);
    interviewedBy($first, 1);
    interviewedBy($second, 2);
    interviewedBy($final, 5);
    interviewedBy($missed, 5, InterviewStatus::NoShow);

    $approval = sentSalary();

    expect(app(SalaryApprovals::class)->approversNow($approval)->pluck('name')->all())->toBe(['Final'])
        ->and(app(SalaryApprovals::class)->waitingFor($final))->toBe([$approval->id])
        ->and($final->can('decide', $approval))->toBeTrue()
        ->and($second->can('decide', $approval))->toBeFalse()
        ->and($missed->can('decide', $approval))->toBeFalse()
        ->and(fn () => approveAs($second, $approval))->toThrow(DomainException::class);

    expect(approveAs($final, $approval)->status)->toBe(SalaryApprovalStatus::Approved);
});

test('without a Final round the interviewer of the last round held decides, and a salary nobody else can decide on is not sent', function (): void {
    SalaryApprovalLevel::factory()->create(['name' => 'Final interviewer', 'approver' => SalaryApprover::FinalRoundInterviewer]);

    // Nobody has interviewed the candidate yet.
    expect(fn () => sentSalary())->toThrow(DomainException::class, 'Nobody else can approve this salary at "Final interviewer"');

    interviewedBy(finalRoundPerson('First'), 1);
    interviewedBy(finalRoundPerson('Second'), 2);
    interviewedBy(finalRoundPerson('Final'), 5, InterviewStatus::Cancelled);

    expect(app(SalaryApprovals::class)->approversNow(sentSalary())->pluck('name')->all())->toBe(['Second']);

    // The recruiter held the last round: they would approve their own proposal.
    $this->application = CandidateApplication::factory()->create(['current_stage' => CandidateStage::Selected, 'recruiter_id' => $this->recruiter->employee_id]);
    interviewedBy($this->recruiter, 1);

    expect(fn () => sentSalary())->toThrow(DomainException::class, 'Nobody else can approve this salary')
        ->and(Offer::query()->where('candidate_application_id', $this->application->id)->exists())->toBeFalse();
});

test('the audit trail says who decided what, without an amount', function (): void {
    managerThenFinance();
    $approval = sentSalary();
    approveAs($this->manager, $approval, ['offered_ctc' => 540000], 'Down to 540000');

    $log = AuditLog::query()->whereIn('action', ['salary_sent_for_approval', 'salary_approved_at_level'])->get();

    expect($log)->toHaveCount(2)
        ->and(json_encode($log->pluck('changes')))->toContain('Reporting manager')->not->toContain('540000')->not->toContain('600000');
});
