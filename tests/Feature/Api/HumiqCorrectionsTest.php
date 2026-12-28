<?php

use App\Enums\CandidateStage;
use App\Enums\HumiqHandoverStatus;
use App\Enums\IntegrationOutboxStatus;
use App\Enums\JoiningStatus;
use App\Enums\JoiningStep;
use App\Events\HandoverDocumentUploaded;
use App\Filament\Resources\CandidateApplications\Pages\ViewCandidateApplication;
use App\Filament\Resources\CandidateJoinings\Pages\ListCandidateJoinings;
use App\Filament\Resources\CandidateJoinings\Pages\ViewCandidateJoining;
use App\Filament\Resources\Candidates\Pages\ViewCandidate;
use App\Models\AuditLog;
use App\Models\CandidateInformationSheet;
use App\Models\CandidateJoining;
use App\Models\CandidateOnboardingDetail;
use App\Models\HumiqHandover;
use App\Models\User;
use App\Services\Integrations\Humiq\HumiqCorrections;
use App\Services\Integrations\Humiq\HumiqHandovers;
use App\Services\JoiningSteps;
use App\Services\NextBestAction\NextBestActionService;
use App\Services\RecruitmentActionCenterService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Api\HumiqWorld;

use function Pest\Laravel\actingAs;

/*
 * From "HumIQ needs a correction" to the hand-over that carries it: RMS shows what HumIQ still waits for until it was
 * sent, and a recruiter, who may not send it, can ask the person who may.
 */
beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-12-14T09:00:00Z'));
    $this->humiq = HumiqWorld::build($this->tenant);
    HumiqWorld::fakeHumiq(HumiqWorld::accepted());
    $this->correction = HumiqWorld::fixture('document.correction_requested')['data']['correction'];
});

function sendBackIdProof(object $humiq): HumiqHandover
{
    $handover = HumiqWorld::handOverAsFixture($humiq->admin);
    HumiqWorld::postFixture($humiq->connection, 'document.correction_requested')->assertStatus(202);

    return $handover->fresh();
}

test('the joining and the candidate show what HumIQ waits for until the new copy was sent', function (): void {
    $handover = sendBackIdProof($this->humiq);
    actingAs($this->humiq->admin);
    $joiningPage = fn () => Livewire::test(ViewCandidateJoining::class, ['record' => $handover->candidate_joining_id]);

    $joiningPage()->assertSee($this->correction)->assertSee('Upload a new copy.');

    HumiqWorld::uploadIdProof($handover, "%PDF-1.4 clear scan\n");
    $joiningPage()->assertSee($this->correction)->assertSee('The new copy is in RMS and goes to HumIQ when the hand-over is sent again.');

    app(HumiqHandovers::class)->handOver($handover->joining->fresh(), $this->humiq->admin);
    $joiningPage()->assertDontSee($this->correction);
    Livewire::test(ViewCandidate::class, ['record' => $handover->candidate_id])->assertSee('Documents HumIQ asked to replace')->assertDontSee($this->correction);
});

test('a new copy HumIQ sends back too is asked for again', function (): void {
    $handover = sendBackIdProof($this->humiq);
    HumiqWorld::uploadIdProof($handover, "%PDF-1.4 second scan\n");
    app(HumiqHandovers::class)->handOver($handover->joining->fresh(), $this->humiq->admin);

    HumiqWorld::postFixture($this->humiq->connection, 'document.correction_requested', [
        'id' => 'dlv_second', 'data.document.id' => 'DOC-UNKNOWN-TO-RMS', 'data.document.sha256' => hash('sha256', "%PDF-1.4 second scan\n"), 'data.correction' => 'Still cut off.',
    ]);
    // Named by its SHA-256, as HumIQ does for a file sent before documents had ids.
    HumiqWorld::postFixture($this->humiq->connection, 'document.correction_requested', [
        'id' => 'dlv_third', 'data.document' => ['sha256' => hash('sha256', "%PDF-1.4 second scan\n")], 'data.correction' => 'Still cut off.',
    ])->assertStatus(202);

    $open = app(HumiqCorrections::class)->open((int) $handover->candidate_application_id);

    expect($open)->toHaveCount(1)
        ->and($open->sole()->isReplaced)->toBeFalse()
        ->and($open->sole()->line())->toContain('Still cut off.');
});

test('with two copies to replace, one new file leaves the other open', function (): void {
    $joining = HumiqWorld::readyForHandover();
    $handover = new HumiqHandover(['candidate_id' => $joining->candidateApplication->candidate_id, 'candidate_joining_id' => $joining->id]);
    HumiqWorld::uploadIdProof($handover, "%PDF-1.4 back side\n");
    app(HumiqHandovers::class)->handOver($joining, $this->humiq->admin);

    foreach (["%PDF-1.4 fixture ID proof\n", "%PDF-1.4 back side\n"] as $number => $content) {
        HumiqWorld::postFixture($this->humiq->connection, 'document.correction_requested', ['id' => "dlv_{$number}", 'data.document' => ['sha256' => hash('sha256', $content)]])->assertStatus(202);
    }

    HumiqWorld::uploadIdProof($handover, "%PDF-1.4 new front\n");

    expect(app(HumiqCorrections::class)->open((int) $joining->candidate_application_id)->map->isReplaced->all())->toBe([true, false]);
});

test('a photo HumIQ sends back is replaced by the one the candidate sends again on the information form', function (): void {
    Event::fake([HandoverDocumentUploaded::class]);
    $joining = HumiqWorld::readyForHandover();
    $candidateId = (int) $joining->candidateApplication->candidate_id;
    Storage::disk('local')->put('information-sheets/blurred.jpg', 'blurred photo');
    $sheet = CandidateInformationSheet::factory()->received()->create(['candidate_id' => $candidateId, 'photo_path' => 'information-sheets/blurred.jpg']);
    app(HumiqHandovers::class)->handOver($joining, $this->humiq->admin);
    HumiqWorld::postFixture($this->humiq->connection, 'document.correction_requested', [
        'id' => 'dlv_photo', 'data.document' => ['sha256' => hash('sha256', 'blurred photo')], 'data.correction' => 'The face is not clear.',
    ])->assertStatus(202);
    $open = fn () => app(HumiqCorrections::class)->open((int) $joining->candidate_application_id);

    expect($open()->sole()->isReplaced)->toBeFalse()
        ->and($open()->sole()->line())->toBe('Photo (photo.jpg): The face is not clear. Upload a new copy.');

    Storage::disk('local')->put('information-sheets/clear.jpg', 'clear photo');
    $sheet->update(['photo_path' => 'information-sheets/clear.jpg']);

    expect($open()->sole()->isReplaced)->toBeTrue();
    Event::assertDispatched(HandoverDocumentUploaded::class, fn (HandoverDocumentUploaded $event): bool => $event->candidateId === $candidateId);
});

test('nothing is asked for any more once the hand-over is closed', function (): void {
    $handover = sendBackIdProof($this->humiq);

    $handover->forceFill(['status' => HumiqHandoverStatus::Joined])->save();

    expect(app(HumiqCorrections::class)->open((int) $handover->candidate_application_id))->toBeEmpty()
        ->and(app(HumiqCorrections::class)->applicationsSentBack())->toBeEmpty();
});

test('a recruiter asks the person who may to send the corrected hand-over', function (): void {
    $handover = HumiqWorld::handOverAsFixture($this->humiq->admin);
    $recruiter = HumiqWorld::recruiterOf($handover->candidateApplication, staffMember('manager'));
    actingAs($recruiter);
    Livewire::test(ViewCandidateJoining::class, ['record' => $handover->candidate_joining_id])->assertActionHidden('askForHandOver');

    HumiqWorld::postFixture($this->humiq->connection, 'handover.on_hold')->assertStatus(202);

    Livewire::test(ViewCandidateJoining::class, ['record' => $handover->candidate_joining_id])
        ->assertActionHidden('handOverToHumiq')
        ->assertActionHasLabel('askForHandOver', 'Ask to send to HumIQ again')
        ->callAction('askForHandOver')
        ->assertNotified("Asked {$this->humiq->admin->name}");

    expect(bellOf($this->humiq->admin)['Hand-over to send to HumIQ again'])->toBe("{$recruiter->name} corrected what HumIQ sent back for Asha Verma and asks you to send the hand-over again.")
        ->and(AuditLog::query()->where('action', 'humiq_handover_asked_for')->sole()->user_id)->toBe($recruiter->id);
});

test('the recruiter cannot ask while the new copy is missing, and is told which one', function (): void {
    $handover = HumiqWorld::handOverAsFixture($this->humiq->admin);
    $recruiter = HumiqWorld::recruiterOf($handover->candidateApplication, staffMember('manager'));
    HumiqWorld::postFixture($this->humiq->connection, 'document.correction_requested')->assertStatus(202);

    expect(fn () => app(HumiqCorrections::class)->askToHandOver($handover->joining, $recruiter))->toThrow(DomainException::class, 'ID Proof');
    expect(bellOf($this->humiq->admin))->toBe([]);
});

test('a first hand-over is asked of the recruiter\'s nearest manager who may', function (): void {
    $joining = HumiqWorld::readyForHandover();
    $recruiter = HumiqWorld::recruiterOf($joining->candidateApplication, staffMember('manager'));
    actingAs($recruiter);

    Livewire::test(ViewCandidateJoining::class, ['record' => $joining->id])
        ->assertActionHasLabel('askForHandOver', 'Ask to hand over to HumIQ')
        ->callAction('askForHandOver');

    expect(bellOf($recruiter->employee->reportsTo->user))->toBe(['Ready to hand over to HumIQ' => "{$recruiter->name} asks you to hand Asha Verma over to HumIQ. Joining date: 04 Jan 2027."])
        ->and(bellOf($this->humiq->admin))->toBe([]);
});

test('nobody asks for a hand-over they may send, of somebody else\'s candidate, or of a person who has not joined', function (): void {
    $joining = HumiqWorld::readyForHandover();
    $recruiter = HumiqWorld::recruiterOf($joining->candidateApplication, staffMember('manager'));
    $corrections = app(HumiqCorrections::class);

    expect($corrections->mayAsk($this->humiq->admin, $joining))->toBeFalse()
        ->and($corrections->mayAsk(staffMember('recruiter'), $joining))->toBeFalse()
        ->and($corrections->mayAsk($recruiter, $joining))->toBeTrue()
        ->and($corrections->mayAsk($recruiter, $joining->forceFill(['status' => JoiningStatus::Confirmed])))->toBeFalse();
});

test('hand-overs HumIQ sent back wait in the pending work and can be listed', function (): void {
    $handover = sendBackIdProof($this->humiq);
    $recruiter = HumiqWorld::recruiterOf($handover->candidateApplication, staffMember('manager'));
    $other = CandidateJoining::factory()->create();
    actingAs($this->humiq->admin);
    $waiting = fn (User $user): ?int => app(RecruitmentActionCenterService::class)->pendingWork($user)->firstWhere('key', 'humiq_sent_back')['count'] ?? null;

    expect($waiting($recruiter))->toBe(1)
        ->and($waiting(staffMember('recruiter')))->toBeNull();
    Livewire::test(ListCandidateJoinings::class)
        ->filterTable('humiq_sent_back')
        ->assertCanSeeTableRecords([$handover->joining])
        ->assertCanNotSeeTableRecords([$other]);

    HumiqWorld::uploadIdProof($handover, "%PDF-1.4 clear scan\n");
    app(HumiqHandovers::class)->handOver($handover->joining->fresh(), $this->humiq->admin);

    expect($waiting($recruiter))->toBeNull();
});

test('after the hand-over RMS has nothing left to do, until HumIQ needs it once more', function (Closure $change): void {
    $handover = HumiqWorld::handOverAsFixture($this->humiq->admin);
    lifecycleFixture(fn () => $handover->candidateApplication->forceFill(['current_stage' => CandidateStage::Joined])->save());
    actingAs($this->humiq->admin);
    $steps = app(JoiningSteps::class);
    $page = fn () => Livewire::test(ViewCandidateJoining::class, ['record' => $handover->candidate_joining_id]);
    $stage = fn () => Livewire::test(ViewCandidateApplication::class, ['record' => $handover->candidate_application_id]);

    $page()->assertActionHidden('handOverToHumiq')->assertActionHidden('markDocumentsCompleted')->assertActionHidden('convertToEmployee');
    $stage()->assertActionHidden('advanceStage');
    expect($steps->nextFor($handover->joining->fresh()))->toBeNull()
        ->and(collect($steps->journey($handover->joining->fresh()))->last())->toBe(['step' => JoiningStep::HandOver, 'state' => 'done']);

    $advice = fn () => app(NextBestActionService::class)->forApplication($handover->candidateApplication->fresh())->pluck('source');
    expect($advice())->toContain('with_humiq');

    $this->travel(5)->minutes();
    $change($handover, $this->humiq);

    $page()->assertActionVisible('handOverToHumiq')->assertActionHasLabel('handOverToHumiq', 'Send hand-over to HumIQ again')
        ->assertActionHidden('markDocumentsCompleted')->assertActionHidden('convertToEmployee');
    expect($steps->nextFor($handover->joining->fresh()))->toBe(JoiningStep::HandOver)->and($advice())->toContain('humiq_send_again');
})->with([
    'HumIQ put it on hold for RMS' => [fn (HumiqHandover $handover, HumiqWorld $humiq) => HumiqWorld::postFixture($humiq->connection, 'handover.on_hold')->assertStatus(202)],
    'HumIQ asks for a file' => [fn (HumiqHandover $handover, HumiqWorld $humiq) => HumiqWorld::postFixture($humiq->connection, 'document.correction_requested')->assertStatus(202)],
    'the send failed' => [fn (HumiqHandover $handover) => $handover->outboxEvent->forceFill(['status' => IntegrationOutboxStatus::Failed])->save()],
    'the details were verified again' => [fn () => CandidateOnboardingDetail::query()->sole()->update(['details_verified_at' => now()])],
    'a new document was verified' => [fn (HumiqHandover $handover) => HumiqWorld::uploadIdProof($handover, 'newer copy')->update(['verified_at' => now()])],
]);

test('once HumIQ says the person joined, nothing brings the hand-over back', function (): void {
    $handover = HumiqWorld::handOverAsFixture($this->humiq->admin);
    $handover->forceFill(['status' => HumiqHandoverStatus::Joined, 'action_by' => 'sender'])->save();

    expect(app(HumiqCorrections::class)->needsSendingAgain($handover->joining->fresh()))->toBeFalse()
        ->and(app(JoiningSteps::class)->nextFor($handover->joining->fresh()))->toBeNull();
});
