<?php

use App\Enums\DocumentStatus;
use App\Enums\EmployeeStatus;
use App\Enums\JoiningStatus;
use App\Filament\Resources\CandidateJoinings\CandidateJoiningResource;
use App\Mail\StaffNoticeMail;
use App\Services\Integrations\Humiq\HumiqHandovers;
use App\Services\JoiningVerificationService;
use App\Services\Lifecycle\LifecycleGuard;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Api\HumiqWorld;

use function Pest\Laravel\actingAs;

/*
 * The recruiter corrects what HumIQ sends back, and whoever may hand over sends it again: each is told their own part
 * when it is their turn, and nobody while HumIQ's own team has to act.
 */
beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-12-14T09:00:00Z'));
    $this->humiq = HumiqWorld::build($this->tenant);
    HumiqWorld::fakeHumiq(HumiqWorld::accepted());
});

test('a hand-over HumIQ sends back is brought to the recruiter and the approver with the reason', function (string $event, string $title, string $reason): void {
    $handover = HumiqWorld::handOverAsFixture($this->humiq->admin);
    $recruiter = HumiqWorld::recruiterOf($handover->candidateApplication);
    Mail::fake();

    HumiqWorld::postFixture($this->humiq->connection, $event)->assertStatus(202);

    expect(bellOf($recruiter))->toHaveKey($title)
        ->and(bellOf($recruiter)[$title])->toContain('HumIQ did not take over Asha Verma yet. Reason: ')->toContain($reason)
        ->toEndWith("Correct it, then press \"Ask to send to HumIQ again\" on the joining: {$this->humiq->admin->name} is told to send it.")
        ->and(bellOf($this->humiq->admin)[$title] ?? null)->toContain($reason)->toEndWith('Once it is corrected, send the hand-over again.')
        ->and(Mail::queued(StaffNoticeMail::class)->map->title->unique()->all())->toBe([$title]);
})->with([
    'on hold' => ['handover.on_hold', 'Hand-over waiting for you', fn (): string => HumiqWorld::fixture('handover.on_hold')['data']['reasons'][0]['message']],
    'refused' => ['handover.rejected', 'Hand-over refused by HumIQ', fn (): string => HumiqWorld::fixture('handover.rejected')['data']['message']],
]);

test('nobody is told of a hand-over that HumIQ\'s own HR has to settle', function (): void {
    $handover = HumiqWorld::handOverAsFixture($this->humiq->admin);
    $recruiter = HumiqWorld::recruiterOf($handover->candidateApplication);

    HumiqWorld::postFixture($this->humiq->connection, 'handover.on_hold', ['data.reasons' => [['code' => 'possible_duplicate', 'action_by' => 'humiq', 'message' => 'HR is checking.']]])->assertStatus(202);

    expect(bellOf($recruiter))->toBe([])
        ->and(bellOf($this->humiq->admin))->toBe([]);
});

test('a document HumIQ wants again is asked of the recruiter: which one, what is wrong and who sends it', function (): void {
    $handover = HumiqWorld::handOverAsFixture($this->humiq->admin);
    $recruiter = HumiqWorld::recruiterOf($handover->candidateApplication);

    HumiqWorld::postFixture($this->humiq->connection, 'document.correction_requested')->assertStatus(202);

    expect(bellOf($recruiter)['HumIQ asks for a new copy of a document'])
        ->toStartWith('ID Proof of Asha Verma: ')
        ->toContain(HumiqWorld::fixture('document.correction_requested')['data']['correction'])
        ->toEndWith("{$this->humiq->admin->name} is then told to send it to HumIQ.")
        ->and(bellOf($this->humiq->admin))->toBe([]);
});

test('once the new copy is in RMS, whoever handed the person over is told to send it', function (): void {
    $handover = HumiqWorld::handOverAsFixture($this->humiq->admin);
    $recruiter = HumiqWorld::recruiterOf($handover->candidateApplication);
    HumiqWorld::postFixture($this->humiq->connection, 'document.correction_requested')->assertStatus(202);
    Mail::fake();
    actingAs($recruiter);

    HumiqWorld::uploadIdProof($handover, "%PDF-1.4 clear scan\n");

    expect(bellOf($this->humiq->admin))->toBe(['New copies are ready for HumIQ' => 'Asha Verma: the new copy HumIQ asked for is in RMS (ID Proof). Send the hand-over again, so that HumIQ receives it.'])
        ->and(bellLinkOf($this->humiq->admin, 'New copies are ready for HumIQ'))->toBe(CandidateJoiningResource::getUrl('view', ['record' => $handover->candidate_joining_id]))
        ->and(bellOf($recruiter))->not->toHaveKey('New copies are ready for HumIQ')
        ->and(Mail::queued(StaffNoticeMail::class)->sole()->hasTo($this->humiq->admin->email))->toBeTrue();
});

test('a new copy is announced once the recruiter has verified it, as the hand-over waits for that', function (): void {
    $handover = HumiqWorld::handOverAsFixture($this->humiq->admin);
    $recruiter = HumiqWorld::recruiterOf($handover->candidateApplication);
    HumiqWorld::postFixture($this->humiq->connection, 'document.correction_requested')->assertStatus(202);
    actingAs($recruiter);

    $document = HumiqWorld::uploadIdProof($handover, "%PDF-1.4 clear scan\n", DocumentStatus::Submitted);
    expect(bellOf($this->humiq->admin))->toBe([]);

    app(JoiningVerificationService::class)->verifyDocument($document, $recruiter);
    expect(bellOf($this->humiq->admin))->toHaveKey('New copies are ready for HumIQ');
});

test('nobody is told to send it while HumIQ would receive nothing new', function (string $content, DocumentStatus $status): void {
    $handover = HumiqWorld::handOverAsFixture($this->humiq->admin);
    actingAs(HumiqWorld::recruiterOf($handover->candidateApplication));
    HumiqWorld::postFixture($this->humiq->connection, 'document.correction_requested')->assertStatus(202);

    HumiqWorld::uploadIdProof($handover, $content, $status);

    expect(bellOf($this->humiq->admin))->toBe([]);
})->with([
    'the same file again' => ["%PDF-1.4 fixture ID proof\n", DocumentStatus::Submitted],
    'a copy RMS rejected itself' => ["%PDF-1.4 another bad scan\n", DocumentStatus::Rejected],
]);

test('whoever may hand over and uploads the new copy themselves is not told about it, nor is anybody else', function (): void {
    $handover = HumiqWorld::handOverAsFixture($this->humiq->admin);
    HumiqWorld::recruiterOf($handover->candidateApplication);
    HumiqWorld::postFixture($this->humiq->connection, 'document.correction_requested')->assertStatus(202);
    actingAs($this->humiq->admin);

    HumiqWorld::uploadIdProof($handover, "%PDF-1.4 clear scan\n");

    expect(bellOf($this->humiq->admin))->toBe([]);
});

test('when the one who handed over has left, the recruiter\'s nearest manager who may is told', function (): void {
    $handover = HumiqWorld::handOverAsFixture($this->humiq->admin);
    $manager = staffMember('manager');
    $recruiter = HumiqWorld::recruiterOf($handover->candidateApplication, $manager);
    LifecycleGuard::allow(fn () => $this->humiq->admin->employee->update(['status' => EmployeeStatus::Separated]));
    HumiqWorld::postFixture($this->humiq->connection, 'document.correction_requested')->assertStatus(202);
    actingAs($recruiter);

    HumiqWorld::uploadIdProof($handover, "%PDF-1.4 clear scan\n");

    expect(bellOf($manager))->toHaveKey('New copies are ready for HumIQ');
});

test('a send HumIQ refuses for good is brought to whoever manages the connection, and to the recruiter of a hand-over', function (): void {
    HumiqWorld::fakeHumiq(HumiqWorld::refused(422, 'invalid_payload'));
    $joining = HumiqWorld::readyForHandover();
    $recruiter = HumiqWorld::recruiterOf($joining->candidateApplication);

    app(HumiqHandovers::class)->handOver($joining, $this->humiq->admin);

    expect(bellOf($this->humiq->admin))->toHaveKeys(['A change did not reach HumIQ', 'Hand-over did not reach HumIQ'])
        ->and(array_keys(bellOf($recruiter)))->toBe(['Hand-over did not reach HumIQ'])
        ->and(bellOf($this->humiq->releaser->user))->toBe([]);
});

test('a joining date HumIQ changed reaches the recruiter with both dates', function (): void {
    $handover = HumiqWorld::handOverAsFixture($this->humiq->admin);
    // Handed over before RMS asked for the joining first: the person is still to join.
    lifecycleFixture(fn () => $handover->joining->forceFill(['status' => JoiningStatus::Confirmed, 'actual_doj' => null])->save());
    $recruiter = HumiqWorld::recruiterOf($handover->candidateApplication);
    HumiqWorld::webhook($this->humiq->connection, 'employee.created', HumiqWorld::employeeCreated($handover->joining->offer), 'dlv_1')->assertStatus(202);

    HumiqWorld::webhook($this->humiq->connection, 'employee.joining_date_changed', ['employee_id' => 'hq_emp_42', 'employee_code' => 'EMP-0042', 'expected_joining_date' => '2027-01-18'], 'dlv_2')->assertStatus(202);

    expect(bellOf($recruiter)['Joining date changed in HumIQ'] ?? null)->toBe('Asha Verma now joins on 18 Jan 2027 instead of 04 Jan 2027.');
});
