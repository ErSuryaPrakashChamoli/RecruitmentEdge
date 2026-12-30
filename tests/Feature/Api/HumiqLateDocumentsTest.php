<?php

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\HumiqEventType;
use App\Enums\HumiqHandoverStatus;
use App\Enums\IntegrationOutboxStatus;
use App\Filament\Resources\CandidateJoinings\Pages\ViewCandidateJoining;
use App\Models\CandidateDocument;
use App\Models\CandidateJoining;
use App\Models\HumiqHandover;
use App\Models\IntegrationDocumentTransfer;
use App\Models\IntegrationOutboxEvent;
use App\Services\Integrations\Humiq\HumiqCorrections;
use App\Services\Integrations\Humiq\HumiqHandovers;
use App\Services\Integrations\Humiq\HumiqLateDocuments;
use App\Services\Integrations\Humiq\HumiqReconciliation;
use App\Services\JoiningVerificationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Api\HumiqWorld;

use function Pest\Laravel\actingAs;

/*
 * Owner, 2026-12-30: experience letters verified in RMS were not to be seen by HumIQ's HR. Whatever HumIQ has not got is
 * named, told to whoever may hand over, and can be sent, also once HumIQ marked the person as joined.
 */
beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-12-14T09:00:00Z'));
    $this->humiq = HumiqWorld::build($this->tenant);
    HumiqWorld::fakeHumiq(HumiqWorld::accepted());
    $this->joining = HumiqWorld::readyForHandover();
});

function handedOver(HumiqHandoverStatus $status = HumiqHandoverStatus::Upcoming): HumiqHandover
{
    $handover = app(HumiqHandovers::class)->handOver(test()->joining, test()->humiq->admin);
    $handover->forceFill(['status' => $status])->save();
    $handover->outboxEvent->forceFill(['status' => IntegrationOutboxStatus::Delivered])->save();
    $handover->outboxEvent->documentTransfers()->update(['fetch_count' => 1]);
    test()->travel(1)->minutes();

    return $handover->fresh();
}

function letterFor(CandidateJoining $joining, DocumentType $type = DocumentType::ExperienceLetter, string $content = '%PDF-1.4 letter', DocumentStatus $status = DocumentStatus::Verified): CandidateDocument
{
    $path = "humiq-fixture/{$type->value}-late.pdf";
    Storage::disk('local')->put($path, $content);

    return CandidateDocument::factory()->create([
        'candidate_id' => $joining->candidateApplication->candidate_id, 'candidate_joining_id' => $joining->id,
        'document_type' => $type, 'file_path' => $path, 'status' => $status,
    ]);
}

/**
 * @return list<string>
 */
function owedToHumiq(HumiqHandover $handover): array
{
    return HumiqLateDocuments::names(app(HumiqLateDocuments::class)->owed($handover->fresh()))->all();
}

test('a letter verified after HumIQ marked the person as joined is told to whoever hands over, and sent alone', function (): void {
    $handover = handedOver(HumiqHandoverStatus::Joined);
    $recruiter = HumiqWorld::recruiterOf($this->joining->candidateApplication, staffMember('manager'));
    $letter = letterFor($this->joining, status: DocumentStatus::Submitted);
    expect(owedToHumiq($handover))->toBe([]);

    app(JoiningVerificationService::class)->verifyDocument($letter, $recruiter);

    expect($this->humiq->admin->notifications()->get()->pluck('data.title')->all())->toContain('[Joining] HumIQ has not got every document');
    actingAs($this->humiq->admin);
    Livewire::test(ViewCandidateJoining::class, ['record' => $this->joining->id])
        ->assertSee('HumIQ has not received: Experience Letter.')
        ->callAction('sendLateDocumentsToHumiq')->assertNotified('Sent to HumIQ')
        ->assertActionHidden('sendLateDocumentsToHumiq');

    $event = IntegrationOutboxEvent::query()->latest('id')->firstOrFail();
    expect($event->event_type)->toBe(HumiqEventType::CandidateHandedOver)
        ->and($event->documentTransfers()->sole())->source_id->toBe($letter->id)->document_type->toBe('experience_letter')
        ->and($handover->fresh()->only(['reference', 'times_sent', 'outbox_event_id', 'status']))->toBe($handover->only(['reference', 'times_sent', 'outbox_event_id', 'status']));

    // HumIQ never fetched it: once the link is over it is owed again.
    $this->travel(25)->hours();
    expect(owedToHumiq($handover))->toBe(['Experience Letter']);
});

test('while the hand-over is open the letter goes with it again', function (): void {
    $handover = handedOver();
    actingAs($this->humiq->admin);
    expect(app(HumiqCorrections::class)->needsSendingAgain($this->joining->fresh()))->toBeFalse();

    letterFor($this->joining);

    expect(app(HumiqCorrections::class)->needsSendingAgain($this->joining->fresh()))->toBeTrue();
    Livewire::test(ViewCandidateJoining::class, ['record' => $this->joining->id])
        ->assertActionHidden('sendLateDocumentsToHumiq')->assertActionVisible('handOverToHumiq');
    app(HumiqHandovers::class)->handOver($this->joining->fresh(), $this->humiq->admin);
    expect(owedToHumiq($handover))->toBe([]);
});

test('one scan verified as two kinds of document is owed until both have arrived', function (): void {
    letterFor($this->joining);
    $relieving = letterFor($this->joining, DocumentType::RelievingLetter);
    $handover = handedOver();
    // A HumIQ from before 2026-12-30 took the scan once.
    IntegrationDocumentTransfer::query()->where('source_id', $relieving->id)->where('document_type', 'relieving_letter')->update(['fetch_count' => 0]);
    $this->travel(25)->hours();

    expect(owedToHumiq($handover))->toBe(['Relieving Letter']);
});

test('a file that changed after it was sent is owed, one only saved again is not', function (): void {
    $letter = letterFor($this->joining);
    $handover = handedOver();

    $letter->update(['remarks' => 'Seen']);
    expect(owedToHumiq($handover))->toBe([]);

    Storage::disk('local')->put('humiq-fixture/new-copy.pdf', '%PDF-1.4 all pages');
    $letter->update(['file_path' => 'humiq-fixture/new-copy.pdf']);
    expect(owedToHumiq($handover))->toBe(['Experience Letter']);
});

test('nothing is owed for papers that stay in RMS, nor for a person who does not join', function (): void {
    $handover = handedOver(HumiqHandoverStatus::Joined);
    letterFor($this->joining, DocumentType::SalarySlip);
    letterFor($this->joining, DocumentType::Other);
    expect(owedToHumiq($handover))->toBe([]);

    letterFor($this->joining);
    $handover->forceFill(['status' => HumiqHandoverStatus::NotJoined])->save();
    expect(owedToHumiq($handover))->toBe([]);
});

test('RMS hears from HumIQ which file did not arrive, and why', function (HumiqHandoverStatus $status, string $humiqStatus): void {
    letterFor($this->joining);
    $handover = handedOver($status);
    $sent = $handover->outboxEvent->documentTransfers()->where('document_type', 'experience_letter')->sole();
    $answer = ['id' => $sent->document_id, 'type' => 'experience_letter', 'sha256' => $sent->sha256, 'transfer' => 'failed', 'problem' => 'The file is too large.'];
    HumiqWorld::fakeHandoverStatus(function () use (&$answer, $humiqStatus, $handover) {
        return Http::response(['data' => HumiqWorld::handoverStatus(['status' => $humiqStatus, 'handover_reference' => $handover->reference, 'documents' => [$answer]])]);
    });

    app(HumiqReconciliation::class)->reconcile($handover->id);

    expect($sent->fresh())->humiq_transfer->toBe('failed')->humiq_problem->toBe('The file is too large.')
        ->and(owedToHumiq($handover))->toBe(['Experience Letter'])
        ->and($this->humiq->admin->notifications()->get()->pluck('data.title')->all())->toContain('[Joining] HumIQ has not got every document');

    $answer = ['transfer' => 'stored', 'humiq_status' => 'pending', 'problem' => null] + $answer;
    app(HumiqReconciliation::class)->reconcile($handover->id);

    expect($sent->fresh())->humiq_transfer->toBe('stored')->humiq_problem->toBeNull()
        ->and(owedToHumiq($handover))->toBe([]);
})->with([
    'still to join' => [HumiqHandoverStatus::Upcoming, 'upcoming'],
    'joined' => [HumiqHandoverStatus::Joined, 'joined'],
]);

test('the command sends what earlier hand-overs lack, once', function (): void {
    handedOver(HumiqHandoverStatus::Joined);
    letterFor($this->joining);
    $events = IntegrationOutboxEvent::query()->count();

    $this->artisan('humiq:send-missing-documents --dry-run')->expectsOutputToContain('Experience Letter')->expectsOutputToContain('1 person(s) with documents still to send.')->assertSuccessful();
    expect(IntegrationOutboxEvent::query()->count())->toBe($events);

    $this->artisan('humiq:send-missing-documents')->expectsOutputToContain('Sent the missing documents of 1 person(s)')->assertSuccessful();
    $this->artisan('humiq:send-missing-documents')->expectsOutputToContain('Sent the missing documents of 0 person(s)')->assertSuccessful();
});

test('only whoever may hand over can send them', function (): void {
    handedOver(HumiqHandoverStatus::Joined);
    letterFor($this->joining);
    $recruiter = HumiqWorld::recruiterOf($this->joining->candidateApplication, staffMember('manager'));

    expect(app(HumiqLateDocuments::class)->maySend($recruiter, $this->joining->fresh()))->toBeFalse()
        ->and(app(HumiqLateDocuments::class)->maySend($this->humiq->admin, $this->joining->fresh()))->toBeTrue();
});

test('the hand-over names what is sent, what is filed under no kind, and a document whose file is lost', function (): void {
    letterFor($this->joining, DocumentType::Other);
    actingAs($this->humiq->admin);

    Livewire::test(ViewCandidateJoining::class, ['record' => $this->joining->id])
        ->mountAction('handOverToHumiq')
        ->assertMountedActionModalSee(['Documents sent: ID Proof', 'One file is filed as Resume or Other', 'no longer in the storage: Address Proof, Education Certificate, Experience Letter']);
});
