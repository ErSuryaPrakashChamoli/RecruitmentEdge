<?php

use App\Enums\CandidateStage;
use App\Enums\InterviewStatus;
use App\Events\InterviewerChanged;
use App\Events\InterviewRescheduled;
use App\Filament\Pages\InterviewWorkspace;
use App\Filament\Resources\Interviews\InterviewResource;
use App\Filament\Resources\Interviews\Pages\EditInterview;
use App\Filament\Resources\Interviews\Pages\ListInterviews;
use App\Filament\Resources\Interviews\Pages\ViewInterview;
use App\Filament\Resources\Interviews\Tables\InterviewsTable;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\Interview;
use App\Models\Interviewer;
use App\Models\InterviewFeedback;
use App\Services\InterviewSchedulingService;
use App\Services\InterviewService;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

/**
 * An interview belongs to the person it is scheduled to: only they are offered its feedback, whoever scheduled it, and
 * they can reach it although they do not manage interviews (owner, 2026-12-21).
 */
beforeEach(function (): void {
    informationFormsReceived();
    $this->seed(RolePermissionSeeder::class);
    $this->manager = staffMember('manager');
    $this->recruiter = staffMember('recruiter', $this->manager);
    $this->interviewer = staffMember('employee');
    Interviewer::factory()->create(['employee_id' => $this->interviewer->employee_id]);
    $this->application = CandidateApplication::factory()->create(['recruiter_id' => $this->recruiter->employee_id, 'current_stage' => CandidateStage::InterviewScheduled]);
    $this->interview = Interview::factory()->create([
        'candidate_application_id' => $this->application->id,
        'interviewer_id' => $this->interviewer->employee_id,
        'scheduled_at' => now()->subHour(),
        'status' => InterviewStatus::Confirmed,
    ]);
});

test('nobody else is offered the feedback of an interview, wherever they meet it', function (string $role): void {
    actingAs($role === 'recruiter' ? $this->recruiter : ($role === 'manager' ? $this->manager : staffMember($role)));
    $record = ['record' => $this->interview->getRouteKey()];

    Livewire::test(ListInterviews::class)->assertActionHidden(TestAction::make('addFeedback')->table($this->interview));
    Livewire::test(ViewInterview::class, $record)->assertActionHidden('addFeedback');
    Livewire::test(EditInterview::class, $record)->assertActionHidden('addFeedback');
    Livewire::test(InterviewWorkspace::class)->assertActionHidden(TestAction::make('addFeedback')->arguments(['interviewId' => $this->interview->id]));
})->with(['recruiter', 'manager', 'chro']);

test('an interviewer who does not manage interviews opens their own, gives the feedback, and changes nothing else', function (): void {
    $someoneElses = Interview::factory()->create(['candidate_application_id' => $this->application->id, 'round_number' => 2]);
    actingAs($this->interviewer);

    $this->get(InterviewResource::getUrl('view', ['record' => $this->interview]))->assertOk()->assertSee($this->application->candidate->full_name);
    $this->get(InterviewResource::getUrl('view', ['record' => $someoneElses]))->assertNotFound();
    $this->get(InterviewResource::getUrl('edit', ['record' => $this->interview]))->assertForbidden();

    $list = Livewire::test(ListInterviews::class)
        ->assertCanSeeTableRecords([$this->interview])
        ->assertCanNotSeeTableRecords([$someoneElses]);

    foreach (['confirm', 'reschedule', 'hold', 'complete', 'noShow', 'cancelInterview', 'scheduleNextRound', 'selectCandidate'] as $action) {
        $list->assertActionHidden(TestAction::make($action)->table($this->interview));
    }

    Livewire::withQueryParams(['action' => 'addFeedback'])
        ->test(ViewInterview::class, ['record' => $this->interview->getRouteKey()])
        ->call('mountDefaultActions')
        ->assertSet('mountedActions.0.name', 'addFeedback')
        ->fillForm(['recommendation' => 'recommend', 'feedback' => 'Clear and direct', 'ratings' => ['technical' => 4, 'communication' => 4, 'problem_solving' => 4, 'culture_fit' => 4]])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertActionHidden('addFeedback')
        ->assertDispatched(InterviewsTable::FEEDBACK_ADDED);

    expect(InterviewFeedback::query()->sole())
        ->interviewer_id->toBe($this->interviewer->employee_id)
        ->submitted_by->toBe($this->interviewer->id)
        ->and(array_keys(bellOf($this->recruiter)))->toBe(['Interview feedback received']);
});

test('an employee without any interview has no interviews page', function (): void {
    actingAs(staffMember('employee'))->get(InterviewResource::getUrl('index'))->assertForbidden();
});

test('the recruiter gives an interview to somebody else without moving it, and the candidate is not written to', function (): void {
    Event::fake([InterviewerChanged::class, InterviewRescheduled::class]);
    $newInterviewer = Interviewer::factory()->create()->employee;
    $heldAt = $this->interview->scheduled_at;
    actingAs($this->recruiter);

    Livewire::test(ListInterviews::class)
        ->callAction(TestAction::make('reschedule')->table($this->interview), data: ['interviewer_id' => $newInterviewer->id])
        ->assertNotified('Interviewer changed');

    expect($this->interview->fresh())
        ->interviewer_id->toBe($newInterviewer->id)
        ->status->toBe(InterviewStatus::Confirmed)
        ->and($this->interview->fresh()->scheduled_at->equalTo($heldAt))->toBeTrue();
    Event::assertDispatched(InterviewerChanged::class);
    Event::assertNotDispatched(InterviewRescheduled::class);
});

test('an interview stays with the interviewer who has given the feedback', function (): void {
    InterviewFeedback::factory()->create(['interview_id' => $this->interview->id, 'interviewer_id' => $this->interviewer->employee_id]);

    app(InterviewService::class)->changeInterviewer($this->interview, Interviewer::factory()->create()->employee_id);
})->throws(DomainException::class, 'already given their feedback');

test('nobody who cannot sign in is given an interview: they could not be told, nor give the feedback', function (Closure $give): void {
    $withoutLogin = Interviewer::factory()->withoutLogin()->create()->employee;

    expect(fn () => $give->call($this, $withoutLogin))->toThrow(DomainException::class, 'cannot sign in to RMS')
        ->and($this->interview->fresh()->interviewer_id)->toBe($this->interviewer->employee_id)
        ->and(Interview::query()->count())->toBe(1);
})->with([
    'a new interview' => fn (Employee $interviewer) => app(InterviewService::class)->schedule(CandidateApplication::factory()->create(['current_stage' => CandidateStage::Shortlisted]), ['interviewer_id' => $interviewer->id, 'scheduled_at' => now()->addDay(), 'mode' => 'video_call']),
    'a new time' => fn (Employee $interviewer) => app(InterviewService::class)->reschedule($this->interview, now()->addDay(), changes: ['interviewer_id' => $interviewer->id]),
    'another interviewer' => fn (Employee $interviewer) => app(InterviewService::class)->changeInterviewer($this->interview, $interviewer->id),
    'slots to choose from' => fn (Employee $interviewer) => app(InterviewSchedulingService::class)->createSlots($interviewer, ['starts_at' => now()->addDay()->format('Y-m-d H:i'), 'timezone' => 'Asia/Kolkata', 'duration_minutes' => 30, 'mode' => 'video_call']),
]);
