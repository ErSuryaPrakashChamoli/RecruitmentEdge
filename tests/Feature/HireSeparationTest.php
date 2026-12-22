<?php

use App\Enums\HireSeparationAlert;
use App\Enums\HireSeparationSource;
use App\Enums\HireSeparationStatus;
use App\Enums\JoiningStatus;
use App\Enums\OfferStatus;
use App\Enums\SeparationReason;
use App\Events\HireSeparationUpdated;
use App\Filament\Resources\CandidateJoinings\Pages\ViewCandidateJoining;
use App\Filament\Resources\HireSeparations\HireSeparationResource;
use App\Filament\Resources\HireSeparations\Pages\CreateHireSeparation;
use App\Filament\Resources\HireSeparations\Pages\ListHireSeparations;
use App\Filament\Resources\HireSeparations\Pages\ViewHireSeparation;
use App\Mail\StaffNoticeMail;
use App\Models\CandidateJoining;
use App\Models\HireSeparation;
use App\Models\IntegrationOutboxEvent;
use App\Models\User;
use App\Services\HireSeparationService;
use App\Services\OfferService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\Feature\Api\HumiqWorld;

use function Pest\Laravel\actingAs;

/*
 * Separations of hires (owner, 2026-12-22): whoever may raise one does so for a person who joined and has left. It
 * goes to HumIQ for approval, where HR closes the employment at once and settles the full and final; an exit raised in
 * HumIQ comes back the same way. How early the person left sets the alert: within 10 days high (also by email), within
 * a month medium, later normal. The recruiter, the hiring manager, the managers above both, and the people above and
 * below whoever raised it are told, as far as they may open it.
 */
beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-12-14T09:00:00Z'));
    $this->humiq = HumiqWorld::build($this->tenant);
    HumiqWorld::fakeHumiq(HumiqWorld::accepted());

    Role::findOrCreate('hiring_manager')->syncPermissions(['candidates.viewAny', 'separations.raise']);
    $this->recruitersManager = staffMember('manager');
    $this->hiringManagersManager = staffMember('manager');
    $this->hiringManager = staffMember('hiring_manager', $this->hiringManagersManager);
});

/**
 * A hire who joined on $joinedOn as HumIQ employee EMP-0042, the offer released and accepted in RMS, on a requisition
 * whose hiring manager is the test's hiring manager.
 */
function separationHireJoinedOn(string $joinedOn): CandidateJoining
{
    $world = test()->humiq;
    $offer = $world->release(HumiqWorld::offer());
    $offer->candidateApplication->requisition->update(['hiring_manager_id' => test()->hiringManager->employee_id]);
    $offer = app(OfferService::class)->moveTo($offer->fresh(), OfferStatus::Accepted, $world->releaser);

    HumiqWorld::webhook($world->connection, 'employee.created', HumiqWorld::employeeCreated($offer), 'dlv_created')->assertStatus(202);
    HumiqWorld::webhook($world->connection, 'employee.joined', ['employee_id' => 'hq_emp_42', 'employee_code' => 'EMP-0042', 'effective_date' => $joinedOn], 'dlv_joined')->assertStatus(202);

    return CandidateJoining::query()->where('offer_id', $offer->id)->sole();
}

/**
 * The recruiter's login, reporting to the test's recruiter's manager.
 */
function separationRecruiterOf(CandidateJoining $joining): User
{
    return HumiqWorld::recruiterOf($joining->candidateApplication, test()->recruitersManager);
}

/**
 * The separation events RMS sent to HumIQ, oldest first.
 *
 * @return list<array<string, mixed>>
 */
function separationEventsSent(): array
{
    return array_values(array_filter(HumiqWorld::sentEvents(), fn (array $event): bool => str_starts_with((string) ($event['event_type'] ?? ''), 'separation.')));
}

/**
 * HumIQ's employee.separation_* webhook for EMP-0042.
 *
 * @param  array<string, mixed>  $separation
 */
function separationWebhook(string $event, array $separation, string $delivery, ?string $occurredAt = null): void
{
    HumiqWorld::webhook(test()->humiq->connection, $event, [
        'employee_id' => 'hq_emp_42', 'employee_code' => 'EMP-0042',
        'separation' => ['exit_number' => 'EX-2026-0007', 'type' => 'resignation', 'status' => 'notice', 'last_working_day' => '2026-12-12', ...$separation],
    ], $delivery, occurredAt: $occurredAt)->assertStatus(202);
}

function separationRaise(CandidateJoining $joining, User $by, string $lastWorkingDay = '2026-12-14'): HireSeparation
{
    return app(HireSeparationService::class)->raise($joining, $by, ['last_working_day' => $lastWorkingDay, 'reason' => SeparationReason::Resignation->value, 'remarks' => 'Moved to another city.']);
}

test('a hire who left within ten days is sent to HumIQ for approval, and everyone concerned is told, by email too', function (): void {
    $joining = separationHireJoinedOn('2026-12-08');
    $recruiter = separationRecruiterOf($joining);
    $name = $joining->candidateApplication->candidate->full_name;
    $title = "High alert: {$name} left 6 days after joining";
    Mail::fake();
    actingAs($recruiter);

    Livewire::test(CreateHireSeparation::class)
        ->fillForm(['candidate_joining_id' => $joining->id, 'last_working_day' => '2026-12-14', 'reason' => SeparationReason::Resignation->value, 'remarks' => 'Moved to another city.'])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertNotified('High alert: separation raised');

    $separation = HireSeparation::query()->sole();
    $sent = separationEventsSent();

    expect($separation)->status->toBe(HireSeparationStatus::AwaitingHumiq)->alert->toBe(HireSeparationAlert::High)->days_served->toBe(6)
        ->and($sent)->toHaveCount(1)
        ->and($sent[0]['event_type'])->toBe('separation.raised')
        ->and($sent[0]['data']['employee']['employee_code'])->toBe('EMP-0042')
        ->and($sent[0]['data']['separation'])->toMatchArray([
            'reference' => $separation->reference, 'exit_type' => 'resignation', 'last_working_day' => '2026-12-14',
            'joined_on' => '2026-12-08', 'days_served' => 6, 'alert' => 'high', 'remarks' => 'Moved to another city.',
        ])
        ->and(bellOf($this->hiringManager))->toHaveKey($title)
        ->and(bellOf($this->hiringManager)[$title])->toContain('Raised in RMS by '.$recruiter->name)->not->toContain('Moved to another city')
        ->and(bellOf($this->recruitersManager))->toHaveKey($title)
        ->and(bellOf($this->hiringManagersManager))->toHaveKey($title)
        ->and(bellOf($recruiter))->toBe([])
        ->and(Mail::queued(StaffNoticeMail::class)->map(fn (StaffNoticeMail $mail): string => $mail->to[0]['address'])->sort()->values()->all())
        ->toBe(collect([$this->hiringManager, $this->recruitersManager, $this->hiringManagersManager])->pluck('email')->sort()->values()->all());
});

test('a separation the hiring manager raises reaches the recruiter and the managers above both', function (): void {
    $joining = separationHireJoinedOn('2026-12-08');
    $recruiter = separationRecruiterOf($joining);

    separationRaise($joining, $this->hiringManager);

    $title = "High alert: {$joining->candidateApplication->candidate->full_name} left 6 days after joining";

    expect(bellOf($recruiter))->toHaveKey($title)
        ->and(bellOf($this->recruitersManager))->toHaveKey($title)
        ->and(bellOf($this->hiringManagersManager))->toHaveKey($title)
        ->and(bellOf($this->hiringManager))->not->toHaveKey($title);
});

test('a later leaver is a medium or normal alert, under the bell only', function (string $joinedOn, string $title, string $priority): void {
    $joining = separationHireJoinedOn($joinedOn);
    separationRecruiterOf($joining);
    Mail::fake();

    separationRaise($joining, $this->hiringManager);

    $title = sprintf($title, $joining->candidateApplication->candidate->full_name);
    $notice = $this->recruitersManager->notifications()->where('data->title', 'like', "%] {$title}")->sole();

    expect($notice->data['viewData']['priority'])->toBe($priority)
        ->and(Mail::queued(StaffNoticeMail::class))->toBeEmpty();
})->with([
    'eleven days' => ['2026-12-03', 'Medium alert: %s left 11 days after joining', 'medium'],
    'a day short of a month' => ['2026-11-15', 'Medium alert: %s left 29 days after joining', 'medium'],
    'a full month' => ['2026-11-14', '%s left 30 days after joining', 'low'],
]);

test('a separation is refused when the person has not left or not joined, or one is already recorded', function (Closure $arrange, string $message): void {
    $joining = separationHireJoinedOn('2026-12-08');
    [$joining, $lastWorkingDay] = $arrange($joining);
    $recorded = HireSeparation::query()->count();

    expect(fn () => separationRaise($joining, $this->hiringManager, $lastWorkingDay))->toThrow(DomainException::class, $message)
        ->and(HireSeparation::query()->count())->toBe($recorded);
})->with([
    'left before joining' => [fn (CandidateJoining $joining): array => [$joining, '2026-12-07'], 'The last working day cannot be before the joining day (08 Dec 2026).'],
    'not left yet' => [fn (CandidateJoining $joining): array => [$joining, '2026-12-15'], 'The last working day must be today or earlier: raise the separation once the person has left.'],
    'already recorded' => [function (CandidateJoining $joining): array {
        separationRaise($joining, test()->hiringManager);

        return [$joining, '2026-12-14'];
    }, 'A separation is already recorded for this person.'],
    'not joined' => [fn (CandidateJoining $joining): array => [tap(CandidateJoining::factory()->withAcceptedOffer()->create(['status' => JoiningStatus::Confirmed]), function (CandidateJoining $other): void {
        $other->candidateApplication->requisition->update(['hiring_manager_id' => test()->hiringManager->employee_id]);
    }), '2026-12-14'], 'Only a person who has joined can be separated.'],
]);

test('a separation is raised only by those given the permission, for a hire they can see', function (Closure $who, bool $may): void {
    $joining = separationHireJoinedOn('2026-12-08');
    $user = $who($joining);

    expect($user->can('raise', [HireSeparation::class, $joining]))->toBe($may);

    if (! $may) {
        expect(fn () => separationRaise($joining, $user))->toThrow(DomainException::class, 'Raising a separation needs the "Raise separations" permission, for a hire you can see.');
    }
})->with([
    'the recruiter' => [fn (CandidateJoining $joining): User => separationRecruiterOf($joining), true],
    'the hiring manager named on the requisition' => [fn (): User => test()->hiringManager, true],
    'the manager above the hiring manager' => [fn (): User => test()->hiringManagersManager, true],
    'another recruiter' => [fn (): User => staffMember('recruiter'), false],
    'the hiring manager without the permission' => [function (): User {
        Role::findByName('hiring_manager')->revokePermissionTo('separations.raise');

        return test()->hiringManager->fresh();
    }, false],
]);

test('a hire HumIQ has no employee for is recorded in RMS only, and nothing is sent', function (): void {
    $joining = CandidateJoining::factory()->withAcceptedOffer()->create(['status' => JoiningStatus::Joined, 'actual_doj' => '2026-12-08']);
    $joining->candidateApplication->requisition->update(['hiring_manager_id' => $this->hiringManager->employee_id]);
    $recruiter = separationRecruiterOf($joining);

    separationRaise($joining, $this->hiringManager);

    expect(HireSeparation::query()->sole()->status)->toBe(HireSeparationStatus::Recorded)
        ->and(separationEventsSent())->toBe([])
        ->and(collect(bellOf($recruiter))->sole())->toEndWith('Recorded in RMS only: HumIQ has no employee record for this hire.');
});

test('a separation withdrawn before HumIQ acts is withdrawn in HumIQ too, and everyone told hears of it', function (): void {
    $joining = separationHireJoinedOn('2026-12-08');
    $recruiter = separationRecruiterOf($joining);
    $separation = separationRaise($joining, $recruiter);
    actingAs($recruiter);

    Livewire::test(ViewHireSeparation::class, ['record' => $separation->getRouteKey()])
        ->callAction('withdrawSeparation', data: ['reason' => 'Raised for the wrong person.'])
        ->assertNotified('Separation withdrawn');

    expect($separation->fresh()->status)->toBe(HireSeparationStatus::Withdrawn)
        ->and(collect(separationEventsSent())->pluck('event_type')->all())->toBe(['separation.raised', 'separation.withdrawn'])
        ->and(bellOf($this->hiringManager)['Separation withdrawn'])->toBe("{$joining->candidateApplication->candidate->full_name} is not leaving after all: the separation was withdrawn in RMS by {$recruiter->name}. Reason: Raised for the wrong person.")
        ->and(bellOf($this->recruitersManager))->toHaveKey('Separation withdrawn');
});

test('once HumIQ has acted on a separation, RMS cannot withdraw it', function (): void {
    $joining = separationHireJoinedOn('2026-12-08');
    $recruiter = separationRecruiterOf($joining);
    $separation = separationRaise($joining, $recruiter);
    separationWebhook('employee.separation_started', ['rms_reference' => $separation->reference, 'last_working_day' => '2026-12-14'], 'dlv_started');
    actingAs($recruiter);

    Livewire::test(ViewHireSeparation::class, ['record' => $separation->getRouteKey()])->assertActionHidden('withdrawSeparation');

    expect(fn () => app(HireSeparationService::class)->withdraw($separation, $recruiter, 'Changed my mind.'))
        ->toThrow(DomainException::class, "HumIQ has already acted on this separation: ask HumIQ's HR to withdraw the exit there.");
});

test('HumIQ approving the separation is told to whoever raised it, the recruiter and the hiring manager', function (): void {
    $joining = separationHireJoinedOn('2026-12-08');
    $recruiter = separationRecruiterOf($joining);
    $separation = separationRaise($joining, $this->hiringManager);

    separationWebhook('employee.separation_started', ['rms_reference' => $separation->reference, 'last_working_day' => '2026-12-14'], 'dlv_started');

    $approved = "{$joining->candidateApplication->candidate->full_name}: HumIQ has opened exit EX-2026-0007. The employment closes on 14 Dec 2026 and the full and final settlement follows.";

    expect($separation->fresh())->status->toBe(HireSeparationStatus::InProgress)->humiq_exit_number->toBe('EX-2026-0007')
        ->and(bellOf($this->hiringManager)['Separation approved by HumIQ'] ?? null)->toBe($approved)
        ->and(bellOf($recruiter)['Separation approved by HumIQ'] ?? null)->toBe($approved)
        ->and(bellOf($this->recruitersManager))->not->toHaveKey('Separation approved by HumIQ');
});

test('an exit raised in HumIQ is recorded in RMS, and everyone concerned is told', function (): void {
    $joining = separationHireJoinedOn('2026-12-08');
    $recruiter = separationRecruiterOf($joining);
    Mail::fake();

    separationWebhook('employee.separation_started', ['rms_reference' => null, 'raised_by' => 'Neha (HR)', 'last_working_day' => '2026-12-12'], 'dlv_started');

    $title = "High alert: {$joining->candidateApplication->candidate->full_name} left 4 days after joining";

    expect(HireSeparation::query()->sole())
        ->source->toBe(HireSeparationSource::Humiq)->status->toBe(HireSeparationStatus::InProgress)
        ->reason->toBe(SeparationReason::Resignation)->alert->toBe(HireSeparationAlert::High)
        ->and(bellOf($recruiter)[$title] ?? null)->toContain('Raised in HumIQ by Neha (HR)')->toContain('HumIQ exit EX-2026-0007')
        ->and(bellOf($this->hiringManager))->toHaveKey($title)
        ->and(bellOf($this->recruitersManager))->toHaveKey($title)
        ->and(Mail::queued(StaffNoticeMail::class))->toHaveCount(4);
});

test('HumIQ turning the separation down, withdrawing the exit or closing the employment reaches RMS', function (array $events, HireSeparationStatus $status, string $title, string $text): void {
    $joining = separationHireJoinedOn('2026-12-08');
    $recruiter = separationRecruiterOf($joining);
    $separation = separationRaise($joining, $recruiter);

    foreach ($events as $i => [$event, $change]) {
        separationWebhook($event, ['rms_reference' => $separation->reference, ...$change], "dlv_{$i}");
    }

    $title = sprintf($title, $joining->candidateApplication->candidate->full_name);

    expect($separation->fresh()->status)->toBe($status)
        ->and(bellOf($recruiter)[$title] ?? null)->toContain($text);
})->with([
    'not approved' => [[['employee.separation_rejected', ['exit_number' => null, 'note' => 'The person is on leave, not gone.']]], HireSeparationStatus::Rejected, 'Separation not approved by HumIQ', 'The person is on leave, not gone.'],
    'withdrawn in HumIQ' => [[['employee.separation_started', []], ['employee.separation_withdrawn', []]], HireSeparationStatus::Withdrawn, 'Separation withdrawn', 'the separation was withdrawn in HumIQ.'],
    'employment closed' => [[['employee.separation_started', []], ['employee.separation_completed', ['status' => 'completed']]], HireSeparationStatus::Completed, 'Employment closed: %s', 'HumIQ has completed exit EX-2026-0007'],
]);

test('a last working day moved in HumIQ changes how early the person left; an older event changes nothing', function (): void {
    $joining = separationHireJoinedOn('2026-12-08');
    separationRecruiterOf($joining);
    $separation = separationRaise($joining, $this->hiringManager);
    separationWebhook('employee.separation_started', ['rms_reference' => $separation->reference, 'last_working_day' => '2026-12-14'], 'dlv_started', '2026-12-14T08:00:00+00:00');

    separationWebhook('employee.separation_date_changed', ['last_working_day' => '2026-12-26'], 'dlv_moved', '2026-12-14T08:40:00+00:00');
    separationWebhook('employee.separation_date_changed', ['last_working_day' => '2026-12-10'], 'dlv_late', '2026-12-14T08:20:00+00:00');

    expect($separation->fresh())->last_working_day->toDateString()->toBe('2026-12-26')->days_served->toBe(18)->alert->toBe(HireSeparationAlert::Medium);
});

test('a last working day HumIQ really moves is announced once, with the day before it, and staff are not told again', function (): void {
    $joining = separationHireJoinedOn('2026-12-08');
    $recruiter = separationRecruiterOf($joining);
    $separation = separationRaise($joining, $this->hiringManager);
    separationWebhook('employee.separation_started', ['rms_reference' => $separation->reference, 'last_working_day' => '2026-12-14'], 'dlv_started', '2026-12-14T08:00:00+00:00');
    $bells = bellOf($recruiter);
    $announced = [];
    Event::listen(HireSeparationUpdated::class, function (HireSeparationUpdated $event) use (&$announced): void {
        $announced[] = [$event->separationId, $event->change, $event->actorUserId, $event->previousLastWorkingDay];
    });

    separationWebhook('employee.separation_date_changed', ['last_working_day' => '2026-12-26'], 'dlv_moved', '2026-12-14T08:40:00+00:00');
    separationWebhook('employee.separation_date_changed', ['last_working_day' => '2026-12-26'], 'dlv_same', '2026-12-14T08:50:00+00:00');
    separationWebhook('employee.separation_date_changed', ['last_working_day' => '2026-12-10'], 'dlv_late', '2026-12-14T08:20:00+00:00');

    expect($announced)->toBe([[$separation->id, HireSeparationUpdated::DATE_CHANGED, null, '2026-12-14']])
        ->and(bellOf($recruiter))->toBe($bells)
        ->and(bellOf($this->hiringManager))->not->toHaveKey('Separation date changed');
});

test('a separation HumIQ does not take is marked so and may be raised again', function (Closure $refuse): void {
    $joining = separationHireJoinedOn('2026-12-08');
    $recruiter = separationRecruiterOf($joining);
    $refuse();
    $separation = separationRaise($joining, $recruiter);
    $refuse($separation);

    expect($separation->fresh())->status->toBe(HireSeparationStatus::Rejected)->humiq_note->toBe('HumIQ did not take it: No HumIQ employee EMP-0042.')
        ->and(bellOf($recruiter)['HumIQ did not take the separation'] ?? null)->toStartWith("{$joining->candidateApplication->candidate->full_name}: HumIQ did not take it: No HumIQ employee EMP-0042.")
        ->and(separationRaise($joining, $recruiter)->status)->toBe(HireSeparationStatus::AwaitingHumiq);
})->with([
    'refused when sent' => [function (?HireSeparation $separation = null): void {
        $separation === null ? HumiqWorld::fakeHumiq(HumiqWorld::refused(422, 'invalid_payload', 'No HumIQ employee EMP-0042.'), HumiqWorld::accepted()) : null;
    }],
    'refused afterwards' => [function (?HireSeparation $separation = null): void {
        if ($separation === null) {
            return;
        }

        $sent = IntegrationOutboxEvent::query()->where('aggregate_type', 'separation')->sole();
        HumiqWorld::postFixture(test()->humiq->connection, 'handover.rejected', [
            'id' => 'dlv_refused', 'data.event_id' => $sent->event_id, 'data.event_type' => 'separation.raised', 'data.correlation_id' => $sent->event_id,
            'data.application_id' => $separation->candidateApplication->application_code, 'data.message' => 'No HumIQ employee EMP-0042.',
            'data.candidate_id' => null, 'data.offer_id' => null, 'data.handover_reference' => null,
        ])->assertStatus(202);
    }],
]);

test('the separations list shows the hires a person can see, and another\'s separation is not found', function (): void {
    $joining = separationHireJoinedOn('2026-12-08');
    $recruiter = separationRecruiterOf($joining);
    $own = separationRaise($joining, $recruiter);
    $other = HireSeparation::factory()->create();
    actingAs($recruiter);

    Livewire::test(ListHireSeparations::class)->assertCanSeeTableRecords([$own])->assertCanNotSeeTableRecords([$other]);
    $this->get(HireSeparationResource::getUrl('view', ['record' => $other]))->assertNotFound();
});

test('the joining page raises the separation, then shows it instead of offering another', function (): void {
    $joining = separationHireJoinedOn('2026-12-08');
    $recruiter = separationRecruiterOf($joining);
    actingAs($recruiter);

    Livewire::test(ViewCandidateJoining::class, ['record' => $joining->getRouteKey()])
        ->callAction('raiseSeparation', data: ['last_working_day' => '2026-12-14', 'reason' => SeparationReason::Abandoned->value])
        ->assertHasNoActionErrors()
        ->assertRedirect(HireSeparationResource::getUrl('view', ['record' => HireSeparation::query()->sole()]));

    Livewire::test(ViewCandidateJoining::class, ['record' => $joining->getRouteKey()])
        ->assertActionHidden('raiseSeparation')
        ->assertSee('Separation '.HireSeparation::query()->sole()->reference.': left on 14 Dec 2026, 6 days after joining (High alert)');
});
