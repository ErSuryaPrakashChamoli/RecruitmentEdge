<?php

use App\Enums\CandidateStage;
use App\Enums\InterviewRoundNumber;
use App\Enums\InterviewStatus;
use App\Enums\OfferStatus;
use App\Filament\Pages\InterviewWorkspace;
use App\Filament\Resources\Interviews\Pages\ListInterviews;
use App\Filament\Resources\Interviews\Pages\ViewInterview;
use App\Filament\Resources\Interviews\RelationManagers\FeedbackRelationManager;
use App\Filament\Resources\Offers\Pages\CreateOffer;
use App\Filament\Resources\Offers\Pages\EditOffer;
use App\Mail\CandidateOfferLink;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\Interview;
use App\Models\Interviewer;
use App\Models\InterviewFeedback;
use App\Models\Offer;
use App\Models\User;
use App\Services\InterviewFeedbackService;
use App\Services\Metrics\MetricPeriod;
use App\Services\OfferResponseService;
use App\Services\OfferService;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

/**
 * With the feedback of the final round the interviewer may propose the net pay for a month, as a reference for HR
 * (owner, 2026-12-21); since 2026-12-22 with the feedback of any round, as nobody knows how many rounds there will be.
 */
beforeEach(function (): void {
    informationFormsReceived();
    $this->seed(RolePermissionSeeder::class);
    $this->recruiter = staffMember('recruiter', staffMember('manager'));
    $this->interviewer = staffMember('employee');
    Interviewer::factory()->create(['employee_id' => $this->interviewer->employee_id]);
    $this->application = CandidateApplication::factory()->create(['recruiter_id' => $this->recruiter->employee_id, 'current_stage' => CandidateStage::Interview2]);
});

function payProposalInterview(InterviewRoundNumber $round = InterviewRoundNumber::Final): Interview
{
    return Interview::factory()->create([
        'candidate_application_id' => test()->application->id,
        'interviewer_id' => test()->interviewer->employee_id,
        'round_number' => $round->value,
        'scheduled_at' => now()->subHour(),
        'status' => InterviewStatus::Confirmed,
    ]);
}

/**
 * @return array<string, mixed>
 */
function payProposalFeedback(int|string|null $netPay): array
{
    return ['ratings' => ['technical' => 4, 'communication' => 4, 'problem_solving' => 4, 'culture_fit' => 4], 'recommendation' => 'recommend', 'feedback' => 'Strong closer.', 'proposed_net_salary' => $netPay];
}

function payProposalList(Interview $interview, User $reader): Testable
{
    actingAs($reader);

    return Livewire::test(FeedbackRelationManager::class, ['ownerRecord' => $interview->fresh(), 'pageClass' => ViewInterview::class]);
}

test('the final interviewer proposes the net pay with the feedback, and the recruiter reads it there and in the ratings', function (): void {
    $interview = payProposalInterview();
    actingAs($this->interviewer);

    Livewire::test(ListInterviews::class)
        ->callAction(TestAction::make('addFeedback')->table($interview), payProposalFeedback('45,000'))
        ->assertHasNoFormErrors();

    expect(InterviewFeedback::query()->sole()->proposed_net_salary)->toEqual(45000);

    payProposalList($interview, $this->recruiter)->assertSee('₹45,000 a month');
    Livewire::test(ListInterviews::class)
        ->mountAction(TestAction::make('viewRatings')->table($interview))
        ->assertMountedActionModalSee('Proposed net pay: ₹45,000 a month');
});

test('the interview calendar asks for it too', function (): void {
    $this->interviewer->assignRole('recruiter');
    $interview = payProposalInterview();
    actingAs($this->interviewer);

    Livewire::test(InterviewWorkspace::class)
        ->callAction(TestAction::make('addFeedback')->arguments(['interviewId' => $interview->id]), payProposalFeedback(45000))
        ->assertHasNoFormErrors();

    expect(InterviewFeedback::query()->sole()->proposed_net_salary)->toEqual(45000);
});

test('it is optional', function (): void {
    $interview = payProposalInterview();
    actingAs($this->interviewer);

    Livewire::test(ListInterviews::class)
        ->callAction(TestAction::make('addFeedback')->table($interview), payProposalFeedback(null))
        ->assertHasNoFormErrors();

    expect(InterviewFeedback::query()->sole()->proposed_net_salary)->toBeNull();
    payProposalList($interview, $this->recruiter)->assertSee('None proposed');
});

test('the interviewer of an earlier round may propose it too, and the recruiter reads it with that round', function (InterviewRoundNumber $round): void {
    $interview = payProposalInterview($round);
    actingAs($this->interviewer);

    Livewire::test(ListInterviews::class)
        ->callAction(TestAction::make('addFeedback')->table($interview), payProposalFeedback('45,000'))
        ->assertHasNoFormErrors();

    expect(InterviewFeedback::query()->sole()->proposed_net_salary)->toEqual(45000);
    payProposalList($interview, $this->recruiter)->assertSee('₹45,000 a month');
})->with([InterviewRoundNumber::First, InterviewRoundNumber::Fourth]);

test('an amount that cannot be the pay for one month is refused', function (int $amount): void {
    $interview = payProposalInterview();
    actingAs($this->interviewer);

    Livewire::test(ListInterviews::class)
        ->callAction(TestAction::make('addFeedback')->table($interview), payProposalFeedback($amount))
        ->assertHasFormErrors(['proposed_net_salary']);

    expect(fn () => app(InterviewFeedbackService::class)->submit($interview, payProposalFeedback($amount), $this->interviewer))
        ->toThrow(DomainException::class, 'for one month')
        ->and(InterviewFeedback::query()->count())->toBe(0);
})->with([0, 45, 10_000_000]);

test('a correction starts from the proposed pay and keeps the first one on record', function (): void {
    $interview = payProposalInterview();
    $feedback = app(InterviewFeedbackService::class)->submit($interview, payProposalFeedback(45000), $this->interviewer);

    payProposalList($interview, $this->interviewer)
        ->mountAction(TestAction::make('correct')->table($feedback))
        ->assertSchemaStateSet(['proposed_net_salary' => 45000])
        ->fillForm(['proposed_net_salary' => '48,000', 'correction_reason' => 'Left out the allowance'])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect(InterviewFeedback::query()->orderBy('version')->pluck('proposed_net_salary')->map(fn ($amount): int => (int) $amount)->all())->toBe([45000, 48000]);
});

test('whoever may not see pay reads the feedback without it, the interviewer with it', function (): void {
    $interview = payProposalInterview();
    app(InterviewFeedbackService::class)->submit($interview, payProposalFeedback(45000), $this->interviewer);
    $this->recruiter->roles->first()->revokePermissionTo('compensation.view');

    payProposalList($interview, $this->interviewer)->assertSee('₹45,000 a month');
    payProposalList($interview, $this->recruiter->fresh())->assertSee('Strong closer.')->assertDontSee('45,000');
    Livewire::test(ListInterviews::class)
        ->mountAction(TestAction::make('viewRatings')->table($interview))
        ->assertMountedActionModalSee('Strong closer.')
        ->assertMountedActionModalDontSee('45,000');
});

describe('on the offer form', function (): void {
    beforeEach(function (): void {
        $this->interviewer->employee->update(['first_name' => 'Kavya', 'last_name' => 'Rao']);
        $this->feedback = app(InterviewFeedbackService::class)->submit(payProposalInterview(), payProposalFeedback(43210), $this->interviewer);
        $this->application->forceFill(['current_stage' => CandidateStage::Selected])->saveQuietly();
        actingAs($this->recruiter);
    });

    test('whoever enters the CTC reads the proposed pay, and it fills in nothing', function (): void {
        Livewire::test(CreateOffer::class)
            ->assertDontSee('Proposed by the interviewers')
            ->fillForm(['candidate_application_id' => $this->application->id])
            ->assertSee(['Proposed by the interviewers', '₹43,210 a month in hand, by Kavya Rao, Final round', 'the candidate never sees it'])
            ->assertSchemaStateSet(['offered_ctc' => null, 'monthly_ctc' => null, 'fixed_salary' => null]);
    });

    test('what the interviewers of several rounds proposed is all there, the latest first, with the round', function (): void {
        app(InterviewFeedbackService::class)->submit(payProposalInterview(InterviewRoundNumber::Second), payProposalFeedback(39870), $this->interviewer);

        Livewire::test(CreateOffer::class)
            ->fillForm(['candidate_application_id' => $this->application->id])
            ->assertSeeHtmlInOrder(['₹39,870 a month in hand, by Kavya Rao, Second round', '₹43,210 a month in hand, by Kavya Rao, Final round']);
    });

    test('it is there again on the saved offer and in a revision, as it was last corrected', function (): void {
        $offer = Offer::factory()->create(['candidate_application_id' => $this->application->id, 'status' => OfferStatus::Released, 'offered_ctc' => 600000]);
        app(InterviewFeedbackService::class)->correct($this->feedback, payProposalFeedback(47890), 'Left out the allowance', $this->interviewer);

        Livewire::test(EditOffer::class, ['record' => $offer->getRouteKey()])
            ->assertSee('₹47,890 a month in hand')
            ->assertDontSee('43,210')
            ->mountAction('requestRevision')
            ->assertMountedActionModalSee('₹47,890 a month in hand');
    });

    test('whoever may not see pay is not shown it', function (): void {
        $this->recruiter->roles->first()->revokePermissionTo('compensation.view');
        actingAs($this->recruiter->fresh());

        Livewire::test(CreateOffer::class)
            ->fillForm(['candidate_application_id' => $this->application->id])
            ->assertDontSee(['Proposed by the interviewers', '43,210']);
    });

    test('nothing the candidate gets carries it: not the offer, its email, its page or its letter', function (): void {
        $this->withoutVite();
        Mail::fake();
        Storage::fake('local');
        $this->application->candidate->update(['email' => 'asha@example.test']);
        Livewire::withQueryParams(['application' => $this->application->id])->test(CreateOffer::class)
            ->fillForm(['offered_ctc' => 600000, 'offer_expiry' => MetricPeriod::now()->addDays(7)->toDateString(), 'expected_joining_date' => MetricPeriod::now()->addDays(20)->toDateString(), 'reporting_manager_id' => Employee::factory()->create()->id, 'details_checked' => true])
            ->call('create')
            ->assertHasNoFormErrors();
        $offer = Offer::query()->sole();
        app(OfferService::class)->moveTo($offer, OfferStatus::Released, staffMember('chro')->employee);

        $candidateReads = [
            (string) $this->get(app(OfferResponseService::class)->link($offer->fresh()))->assertOk()->assertSee($offer->offer_code)->getContent(),
            Mail::queued(CandidateOfferLink::class)->sole()->render(),
            view('pdf.offer-letter', ['offer' => $offer->fresh(), 'breakup' => $offer->fresh()->breakup()])->render(),
            json_encode([$offer->fresh()->getAttributes(), $offer->revisions()->get()->toArray()]),
        ];

        foreach ($candidateReads as $text) {
            expect($text)->not->toContain('43,210')->not->toContain('43210');
        }
    });
});
