<?php

use App\Filament\Resources\CalendarConnections\CalendarConnectionResource;
use App\Filament\Resources\CalendarConnections\Pages\ListCalendarConnections;
use App\Jobs\SyncInterviewCalendarJob;
use App\Models\AuditLog;
use App\Models\CalendarConnection;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\Interview;
use App\Models\InterviewAvailabilitySlot;
use App\Models\InterviewCalendarEvent;
use App\Models\InterviewSlotBooking;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Integrations\Calendar\CalendarConnectionService;
use App\Services\Integrations\Calendar\CalendarSyncService;
use App\Services\Integrations\Calendar\Providers\GoogleCalendarProvider;
use App\Services\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Feature\Tenancy\TenantWorld;

use function Pest\Laravel\actingAs;

/*
 * Google Calendar: OAuth (scopes, callback URL, permissions the account owner withheld), token
 * refresh, event operations and their failures, calendar selection, availability and tenant
 * isolation. Every Google call is faked.
 */

beforeEach(function (): void {
    config(['services.google_calendar' => ['client_id' => 'gid', 'client_secret' => 'gsecret', 'redirect_uri' => null]]);
});

function googleCalendarInterview(Employee $interviewer): Interview
{
    $application = CandidateApplication::factory()->create();
    $application->candidate->update(['email' => 'cand@example.com']);

    return Interview::factory()->create(['candidate_application_id' => $application->id, 'interviewer_id' => $interviewer->id, 'scheduled_at' => now()->addDays(2)->setTime(10, 0), 'meeting_link' => null]);
}

/**
 * @return array<string, string>
 */
function googleConsentQuery(TestResponse $response): array
{
    parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

    return $query;
}

/**
 * @param  array<int, string>  $scopes
 * @return array<string, mixed>
 */
function googleTokenAnswer(array $scopes): array
{
    return ['access_token' => 'plain-access', 'refresh_token' => 'plain-refresh', 'expires_in' => 3600, 'token_type' => 'Bearer', 'scope' => implode(' ', $scopes)];
}

function googleCalendarCallback(string $query = 'state=expected&code=abc'): TestResponse
{
    return test()->withSession(['calendar_oauth_state.google_calendar' => ['state' => 'expected', 'tenant_id' => TenantContext::current()->requireTenant()->getKey()]])
        ->get(route('integrations.calendar.callback', 'google_calendar').'?'.$query);
}

/**
 * Recorded Google requests whose URL contains $needle, in order.
 *
 * @return Collection<int, Request>
 */
function googleCalendarRequests(string $needle): Collection
{
    return collect(Http::recorded())->map(fn (array $pair) => $pair[0])->filter(fn (Request $request) => str_contains($request->url(), $needle))->values();
}

/**
 * @return array<string, mixed>
 */
function googleCalendarListAnswer(): array
{
    return ['items' => [
        ['id' => 'rita@example.com', 'summary' => 'rita@example.com', 'primary' => true, 'accessRole' => 'owner'],
        ['id' => 'team.calendar@group.calendar.google.com', 'summary' => 'Hiring team', 'accessRole' => 'writer'],
    ]];
}

function googleMappedEvent(Interview $interview, CalendarConnection $connection, string $eventId): InterviewCalendarEvent
{
    return InterviewCalendarEvent::query()->create(['interview_id' => $interview->id, 'calendar_connection_id' => $connection->id, 'provider' => 'google_calendar', 'calendar_id' => 'primary', 'external_event_id' => $eventId, 'status' => 'synced']);
}

test('the callback URL is APP_URL + /integrations/calendar/google_calendar/callback, https even when the proxy forwards http', function (): void {
    config(['app.url' => 'https://hiring.example.com']);
    URL::forceRootUrl('https://hiring.example.com');
    URL::forceScheme('http');

    expect(app(CalendarConnectionService::class)->redirectUri('google_calendar'))
        ->toBe('https://hiring.example.com/integrations/calendar/google_calendar/callback');
});

describe('OAuth connect', function (): void {
    beforeEach(function (): void {
        $this->seed(RolePermissionSeeder::class);
        $this->user = User::factory()->create(['employee_id' => Employee::factory()->create()->id]);
        $this->user->assignRole('recruiter');
        actingAs($this->user);
    });

    test('the consent screen asks for exactly the permissions the integration uses, with offline access and the app\'s callback', function (): void {
        $query = googleConsentQuery($this->get(route('integrations.calendar.connect', 'google_calendar')));

        expect(explode(' ', $query['scope']))->toBe(['openid', 'email', GoogleCalendarProvider::SCOPE_EVENTS, GoogleCalendarProvider::SCOPE_FREEBUSY, GoogleCalendarProvider::SCOPE_CALENDAR_LIST])
            ->and($query['redirect_uri'])->toBe(route('integrations.calendar.callback', 'google_calendar'))
            ->and($query['redirect_uri'])->toEndWith('/integrations/calendar/google_calendar/callback')
            ->and($query['client_id'])->toBe('gid')
            ->and($query['access_type'])->toBe('offline')
            ->and($query['prompt'])->toBe('consent')
            ->and($query['state'])->toBe(session('calendar_oauth_state.google_calendar')['state']);
    });

    test('a configured redirect URI that is not the app\'s callback is refused before Google is asked', function (): void {
        config(['services.google_calendar.redirect_uri' => 'https://hiring.example.com/integrations/google-calendar/callback']);
        Http::fake();

        $this->get(route('integrations.calendar.connect', 'google_calendar'))->assertRedirect(CalendarConnectionResource::getUrl());

        expect(session('calendar_oauth_state.google_calendar'))->toBeNull()
            ->and(collect(waitingNotices())->pluck('title')->implode(' '))->toContain('the redirect URI must be '.route('integrations.calendar.callback', 'google_calendar'));
        Http::assertNothingSent();
    });

    test('a configured redirect URI equal to the callback is sent on both legs of the flow', function (): void {
        $callback = route('integrations.calendar.callback', 'google_calendar');
        config(['services.google_calendar.redirect_uri' => $callback]);
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(googleTokenAnswer([GoogleCalendarProvider::SCOPE_EVENTS, GoogleCalendarProvider::SCOPE_FREEBUSY])),
            'openidconnect.googleapis.com/*' => Http::response(['email' => 'rita@example.com']),
        ]);

        expect(googleConsentQuery($this->get(route('integrations.calendar.connect', 'google_calendar')))['redirect_uri'])->toBe($callback);

        googleCalendarCallback()->assertRedirect(CalendarConnectionResource::getUrl());

        Http::assertSent(fn (Request $request) => $request->url() === 'https://oauth2.googleapis.com/token' && $request['grant_type'] === 'authorization_code' && $request['redirect_uri'] === $callback);
        expect(CalendarConnection::query()->sole()->status)->toBe('active');
    });

    test('a connection without permission to edit events stores nothing and gives the grant back to Google', function (): void {
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(googleTokenAnswer(['openid', 'https://www.googleapis.com/auth/userinfo.email', GoogleCalendarProvider::SCOPE_FREEBUSY])),
            'oauth2.googleapis.com/revoke' => Http::response([]),
        ]);

        googleCalendarCallback()->assertRedirect(CalendarConnectionResource::getUrl());

        expect(CalendarConnection::query()->exists())->toBeFalse()
            ->and(collect(waitingNotices())->pluck('title')->implode(' '))->toContain('view and edit events on your calendars');
        Http::assertSent(fn (Request $request) => $request->url() === 'https://oauth2.googleapis.com/revoke' && $request['token'] === 'plain-refresh');
    });

    test('granted permissions are stored; without the calendar list only the primary calendar is offered', function (): void {
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(googleTokenAnswer([GoogleCalendarProvider::SCOPE_EVENTS, GoogleCalendarProvider::SCOPE_FREEBUSY])),
            'openidconnect.googleapis.com/*' => Http::response(['email' => 'rita@example.com']),
        ]);

        googleCalendarCallback()->assertRedirect();
        $connection = CalendarConnection::query()->sole();

        expect($connection->granted_scopes)->toBe([GoogleCalendarProvider::SCOPE_EVENTS, GoogleCalendarProvider::SCOPE_FREEBUSY])
            ->and(app(CalendarConnectionService::class)->availableCalendars($connection))->toBe([['id' => 'primary', 'name' => 'Primary calendar', 'primary' => true]]);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'calendarList'));
    });

    test('a refused consent connects nothing', function (): void {
        Http::fake();

        googleCalendarCallback('state=expected&error=access_denied')->assertRedirect(CalendarConnectionResource::getUrl());

        expect(CalendarConnection::query()->exists())->toBeFalse()
            ->and(collect(waitingNotices())->pluck('title')->all())->toContain('The calendar connection was not authorised.');
        Http::assertNothingSent();
    });

    test('reconnecting with another Google account resets the chosen calendar', function (): void {
        CalendarConnection::factory()->create(['employee_id' => $this->user->employee_id, 'account_email' => 'old@example.com', 'calendar_id' => 'team.calendar@group.calendar.google.com', 'calendar_name' => 'Hiring team']);
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(googleTokenAnswer([GoogleCalendarProvider::SCOPE_EVENTS, GoogleCalendarProvider::SCOPE_FREEBUSY])),
            'openidconnect.googleapis.com/*' => Http::response(['email' => 'new@example.com']),
        ]);

        googleCalendarCallback()->assertRedirect();

        expect(CalendarConnection::query()->sole()->only(['account_email', 'calendar_id', 'calendar_name']))
            ->toBe(['account_email' => 'new@example.com', 'calendar_id' => 'primary', 'calendar_name' => null]);
    });
});

describe('token refresh', function (): void {
    test('a temporary refresh failure keeps the connection active and the job retries', function (string $failure): void {
        Http::fake([
            'oauth2.googleapis.com/token' => match ($failure) {
                'server error' => Http::response(['error' => 'backend_error'], 503),
                'rotated client secret' => Http::response(['error' => 'invalid_client'], 401),
                'network' => fn () => throw new ConnectionException('timed out'),
            },
            'www.googleapis.com/*' => Http::response(['id' => 'never']),
        ]);
        $connection = CalendarConnection::factory()->create(['token_expires_at' => now()->subMinute()]);
        $interview = googleCalendarInterview($connection->employee);

        expect(fn () => app()->call([new SyncInterviewCalendarJob($interview->id, 'create'), 'handle']))->toThrow(RuntimeException::class, 'Temporary calendar provider failure');
        expect($connection->fresh()->status)->toBe('active')
            ->and($connection->fresh()->last_error)->toContain('retried');
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'www.googleapis.com'));
    })->with(['server error', 'rotated client secret', 'network']);

    test('a revoked grant marks the connection for reconnection and is not retried', function (): void {
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.'], 400)]);
        $connection = CalendarConnection::factory()->create(['token_expires_at' => now()->subMinute()]);
        $interview = googleCalendarInterview($connection->employee);

        app()->call([new SyncInterviewCalendarJob($interview->id, 'create'), 'handle']);

        expect($connection->fresh()->status)->toBe('error')
            ->and($interview->calendarEvents()->sole()->status)->toBe('failed')
            ->and($interview->calendarEvents()->sole()->last_error)->toContain('reconnect')
            ->and(AuditLog::query()->where('action', 'calendar_token_refresh_failed')->exists())->toBeTrue();
    });

    test('an access token Google rejects is refreshed and the call made once more', function (): void {
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'fresh-token', 'expires_in' => 3600]),
            'www.googleapis.com/calendar/v3/calendars/*' => Http::sequence()
                ->push(['error' => ['code' => 401, 'message' => 'Invalid Credentials']], 401)
                ->push(['id' => 'evt-401']),
        ]);
        $connection = CalendarConnection::factory()->create();
        $interview = googleCalendarInterview($connection->employee);

        $result = app(CalendarSyncService::class)->sync($interview, 'create');

        $calls = googleCalendarRequests('/calendars/');
        expect($result->ok)->toBeTrue()
            ->and($calls)->toHaveCount(2)
            ->and($calls[1]->hasHeader('Authorization', 'Bearer fresh-token'))->toBeTrue()
            ->and($connection->fresh()->access_token)->toBe('fresh-token')
            ->and($interview->calendarEvents()->sole()->external_event_id)->toBe('evt-401');
    });
});

describe('event operations', function (): void {
    test('a create whose answer was lost finds its own event instead of adding a second one', function (): void {
        Http::fake(fn (Request $request) => $request->method() === 'POST'
            ? Http::response(['error' => ['code' => 409, 'message' => 'The requested identifier already exists.', 'errors' => [['reason' => 'duplicate']]]], 409)
            : Http::response(['id' => basename((string) parse_url($request->url(), PHP_URL_PATH))]));
        $connection = CalendarConnection::factory()->create();
        $interview = googleCalendarInterview($connection->employee);

        $result = app(CalendarSyncService::class)->sync($interview, 'create');

        [$insert, $patch] = googleCalendarRequests('/calendars/')->all();
        expect($insert->method())->toBe('POST')
            ->and($insert['id'])->toMatch('/^re[0-9a-f]{40}$/')
            ->and($patch->method())->toBe('PATCH')
            ->and($patch->url())->toContain('/events/'.$insert['id'].'?')
            ->and($patch['status'])->toBe('confirmed')
            ->and($result->ok)->toBeTrue()
            ->and($interview->calendarEvents()->sole()->external_event_id)->toBe($insert['id']);
    });

    test('an event deleted from Google while the interview stands is made again', function (): void {
        Http::fake(fn (Request $request) => $request->method() === 'PATCH'
            ? Http::response(['error' => ['code' => 404, 'message' => 'Not Found']], 404)
            : Http::response(['id' => 'evt-again']));
        $connection = CalendarConnection::factory()->create();
        $interview = googleCalendarInterview($connection->employee);
        googleMappedEvent($interview, $connection, 'evt-gone');

        $result = app(CalendarSyncService::class)->sync($interview, 'update');

        expect($result->ok)->toBeTrue()
            ->and(googleCalendarRequests('/calendars/')->map(fn (Request $request) => $request->method())->all())->toBe(['PATCH', 'POST'])
            ->and($interview->calendarEvents()->sole()->external_event_id)->toBe('evt-again');
    });

    test('cancelling an event already deleted in Google counts as cancelled', function (int $status): void {
        Http::fake(['www.googleapis.com/*' => Http::response(['error' => ['code' => $status]], $status)]);
        $connection = CalendarConnection::factory()->create();
        $interview = googleCalendarInterview($connection->employee);
        googleMappedEvent($interview, $connection, 'evt-gone');

        $result = app(CalendarSyncService::class)->sync($interview, 'cancel');

        expect($result->ok)->toBeTrue()
            ->and($interview->calendarEvents()->sole()->status)->toBe('cancelled');
    })->with([404, 410]);

    test('a rate-limited answer is retried by the job; a refusal is not', function (string $reason, bool $retried): void {
        Http::fake(['www.googleapis.com/*' => Http::response(['error' => ['code' => 403, 'message' => $reason, 'errors' => [['domain' => 'usageLimits', 'reason' => $reason]]]], 403)]);
        $connection = CalendarConnection::factory()->create();
        $interview = googleCalendarInterview($connection->employee);
        $job = fn () => app()->call([new SyncInterviewCalendarJob($interview->id, 'create'), 'handle']);

        $retried ? expect($job)->toThrow(RuntimeException::class, 'Temporary calendar provider failure') : $job();

        expect($interview->calendarEvents()->sole()->status)->toBe('failed');
    })->with([
        'rate limit' => ['rateLimitExceeded', true],
        'refusal' => ['forbiddenForNonOrganizer', false],
    ]);

    test('moving an interview to another interviewer cancels the event in the old calendar and makes one in the new', function (): void {
        Http::fake(['www.googleapis.com/calendar/v3/calendars/*' => Http::sequence()->push(['id' => 'evt-a'])->push(null, 204)->push(['id' => 'evt-b'])]);
        $first = CalendarConnection::factory()->create();
        $second = CalendarConnection::factory()->create();
        $interview = googleCalendarInterview($first->employee);
        $sync = app(CalendarSyncService::class);

        $sync->sync($interview, 'create');
        lifecycleFixture(fn () => $interview->update(['interviewer_id' => $second->employee_id]));
        $sync->sync($interview->fresh(), 'update');

        $calls = googleCalendarRequests('/calendars/');
        expect($calls->map(fn (Request $request) => $request->method())->all())->toBe(['POST', 'DELETE', 'POST'])
            ->and($calls[1]->url())->toContain('/calendars/primary/events/evt-a')
            ->and($calls[1]->hasHeader('Authorization', 'Bearer '.$first->access_token))->toBeTrue()
            ->and($calls[2]->hasHeader('Authorization', 'Bearer '.$second->access_token))->toBeTrue()
            ->and($interview->calendarEvents()->sole()->only(['calendar_connection_id', 'external_event_id', 'status']))
            ->toBe(['calendar_connection_id' => $second->id, 'external_event_id' => 'evt-b', 'status' => 'synced'])
            ->and(AuditLog::query()->where('action', 'calendar_event_moved')->exists())->toBeTrue();
    });

    test('an interview moved to an interviewer without a calendar is removed from the old interviewer\'s calendar', function (): void {
        Http::fake(['www.googleapis.com/calendar/v3/calendars/*' => Http::sequence()->push(['id' => 'evt-a'])->push(null, 204)]);
        $connection = CalendarConnection::factory()->create();
        $interview = googleCalendarInterview($connection->employee);
        $sync = app(CalendarSyncService::class);

        $sync->sync($interview, 'create');
        lifecycleFixture(fn () => $interview->update(['interviewer_id' => Employee::factory()->create()->id]));
        $sync->sync($interview->fresh(), 'update');

        $calls = googleCalendarRequests('/calendars/');
        expect($calls->map(fn (Request $request) => $request->method())->all())->toBe(['POST', 'DELETE'])
            ->and($calls[1]->hasHeader('Authorization', 'Bearer '.$connection->access_token))->toBeTrue()
            ->and($interview->calendarEvents()->sole()->status)->toBe('cancelled');
    });

    test('a self-booked interview\'s event lasts as long as the booked slot', function (): void {
        Http::fake(['www.googleapis.com/*' => Http::response(['id' => 'evt-slot'])]);
        $connection = CalendarConnection::factory()->create();
        $interview = googleCalendarInterview($connection->employee);
        $slot = InterviewAvailabilitySlot::factory()->create(['interviewer_id' => $connection->employee_id, 'starts_at' => $interview->scheduled_at, 'ends_at' => $interview->scheduled_at->copy()->addMinutes(30)]);
        InterviewSlotBooking::factory()->create(['slot_id' => $slot->id, 'candidate_application_id' => $interview->candidate_application_id, 'candidate_id' => $interview->candidateApplication->candidate_id, 'interview_id' => $interview->id]);

        app(CalendarSyncService::class)->sync($interview, 'create');

        Http::assertSent(fn (Request $request) => $request['end']['dateTime'] === $interview->scheduled_at->copy()->addMinutes(30)->utc()->toIso8601ZuluString());
    });
});

describe('calendar selection and availability', function (): void {
    test('the owner is offered only calendars they can add events to, and can only choose one of them', function (): void {
        Http::fake(['www.googleapis.com/calendar/v3/users/me/calendarList*' => Http::response(googleCalendarListAnswer())]);
        $connection = CalendarConnection::factory()->create();
        $service = app(CalendarConnectionService::class);

        expect($service->availableCalendars($connection))->toBe([
            ['id' => 'rita@example.com', 'name' => 'rita@example.com', 'primary' => true],
            ['id' => 'team.calendar@group.calendar.google.com', 'name' => 'Hiring team', 'primary' => false],
        ]);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'calendarList') && str_contains($request->url(), 'minAccessRole=writer'));

        $service->chooseCalendar($connection, 'team.calendar@group.calendar.google.com');
        expect($connection->fresh()->only(['calendar_id', 'calendar_name']))->toBe(['calendar_id' => 'team.calendar@group.calendar.google.com', 'calendar_name' => 'Hiring team']);

        $service->chooseCalendar($connection, 'rita@example.com');
        expect($connection->fresh()->calendar_id)->toBe('primary');

        expect(fn () => $service->chooseCalendar($connection, 'someone.else@example.com'))->toThrow(DomainException::class, 'Choose one of your calendars');
        expect($connection->fresh()->calendar_id)->toBe('primary');
    });

    test('choosing another calendar moves the interview there at its next change', function (): void {
        Http::fake([
            'www.googleapis.com/calendar/v3/users/me/calendarList*' => Http::response(googleCalendarListAnswer()),
            'www.googleapis.com/calendar/v3/calendars/*' => Http::sequence()->push(['id' => 'evt-primary'])->push(null, 204)->push(['id' => 'evt-team']),
        ]);
        $connection = CalendarConnection::factory()->create();
        $interview = googleCalendarInterview($connection->employee);
        $sync = app(CalendarSyncService::class);

        $sync->sync($interview, 'create');
        app(CalendarConnectionService::class)->chooseCalendar($connection, 'team.calendar@group.calendar.google.com');
        $sync->sync($interview->fresh(), 'update');

        $calls = googleCalendarRequests('/calendars/');
        expect($calls[0]->url())->toContain('/calendars/primary/events')
            ->and($calls[1]->method())->toBe('DELETE')
            ->and($calls[1]->url())->toContain('/calendars/primary/events/evt-primary')
            ->and($calls[2]->method())->toBe('POST')
            ->and($calls[2]->url())->toContain('/calendars/team.calendar%40group.calendar.google.com/events')
            ->and($interview->calendarEvents()->sole()->only(['calendar_id', 'external_event_id']))->toBe(['calendar_id' => 'team.calendar@group.calendar.google.com', 'external_event_id' => 'evt-team']);
    });

    test('free/busy reads the primary and the chosen calendar', function (): void {
        Http::fake(['www.googleapis.com/calendar/v3/freeBusy' => Http::response(['calendars' => [
            'primary' => ['busy' => [['start' => '2026-10-01T10:00:00Z', 'end' => '2026-10-01T11:00:00Z']]],
            'team.calendar@group.calendar.google.com' => ['busy' => [['start' => '2026-10-01T14:00:00Z', 'end' => '2026-10-01T15:00:00Z']]],
        ]])]);
        $connection = CalendarConnection::factory()->create(['calendar_id' => 'team.calendar@group.calendar.google.com']);

        $busy = app(CalendarSyncService::class)->busyTimesFor($connection->employee, Carbon::parse('2026-10-01 00:00:00'), Carbon::parse('2026-10-02 00:00:00'));

        expect(collect($busy)->map(fn (array $interval) => $interval['start']->toIso8601ZuluString())->all())->toBe(['2026-10-01T10:00:00Z', '2026-10-01T14:00:00Z']);
        Http::assertSent(fn (Request $request) => $request['items'] === [['id' => 'primary'], ['id' => 'team.calendar@group.calendar.google.com']]);
    });

    test('free/busy skips a calendar Google cannot read, and gives no busy times when it can read none', function (): void {
        Http::fake(['www.googleapis.com/calendar/v3/freeBusy' => Http::sequence()
            ->push(['calendars' => [
                'primary' => ['busy' => [['start' => '2026-10-01T10:00:00Z', 'end' => '2026-10-01T11:00:00Z']]],
                'gone@group.calendar.google.com' => ['errors' => [['domain' => 'global', 'reason' => 'notFound']], 'busy' => []],
            ]])
            ->push(['calendars' => [
                'primary' => ['errors' => [['domain' => 'global', 'reason' => 'internalError']]],
                'gone@group.calendar.google.com' => ['errors' => [['domain' => 'global', 'reason' => 'notFound']]],
            ]]),
        ]);
        $connection = CalendarConnection::factory()->create(['calendar_id' => 'gone@group.calendar.google.com']);
        $sync = app(CalendarSyncService::class);

        expect($sync->busyTimesFor($connection->employee, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-02')))->toHaveCount(1)
            ->and($sync->busyTimesFor($connection->employee, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-02')))->toBe([]);
    });
});

describe('Calendar Connections page', function (): void {
    beforeEach(function (): void {
        $this->seed(RolePermissionSeeder::class);
        Http::fake([
            'www.googleapis.com/calendar/v3/users/me/calendarList*' => Http::response(googleCalendarListAnswer()),
            'oauth2.googleapis.com/revoke' => Http::response([]),
        ]);
    });

    test('the owner chooses a calendar from the page', function (): void {
        $connection = CalendarConnection::factory()->create();
        actingAs(User::factory()->create(['employee_id' => $connection->employee_id])->assignRole('recruiter'));

        Livewire::test(ListCalendarConnections::class)
            ->callAction(TestAction::make('choose_calendar')->table($connection), data: ['calendar_id' => 'team.calendar@group.calendar.google.com'])
            ->assertNotified('Calendar chosen');

        expect($connection->fresh()->calendar_name)->toBe('Hiring team');
    });

    test('an integration manager can disconnect someone\'s calendar but never browse its calendars', function (): void {
        $connection = CalendarConnection::factory()->create();
        actingAs(User::factory()->create(['employee_id' => Employee::factory()->create()->id])->assignRole('vp_hr'));

        expect(Gate::allows('update', $connection))->toBeTrue()
            ->and(Gate::allows('selectCalendar', $connection))->toBeFalse();

        Livewire::test(ListCalendarConnections::class)
            ->assertActionHidden(TestAction::make('choose_calendar')->table($connection))
            ->assertActionVisible(TestAction::make('disconnect')->table($connection));

        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'calendarList'));
    });

    test('disconnecting gives the grant back to Google and forgets the tokens', function (): void {
        $connection = CalendarConnection::factory()->create();
        $refreshToken = $connection->refresh_token;

        app(CalendarConnectionService::class)->disconnect($connection);

        Http::assertSent(fn (Request $request) => $request->url() === 'https://oauth2.googleapis.com/revoke' && $request['token'] === $refreshToken);
        expect($connection->fresh()->only(['access_token', 'refresh_token', 'status']))->toBe(['access_token' => null, 'refresh_token' => null, 'status' => 'disconnected'])
            ->and(AuditLog::query()->where('action', 'calendar_disconnected')->sole()->getAttribute('changes')['revoked'])->toBeTrue();
    });

    test('a disconnect still forgets the tokens when Google cannot be reached', function (): void {
        Http::fake(fn () => throw new ConnectionException('timed out'));
        $connection = CalendarConnection::factory()->create();

        app(CalendarConnectionService::class)->disconnect($connection);

        expect($connection->fresh()->only(['access_token', 'refresh_token', 'status']))->toBe(['access_token' => null, 'refresh_token' => null, 'status' => 'disconnected'])
            ->and(AuditLog::query()->where('action', 'calendar_disconnected')->sole()->getAttribute('changes')['revoked'])->toBeFalse();
    });
});

describe('tenant isolation', function (): void {
    beforeEach(function (): void {
        $this->bravo = TenantWorld::build(Tenant::factory()->create(['slug' => 'bravo', 'name' => 'Bravo Hiring']), 'BRAVO');
        $this->bravoConnection = TenantContext::current()->run($this->bravo->tenant, fn () => CalendarConnection::factory()->create(['employee_id' => $this->bravo->recruiterEmployee->id, 'connected_at' => now()->addMinute()]));
        $this->actInTenant($this->tenant);
    });

    test('another tenant\'s calendar is never listed, used for its employees or used to test the connection', function (): void {
        Http::fake(['www.googleapis.com/calendar/v3/freeBusy' => Http::response(['calendars' => ['primary' => ['busy' => []]]])]);
        $own = CalendarConnection::factory()->create(['connected_at' => now()]);

        expect(CalendarConnection::query()->pluck('id')->all())->toBe([$own->id])
            ->and(app(CalendarConnectionService::class)->activeConnectionFor($this->bravo->recruiterEmployee))->toBeNull()
            ->and(app(GoogleCalendarProvider::class)->testConnection()->ok)->toBeTrue();

        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer '.$own->access_token));
        Http::assertNotSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer '.$this->bravoConnection->access_token));
    });

    test('a sync job for another tenant\'s interview touches no calendar', function (): void {
        Http::fake();

        app()->call([new SyncInterviewCalendarJob($this->bravo->interview->id, 'create'), 'handle']);

        Http::assertNothingSent();
        expect(TenantContext::current()->run($this->bravo->tenant, fn () => InterviewCalendarEvent::query()->count()))->toBe(0);
    });

    test('the Calendar Connections page lists only this tenant\'s calendars', function (): void {
        $this->seed(RolePermissionSeeder::class);
        $own = CalendarConnection::factory()->create();
        actingAs(User::factory()->create()->assignRole('chro'));

        Livewire::test(ListCalendarConnections::class)
            ->assertCanSeeTableRecords([$own])
            ->assertCanNotSeeTableRecords([$this->bravoConnection]);
    });
});
