<?php

use App\Enums\ApplicationStatus;
use App\Enums\CandidateStage;
use App\Enums\OfferStatus;
use App\Enums\RejectionCategory;
use App\Enums\RequisitionStatus;
use App\Filament\Resources\Offers\OfferResource;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\Designation;
use App\Models\Offer;
use App\Models\RecruitmentRejectionReason;
use App\Models\RecruitmentRequisition;
use App\Services\Metrics\MetricPeriod;
use App\Services\OfferLetterIssuanceService;
use App\Services\OfferResponseService;
use App\Services\OfferService;
use App\Services\StageTransitionService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Mail;

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    Mail::fake();
    $this->offers = app(OfferService::class);
    $this->chro = staffMember('chro');
    $this->manager = staffMember('manager', $this->chro);
    $this->recruiter = staffMember('recruiter', $this->manager);
    $this->requisition = RecruitmentRequisition::factory()->create([
        'code' => 'REQ-1',
        'designation_id' => Designation::factory()->create(['name' => 'Sales Executive'])->id,
        'openings' => 5,
        'status' => RequisitionStatus::Open,
        'manager_id' => $this->manager->employee_id,
    ]);
});

/**
 * An offer of Asha Verma's, whose recruiter reports to the manager.
 */
function noticeOffer(OfferStatus $status, int $validForDays = 7): Offer
{
    $application = CandidateApplication::factory()->create([
        'candidate_id' => Candidate::factory()->create(['full_name' => 'Asha Verma'])->id,
        'requisition_id' => test()->requisition->id,
        'recruiter_id' => test()->recruiter->employee_id,
        'current_stage' => $status === OfferStatus::Draft ? CandidateStage::Selected : CandidateStage::OfferReleased,
    ]);

    return Offer::factory()->create([
        'candidate_application_id' => $application->id,
        'status' => $status,
        'offered_ctc' => 987654,
        'offer_expiry' => MetricPeriod::now()->addDays($validForDays)->toDateString(),
    ]);
}

test('an offer a recruiter prepared is brought to the nearest manager who may release it, without the amount', function (): void {
    $offer = noticeOffer(OfferStatus::Draft);

    $this->offers->moveTo($offer, OfferStatus::Initiated, $this->recruiter->employee);

    expect(bellOf($this->manager))->toBe(['Offer waiting for you to release' => "The offer for Asha Verma, for REQ-1 (Sales Executive), is ready by {$this->recruiter->employee->fullName()}. The candidate receives it once you release it."])
        ->and(bellLinkOf($this->manager, 'Offer waiting for you to release'))->toBe(OfferResource::getUrl('view', ['record' => $offer]))
        ->and(bellOf($this->chro))->toBe([])
        ->and(bellOf($this->recruiter))->toBe([]);
});

test('nobody is asked to release an offer its author may release', function (): void {
    $this->offers->moveTo(noticeOffer(OfferStatus::Draft), OfferStatus::Initiated, $this->manager->employee);

    expect(bellOf($this->manager))->toBe([])
        ->and(bellOf($this->chro))->toBe([]);
});

test('the recruiter is told that somebody released their offer', function (): void {
    $offer = noticeOffer(OfferStatus::Draft);
    $this->offers->moveTo($offer, OfferStatus::Initiated, $this->recruiter->employee);

    $this->offers->moveTo($offer, OfferStatus::Released, $this->manager->employee);

    expect(array_keys(bellOf($this->recruiter)))->toBe(['Offer released']);
});

test('the recruiter and the manager are told how the candidate answered, in one notice each', function (Closure $answer, array $notice): void {
    $offer = noticeOffer(OfferStatus::Released);
    $offer->statusHistory()->create(['from_status' => OfferStatus::Initiated, 'to_status' => OfferStatus::Released]);

    $answer(app(OfferResponseService::class), $offer);

    expect(bellOf($this->recruiter))->toBe($notice)
        ->and(bellOf($this->manager))->toBe($notice)
        ->and(bellOf($this->chro))->toBe([]);
})->with([
    'accepted' => [
        function (OfferResponseService $responses, Offer $offer): void {
            app(OfferLetterIssuanceService::class)->issue($offer);
            $responses->accept($offer, $responses->release($offer), drawnSignatureFile());
        },
        ['Offer accepted' => 'Asha Verma has accepted the offer for REQ-1 (Sales Executive).'],
    ],
    'declined, with a comment' => [
        function (OfferResponseService $responses, Offer $offer): void {
            RecruitmentRejectionReason::factory()->create(['category' => RejectionCategory::Offer]);
            $responses->decline($offer, $responses->release($offer), 'I took another job');
        },
        ['Offer rejected' => 'Asha Verma has rejected the offer for REQ-1 (Sales Executive). Comment: I took another job'],
    ],
]);

test('an offer nobody answered in time is brought to the recruiter and the manager', function (): void {
    noticeOffer(OfferStatus::Released, validForDays: -1);

    $this->offers->expireLapsedOffers();

    expect(array_keys(bellOf($this->recruiter)))->toBe(['Offer expired'])
        ->and(array_keys(bellOf($this->manager)))->toBe(['Offer expired']);
});

test('a withdrawn offer is announced when somebody withdrew it, not when its application closed', function (): void {
    $withdrawn = noticeOffer(OfferStatus::Released);
    $this->offers->moveTo($withdrawn, OfferStatus::Withdrawn, $this->manager->employee, 'Budget cut');

    expect(bellOf($this->recruiter))->toBe(['Offer withdrawn' => "The offer for Asha Verma, for REQ-1 (Sales Executive), was withdrawn by {$this->manager->employee->fullName()}. Reason: Budget cut."]);

    $this->recruiter->notifications()->delete();
    $closed = noticeOffer(OfferStatus::Released);
    app(StageTransitionService::class)->reject($closed->candidateApplication, RecruitmentRejectionReason::factory()->create(), $this->manager->employee);

    expect($closed->fresh()->status)->toBe(OfferStatus::Withdrawn)
        ->and($closed->candidateApplication->fresh()->status)->toBe(ApplicationStatus::Rejected)
        ->and(array_keys(bellOf($this->recruiter)))->toBe(['Candidate rejected']);
});

test('a revised offer goes to the manager to release and back to the recruiter once released', function (): void {
    $offer = noticeOffer(OfferStatus::Released);

    $revision = $this->offers->requestRevision($offer, ['expected_joining_date' => MetricPeriod::now()->addDays(40)->toDateString()], 'Candidate needs more time', $this->recruiter);

    expect(bellOf($this->manager))->toBe(['Revised offer waiting for you to release' => 'The offer for Asha Verma, for REQ-1 (Sales Executive), was revised. The candidate receives it once you release it. Reason: Candidate needs more time.'])
        ->and(bellOf($this->recruiter))->toBe([]);

    $this->offers->releaseRevision($revision, $this->manager);

    expect(array_keys(bellOf($this->recruiter)))->toBe(['Revised offer released']);
});
