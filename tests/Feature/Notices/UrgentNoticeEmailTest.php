<?php

use App\Enums\CandidateStage;
use App\Enums\OfferStatus;
use App\Enums\RequisitionStatus;
use App\Filament\Resources\RecruitmentRequisitions\RecruitmentRequisitionResource;
use App\Mail\StaffNoticeMail;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\Interview;
use App\Models\Offer;
use App\Models\RecruitmentRequisition;
use App\Models\RecruitmentSetting;
use App\Services\InterviewService;
use App\Services\NotificationDispatchService;
use App\Services\OfferService;
use App\Services\RequisitionApprovalService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;

/*
 * Notices that cannot wait until somebody opens the application also go by email; the others stay under the bell.
 */
beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-12-14 09:00:00'));
    $this->seed(RolePermissionSeeder::class);
    Mail::fake();
});

test('a requisition to approve is emailed to who may approve it, and its approval only shows under the bell', function (): void {
    $chro = staffMember('chro');
    $requester = staffMember('manager', $chro);
    $requisition = RecruitmentRequisition::factory()->create(['created_by' => $requester->employee_id, 'status' => RequisitionStatus::Draft]);
    $approvals = app(RequisitionApprovalService::class);

    $approvals->submitForApproval($requisition, $requester->employee);
    $approvals->approve($requisition->fresh(), $chro->employee);

    Mail::assertQueuedCount(1);
    Mail::assertQueued(StaffNoticeMail::class, fn (StaffNoticeMail $mail): bool => $mail->hasTo($chro->email)
        && $mail->title === 'Requisition waiting for your approval'
        && $mail->url === RecruitmentRequisitionResource::getUrl('view', ['record' => $requisition])
        && $mail->queue === 'notifications');
    expect(bellOf($requester))->toHaveKey('Requisition approved');
});

test('an offer to release is emailed without its amount', function (): void {
    $manager = staffMember('manager');
    $recruiter = staffMember('recruiter', $manager);
    $offer = Offer::factory()->create([
        'candidate_application_id' => CandidateApplication::factory()->create(['recruiter_id' => $recruiter->employee_id, 'current_stage' => CandidateStage::Selected])->id,
        'status' => OfferStatus::Draft, 'offered_ctc' => 7654321,
    ]);

    app(OfferService::class)->moveTo($offer, OfferStatus::Initiated, $recruiter->employee);

    $mail = Mail::queued(StaffNoticeMail::class)->sole();
    expect($mail->hasTo($manager->email))->toBeTrue()
        ->and($mail->title)->toBe('Offer waiting for you to release')
        ->and($mail->render())->not->toMatch('/76[,.]?54[,.]?321|7654321/');
});

test('a changed interview is emailed only when it was, or now is, today or tomorrow', function (string $from, ?string $to, int $emails): void {
    $interviewer = staffMember('employee');
    $recruiter = staffMember('recruiter');
    $interview = Interview::factory()->create([
        'candidate_application_id' => CandidateApplication::factory()->create(['recruiter_id' => $recruiter->employee_id])->id,
        'interviewer_id' => $interviewer->employee_id,
        'scheduled_at' => Carbon::parse($from),
    ]);

    $to !== null
        ? app(InterviewService::class)->reschedule($interview, Carbon::parse($to), 'Panel change', $recruiter->employee)
        : app(InterviewService::class)->cancel($interview, 'Panel change', $recruiter->employee);

    expect(Mail::queued(StaffNoticeMail::class, fn (StaffNoticeMail $mail): bool => $mail->hasTo($interviewer->email)))->toHaveCount($emails)
        ->and(bellOf($interviewer))->toHaveCount(1);
})->with([
    'cancelled the day before' => ['2026-12-15 11:00:00', null, 1],
    'cancelled next week' => ['2026-12-22 11:00:00', null, 0],
    'moved from today to next week' => ['2026-12-14 15:00:00', '2026-12-22 11:00:00', 1],
    'moved from next week to tomorrow' => ['2026-12-22 11:00:00', '2026-12-15 11:00:00', 1],
    'moved within next week' => ['2026-12-22 11:00:00', '2026-12-23 11:00:00', 0],
]);

test('the same urgent notice is emailed once', function (): void {
    $manager = staffMember('manager');

    foreach (range(1, 2) as $ignored) {
        app(NotificationDispatchService::class)->alert($manager, 'Offers', 'Offer waiting', 'It waits.', dedupeKey: 'offer-1', alsoByEmail: true);
    }

    Mail::assertQueuedCount(1);
});

test('an organisation that switched the emails off keeps the notices', function (): void {
    RecruitmentSetting::put('notification_email_urgent', '0', 'bool', 'notifications');
    $manager = staffMember('manager');

    app(NotificationDispatchService::class)->alert($manager, 'Offers', 'Offer waiting', 'It waits.', alsoByEmail: true);

    Mail::assertNothingQueued();
    expect(bellOf($manager))->toBe(['Offer waiting' => 'It waits.']);
});

test('a mail server that fails does not undo the work or the notice', function (): void {
    Exceptions::fake();
    $manager = staffMember('manager');
    Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('Connection refused'));

    app(NotificationDispatchService::class)->alert($manager, 'Offers', 'Offer waiting', 'It waits.', alsoByEmail: true);

    Exceptions::assertReported(RuntimeException::class);
    expect(bellOf($manager))->toHaveKey('Offer waiting');
});

test('what a candidate typed as their name cannot become a link in the email', function (): void {
    $candidate = Candidate::factory()->make(['full_name' => 'Asha [Open](https://evil.example) <b>Verma</b>']);

    $html = (new StaffNoticeMail('Offer waiting', "The offer for {$candidate->full_name} is ready.", 'https://rms.example/offers/1', 'Acme'))->render();

    expect($html)->toContain('https://rms.example/offers/1')
        ->not->toContain('href="https://evil.example"')
        ->not->toContain('<b>Verma</b>');
});
