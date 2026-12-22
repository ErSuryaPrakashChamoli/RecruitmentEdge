<?php

use App\Enums\CandidateStage;
use App\Enums\InterviewStatus;
use App\Enums\OfferStatus;
use App\Enums\StageHistoryEvent;
use App\Filament\Pages\InterviewWorkspace;
use App\Filament\Resources\Interviews\InterviewResource;
use App\Filament\Resources\Interviews\Pages\ListInterviews;
use App\Filament\Resources\Interviews\Pages\ViewInterview;
use App\Models\AuditLog;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\CandidateInformationSheet;
use App\Models\CandidateJoining;
use App\Models\Interview;
use App\Models\Interviewer;
use App\Models\Offer;
use App\Models\User;
use App\Services\InterviewFeedbackService;
use Database\Factories\CandidateInformationSheetFactory;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

/**
 * The interviewer reads what the candidate filled in on their information form, but not the phone numbers (the candidate's
 * and the references'), email or Aadhaar number, and the feedback of the candidate's other rounds, earlier and later, with
 * the pay proposed there, and where the candidate is now: the stage, the steps taken, the offer and the joining, never the
 * salary offered (owner, 2026-12-22).
 */
beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    $this->manager = staffMember('manager');
    $this->recruiter = staffMember('recruiter', $this->manager);
    $this->interviewer = briefingInterviewer(staffMember('employee'));
    $this->candidate = Candidate::factory()->create(['created_by' => $this->recruiter->employee_id]);
    $this->application = CandidateApplication::factory()->create([
        'candidate_id' => $this->candidate->id,
        'recruiter_id' => $this->recruiter->employee_id,
        'current_stage' => CandidateStage::Interview1,
    ]);
});

function briefingInterviewer(User $user): User
{
    Interviewer::factory()->create(['employee_id' => $user->employee_id]);

    return $user;
}

function briefingInterview(User $interviewer, int $round = 1, string $when = '-1 hour'): Interview
{
    return Interview::factory()->create([
        'candidate_application_id' => test()->application->id,
        'interviewer_id' => $interviewer->employee_id,
        'round_number' => $round,
        'scheduled_at' => now()->modify($when),
        'status' => InterviewStatus::Confirmed,
    ]);
}

/**
 * The candidate's form, as it came in: Aadhaar number 9999 4105 7058, a reference reached on 9810000012.
 *
 * @param  array<string, mixed>  $attributes
 */
function briefingSheet(array $attributes = []): CandidateInformationSheet
{
    return CandidateInformationSheet::factory()->received()->create([
        'recruiter_id' => test()->recruiter->employee_id,
        'candidate_id' => test()->candidate->id,
        'full_name' => 'Asha Verma',
        'mobile' => '9876543210',
        'email' => 'asha.verma@example.test',
        'details_encrypted' => CandidateInformationSheetFactory::details('Asha Verma', '9876543210', 'asha.verma@example.test'),
        ...$attributes,
    ]);
}

function briefingPage(Interview $interview, User $reader): Testable
{
    actingAs($reader);

    return Livewire::test(ViewInterview::class, ['record' => $interview->getRouteKey()]);
}

function briefingFeedback(Interview $interview, User $interviewer, string $comments, ?int $proposedPay = null): void
{
    app(InterviewFeedbackService::class)->submit($interview, [
        'ratings' => ['technical' => 4, 'communication' => 4, 'problem_solving' => 4, 'culture_fit' => 4],
        'recommendation' => 'recommend',
        'feedback' => $comments,
        'proposed_net_salary' => $proposedPay,
    ], $interviewer);
}

describe('the information form', function (): void {
    test('the interviewer reads it on the interview\'s page, with the phone numbers, email and Aadhaar number masked', function (): void {
        briefingSheet();
        $interview = briefingInterview($this->interviewer);

        briefingPage($interview, $this->interviewer)
            ->assertSee(['Information form', 'Phone numbers (the candidate\'s and the references\'), email and Aadhaar number are masked.'])
            ->assertSee(['Asha Verma', '12 Residency Road', 'Example Travels', 'Ramesh Verma', 'B.Com', '₹42,000 a month', 'Meera Nair'])
            ->assertSee(['XXXXXXX210', 'XXXXXXX012', '@example.test', 'XXXX XXXX XXXX'])
            ->assertDontSee(['9876543210', '9810000012', 'asha.verma@', '7058']);
    });

    test('it stays masked for an interviewer who may open the candidate as well', function (): void {
        briefingSheet();
        $interview = briefingInterview(briefingInterviewer($this->manager));

        briefingPage($interview, $this->manager)
            ->assertSee(['Asha Verma', 'XXXX XXXX XXXX'])
            ->assertDontSee(['9876543210', '9810000012', 'asha.verma@', '7058']);
    });

    test('the recruiter of the candidate reads it there as on the candidate\'s page', function (): void {
        briefingSheet();
        $interview = briefingInterview($this->interviewer);

        briefingPage($interview, $this->recruiter)
            ->assertSee(['9876543210', '9810000012', 'asha.verma@example.test', 'XXXX XXXX 7058'])
            ->assertDontSee('are masked');
    });

    test('its photo opens for the interviewer, and the opening is audited', function (): void {
        $photo = UploadedFile::fake()->image('photo.jpg')->store("tenants/{$this->tenant->id}/information-sheets/briefing", 'local');
        $sheet = briefingSheet(['photo_path' => $photo]);
        briefingInterview($this->interviewer);
        actingAs($this->interviewer);

        $this->get(Storage::disk('local')->temporaryUrl($photo, now()->addMinutes(5)))->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        expect(AuditLog::query()->where('action', 'private_file_downloaded')->pluck('auditable_id')->all())->toBe([$sheet->id]);
    });

    test('the original resume does not open for the interviewer: the form links to the copy with the numbers hidden', function (): void {
        $resume = UploadedFile::fake()->create('resume.pdf', 10, 'application/pdf')->store("tenants/{$this->tenant->id}/information-sheets/briefing", 'local');
        briefingSheet(['resume_path' => $resume]);
        // As InformationSheetService keeps it: the form's resume is the candidate's resume too.
        $this->candidate->update(['resume_path' => $resume]);
        $interview = briefingInterview($this->interviewer);

        briefingPage($interview, $this->interviewer)
            ->assertSee('Resume (phone numbers and email hidden)')
            ->assertSeeHtml(['/files/interview-resume?expires=', 'interview='.$interview->id.'&amp;'])
            ->assertDontSeeHtml(urlencode($resume));

        $this->get(Storage::disk('local')->temporaryUrl($resume, now()->addMinutes(5)))->assertNotFound();
        expect(AuditLog::query()->where('action', 'private_file_downloaded')->count())->toBe(0);
    });

    test('its photo does not open for somebody who does not interview the candidate', function (): void {
        $photo = UploadedFile::fake()->image('photo.jpg')->store("tenants/{$this->tenant->id}/information-sheets/briefing", 'local');
        briefingSheet(['photo_path' => $photo]);
        briefingInterview($this->interviewer);
        actingAs(briefingInterviewer(staffMember('employee')));

        $this->get(Storage::disk('local')->temporaryUrl($photo, now()->addMinutes(5)))->assertNotFound();

        expect(AuditLog::query()->where('action', 'private_file_downloaded')->count())->toBe(0);
    });
});

test('the interview calendar leads the interviewer to the interview\'s page, not to its edit page', function (): void {
    $this->interviewer->assignRole('recruiter');
    $interview = briefingInterview($this->interviewer);
    actingAs($this->interviewer);

    Livewire::test(InterviewWorkspace::class)
        ->assertSee(InterviewResource::getUrl('view', ['record' => $interview]))
        ->assertDontSee(InterviewResource::getUrl('edit', ['record' => $interview]));
});

describe('the feedback of the other rounds', function (): void {
    beforeEach(function (): void {
        $this->firstInterviewer = briefingInterviewer(staffMember('employee'));
        $this->firstRound = briefingInterview($this->firstInterviewer, 1, '-2 days');
        briefingFeedback($this->firstRound, $this->firstInterviewer, 'Calm with angry customers.', 41000);
        $this->finalRound = briefingInterview($this->interviewer, 5);
    });

    test('the next interviewer reads the earlier round\'s feedback on the interview\'s page, with the pay proposed there', function (): void {
        briefingPage($this->finalRound, $this->interviewer)
            ->assertSee(['Feedback from the other rounds', 'First round', 'Calm with angry customers.', 'Proposed net pay: ₹41,000 a month']);
    });

    test('the next interviewer reads it while giving their own feedback', function (): void {
        actingAs($this->interviewer);

        Livewire::test(ListInterviews::class)
            ->mountAction(TestAction::make('addFeedback')->table($this->finalRound))
            ->assertMountedActionModalSee(['Feedback from the other rounds', 'Calm with angry customers.']);
    });

    test('an earlier interviewer reads what the later round found, with the pay proposed there', function (): void {
        briefingFeedback($this->finalRound, $this->interviewer, 'Ready to lead a team.', 46000);

        briefingPage($this->firstRound, $this->firstInterviewer)
            ->assertSee(['Feedback from the other rounds', 'Final round', 'Ready to lead a team.', 'Proposed net pay: ₹46,000 a month']);
    });

    test('the pay proposed in a round is for the interviewers of the candidate\'s other rounds, not for another candidate\'s', function (): void {
        $otherCandidatesInterviewer = briefingInterviewer(staffMember('employee'));
        Interview::factory()->create(['interviewer_id' => $otherCandidatesInterviewer->employee_id, 'scheduled_at' => now()->addDay()]);

        expect($this->interviewer->can('viewProposedPay', $this->firstRound))->toBeTrue()
            ->and($this->firstInterviewer->can('viewProposedPay', $this->finalRound))->toBeTrue()
            ->and($otherCandidatesInterviewer->can('viewProposedPay', $this->firstRound))->toBeFalse();
    });
});

describe('where the candidate is now', function (): void {
    beforeEach(function (): void {
        $this->interview = briefingInterview($this->interviewer);

        lifecycleFixture(function (): void {
            $this->application->update(['current_stage' => CandidateStage::OfferAccepted]);
            $this->application->stageHistory()->create([
                'previous_stage' => CandidateStage::OfferReleased,
                'new_stage' => CandidateStage::OfferAccepted,
                'event' => StageHistoryEvent::StageEntered,
                'changed_by' => $this->recruiter->employee_id,
            ]);
            Offer::factory()->create([
                'candidate_application_id' => $this->application->id,
                'status' => OfferStatus::Accepted,
                'offered_ctc' => 1234567,
                'offer_date' => '2026-12-10',
                'accepted_at' => '2026-12-12 10:00:00',
                'expected_joining_date' => '2027-01-15',
            ]);
            CandidateJoining::factory()->create(['candidate_application_id' => $this->application->id, 'expected_doj' => '2027-01-18']);
        });
    });

    test('the interviewer follows the candidate after their round: the steps taken, the offer and the joining date, not the salary', function (): void {
        briefingPage($this->interview, $this->interviewer)
            ->assertSee(['Where the candidate is now', 'Offer Accepted', $this->recruiter->employee->fullName(), 'made on 10 Dec 2026', 'accepted on 12 Dec 2026', 'Expected on 18 Jan 2027'])
            ->assertDontSee(['12,34,567', '1234567']);
    });

    test('the interviewer\'s list of interviews says where each candidate is now', function (): void {
        actingAs($this->interviewer);

        Livewire::test(ListInterviews::class)->assertSee('Now at Offer Accepted');
    });
});
