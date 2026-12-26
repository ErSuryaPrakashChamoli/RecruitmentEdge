<?php

use App\Enums\CandidateStage;
use App\Enums\OfferRevisionStatus;
use App\Enums\OfferStatus;
use App\Enums\SalaryApprovalStatus;
use App\Mail\StaffNoticeMail;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\CandidateDocument;
use App\Models\Offer;
use App\Models\SalaryApproval;
use App\Models\SalaryApprovalLevel;
use App\Models\SalaryStructure;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Notices\DailySummary;
use App\Services\OfferService;
use App\Services\RecruitmentActionCenterService;
use App\Services\SalaryApprovals\SalaryApprovalLevels;
use App\Services\SalaryApprovals\SalaryApprovals;
use App\Services\SalaryApprovals\SalaryApprovalService;
use App\Services\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Mail;

beforeEach(function (): void {
    salaryDocumentsOnFile();
    $this->seed(RolePermissionSeeder::class);
    Mail::fake();

    $this->manager = staffMember('manager', staffMember('chro'));
    $this->recruiter = staffMember('recruiter', $this->manager);
    $this->finance = staffMember('employee');
    SalaryStructure::factory()->default()->create(['name' => 'Standard']);
    SalaryApprovalLevel::factory()->create(['name' => 'Reporting manager']);
    SalaryApprovalLevel::factory()->people($this->finance)->create(['name' => 'Finance desk']);

    $this->application = CandidateApplication::factory()->create([
        'candidate_id' => Candidate::factory()->create(['full_name' => 'Asha Verma', 'email' => 'asha@example.test'])->id,
        'current_stage' => CandidateStage::Selected,
        'recruiter_id' => $this->recruiter->employee_id,
    ]);
    // Somebody who has worked before: their salary goes for approval with proof of what they earn now.
    CandidateDocument::factory()->payProof($this->application->candidate)->create();
    $this->offers = app(OfferService::class);
    $this->decisions = app(SalaryApprovalService::class);
});

function proposedSalary(int $ctc = 612345): SalaryApproval
{
    return test()->offers->propose([
        'offer_code' => 'OFR-1',
        'candidate_application_id' => test()->application->id,
        'designation_id' => test()->application->requisition->designation_id,
        'offer_date' => now()->toDateString(),
        'offer_expiry' => now()->addMonth()->toDateString(),
        'expected_joining_date' => now()->addWeeks(3)->toDateString(),
        'offered_ctc' => $ctc,
    ], test()->recruiter)->latestSalaryApproval();
}

function throughBothLevels(SalaryApproval $approval): SalaryApproval
{
    test()->decisions->approve($approval->refresh()->currentStep(), test()->manager);
    test()->decisions->approve($approval->refresh()->currentStep(), test()->finance);

    return $approval->refresh();
}

function releasedWithApprovedSalary(): Offer
{
    return test()->offers->sendOut(throughBothLevels(proposedSalary())->offer->refresh(), test()->recruiter->employee)->refresh();
}

/**
 * @return array<string, int>
 */
function waitingWork(User $user): array
{
    return app(RecruitmentActionCenterService::class)->pendingWork($user)->whereIn('key', ['salaries_to_approve', 'offers_to_release'])->pluck('count', 'key')->all();
}

test('each level is told when its turn comes, and the recruiter when it is decided, without an amount', function (): void {
    $approval = proposedSalary();

    expect(array_keys(bellOf($this->manager)))->toBe(['Salary waiting for your approval'])
        ->and(bellOf($this->manager)['Salary waiting for your approval'])->toContain('Asha Verma')->toContain('level 1 of 2, Reporting manager')->not->toContain('612')
        ->and(bellOf($this->finance))->toBe([])
        ->and(waitingWork($this->manager))->toBe(['salaries_to_approve' => 1]);

    $this->decisions->approve($approval->currentStep(), $this->manager, ['offered_ctc' => 587654], 'Within 587654');

    expect(bellOf($this->finance))->toHaveKey('Salary waiting for your approval')
        ->and(bellOf($this->recruiter))->toBe([]);

    $this->decisions->approve($approval->refresh()->currentStep(), $this->finance);

    expect(bellOf($this->recruiter)['Salary approved'])->toContain('with changes by the approvers')->toContain('send the offer to the candidate')->not->toContain('587')
        ->and(waitingWork($this->recruiter))->toBe(['offers_to_release' => 1])
        ->and(waitingWork($this->manager))->toBe(['offers_to_release' => 1]);
    Mail::assertQueued(StaffNoticeMail::class, fn (StaffNoticeMail $mail): bool => $mail->hasTo($this->finance->email));
});

test('the recruiter is told that a salary was sent back, and where to read why', function (): void {
    $this->decisions->sendBack(proposedSalary()->currentStep(), $this->manager, 'Not more than 5 lakh');

    expect(bellOf($this->recruiter)['Salary sent back'])->toContain('read why')->not->toContain('5 lakh')
        ->and(waitingWork($this->manager))->toBe([]);
});

test('the morning summary reminds an approver who has nothing else to do here', function (): void {
    $this->decisions->approve(proposedSalary()->currentStep(), $this->manager);
    $this->travelTo(now()->next('Tuesday')->setTime(4, 0));

    app(DailySummary::class)->send();

    expect(implode(' ', bellOf($this->finance)))->toContain('salaries to approve (1)');
});

test('another salary on a released offer goes through the levels before the revision is released', function (): void {
    $offer = releasedWithApprovedSalary();
    $revision = $this->offers->requestRevision($offer, ['offered_ctc' => 700000], 'Counter offer', $this->recruiter);
    $approval = $revision->salaryApproval;

    expect($revision->status)->toBe(OfferRevisionStatus::AwaitingApproval)
        ->and($approval->current()->ctc)->toEqual(700000)
        ->and(fn () => $this->offers->releaseRevision($revision, $this->manager))->toThrow(DomainException::class, 'approved first')
        ->and(fn () => $this->offers->requestRevision($offer, ['offered_ctc' => 800000], 'More', $this->recruiter))->toThrow(DomainException::class, 'already waiting');

    $this->decisions->approve($approval->currentStep(), $this->manager, ['offered_ctc' => 650000], 'Meet in the middle');
    $this->decisions->approve($approval->refresh()->currentStep(), $this->finance);

    expect($revision->refresh())->status->toBe(OfferRevisionStatus::Pending)->offered_ctc->toEqual('650000.00')
        ->and((float) $offer->refresh()->offered_ctc)->toEqual(612345);

    $this->offers->releaseRevision($revision, $this->recruiter);

    expect((float) $offer->refresh()->offered_ctc)->toEqual(650000)
        ->and($offer->breakup()->ctc)->toEqual(650000);
});

test('a revision of the date only needs no approval', function (): void {
    $revision = $this->offers->requestRevision(releasedWithApprovedSalary(), ['offer_expiry' => now()->addMonths(2)->toDateString()], 'More time', $this->recruiter);

    expect($revision->status)->toBe(OfferRevisionStatus::Pending)
        ->and($revision->salaryApproval)->toBeNull()
        ->and($this->offers->releaseRevision($revision, $this->recruiter)->status)->toBe(OfferRevisionStatus::Released);
});

test('a revised salary that is sent back, cancelled or overtaken by the answer ends there', function (): void {
    $offer = releasedWithApprovedSalary();
    $request = fn (): SalaryApproval => $this->offers->requestRevision($offer->refresh(), ['offered_ctc' => 700000], 'Counter offer', $this->recruiter)->salaryApproval;

    $sentBack = $request();
    $this->decisions->sendBack($sentBack->currentStep(), $this->manager, 'No');
    expect($sentBack->revision->refresh()->status)->toBe(OfferRevisionStatus::Cancelled);

    $cancelled = $request();
    $this->offers->cancelRevision($cancelled->revision, $this->recruiter, 'Not needed');
    expect($cancelled->refresh()->status)->toBe(SalaryApprovalStatus::Closed);

    $overtaken = $request();
    $this->offers->moveTo($offer->refresh(), OfferStatus::Accepted);
    expect($overtaken->refresh()->status)->toBe(SalaryApprovalStatus::Closed)
        ->and($overtaken->revision->refresh()->status)->toBe(OfferRevisionStatus::Cancelled)
        ->and((float) $offer->refresh()->offered_ctc)->toEqual(612345);
});

test('levels and requests belong to one client', function (): void {
    $approval = proposedSalary();

    TenantContext::current()->run(Tenant::factory()->create(), function () use ($approval): void {
        expect(SalaryApprovalLevel::query()->count())->toBe(0)
            ->and(app(SalaryApprovalLevels::class)->areSet())->toBeFalse()
            ->and(SalaryApproval::query()->find($approval->id))->toBeNull();
    });

    expect(app(SalaryApprovals::class)->areNeeded())->toBeTrue();
});
