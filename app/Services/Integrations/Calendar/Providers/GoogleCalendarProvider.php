<?php

namespace App\Services\Integrations\Calendar\Providers;

use App\Models\CalendarConnection;
use App\Services\Communication\Data\IntegrationTestResult;
use App\Services\Integrations\Calendar\CalendarAuthorizationLost;
use App\Services\Integrations\Calendar\CalendarConnectionService;
use App\Services\Integrations\Calendar\CalendarProvider;
use App\Services\Integrations\Calendar\CalendarProviderUnavailable;
use App\Services\Integrations\Calendar\CalendarScopesNotGranted;
use App\Services\Integrations\Calendar\Data\CalendarEventData;
use App\Services\Integrations\Calendar\Data\CalendarEventResult;
use App\Services\Integrations\Calendar\Data\OAuthTokens;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Google Calendar API v3 adapter (OAuth 2.0 authorization-code flow with offline refresh).
 * Google Meet links are created by requesting conferenceData on the event. Client credentials:
 * config('services.google_calendar'). Tokens are passed in per call from the encrypted
 * CalendarConnection and never logged.
 *
 * Scopes: events and free/busy are required; the calendar list is optional (without it the
 * employee can only use their primary calendar). Google lets the account owner untick each one,
 * so the granted set is checked at the callback and stored on the connection.
 */
class GoogleCalendarProvider implements CalendarProvider
{
    public const string SCOPE_EVENTS = 'https://www.googleapis.com/auth/calendar.events';

    public const string SCOPE_FREEBUSY = 'https://www.googleapis.com/auth/calendar.freebusy';

    public const string SCOPE_CALENDAR_LIST = 'https://www.googleapis.com/auth/calendar.calendarlist.readonly';

    /**
     * Everything the consent screen asks for: identity (non-sensitive), then the calendar scopes.
     */
    public const array SCOPES = ['openid', 'email', self::SCOPE_EVENTS, self::SCOPE_FREEBUSY, self::SCOPE_CALENDAR_LIST];

    /**
     * Scopes without which the integration cannot work, and how the consent screen words them.
     */
    public const array REQUIRED_SCOPES = [
        self::SCOPE_EVENTS => 'view and edit events on your calendars',
        self::SCOPE_FREEBUSY => 'view your availability in your calendars',
    ];

    private const string API = 'https://www.googleapis.com/calendar/v3';

    private const string TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const string REVOKE_URL = 'https://oauth2.googleapis.com/revoke';

    /**
     * 403 reasons that mean "slow down", not "forbidden" (Calendar API error guide).
     */
    private const array RATE_LIMIT_REASONS = ['rateLimitExceeded', 'userRateLimitExceeded', 'quotaExceeded'];

    public function key(): string
    {
        return 'google_calendar';
    }

    public function label(): string
    {
        return 'Google Calendar (with Google Meet)';
    }

    public function category(): string
    {
        return 'calendar';
    }

    public function isConfigured(): bool
    {
        return filled(config('services.google_calendar.client_id')) && filled(config('services.google_calendar.client_secret'));
    }

    public function testConnection(): IntegrationTestResult
    {
        if (! $this->isConfigured()) {
            return new IntegrationTestResult(false, 'Google OAuth client credentials are not configured.');
        }

        $connections = app(CalendarConnectionService::class);

        try {
            $redirect = 'The Google OAuth client must list this authorised redirect URI: '.$connections->redirectUri($this->key());
        } catch (DomainException $e) {
            return new IntegrationTestResult(false, $e->getMessage());
        }

        $connection = CalendarConnection::query()->where('provider', $this->key())->where('status', 'active')->latest('connected_at')->first();

        if ($connection === null) {
            return new IntegrationTestResult(false, 'Credentials are set, but no employee has connected a Google calendar yet — connect one from Calendar Connections, then test again. '.$redirect);
        }

        try {
            $this->busyTimes($connections->ensureFreshToken($connection), now(), now()->addHour());
        } catch (CalendarAuthorizationLost) {
            return new IntegrationTestResult(false, 'Google no longer accepts the connection of '.($connection->account_email ?? 'the latest account').' — that employee must reconnect.');
        } catch (Throwable $e) {
            return new IntegrationTestResult(false, $e->getMessage());
        }

        return new IntegrationTestResult(true, 'Read the availability of '.($connection->account_email ?? 'a connected account').'. '.$redirect);
    }

    public function authorizationUrl(string $state, string $redirectUri): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => config('services.google_calendar.client_id'),
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => implode(' ', self::SCOPES),
            'access_type' => 'offline',
            'prompt' => 'consent',
            'state' => $state,
        ]);
    }

    public function exchangeCode(string $code, string $redirectUri): OAuthTokens
    {
        $response = $this->tokenRequest([
            'code' => $code,
            'client_id' => config('services.google_calendar.client_id'),
            'client_secret' => config('services.google_calendar.client_secret'),
            'redirect_uri' => $redirectUri,
            'grant_type' => 'authorization_code',
        ]);

        if (! $response->successful()) {
            throw new DomainException("Google token exchange failed ({$response->status()}, ".$this->oauthError($response).').');
        }

        $accessToken = (string) $response->json('access_token');
        $granted = $this->grantedScopes($response);
        $missing = $granted === [] ? [] : array_diff_key(self::REQUIRED_SCOPES, array_flip($granted));

        if ($missing !== []) {
            $this->revokeToken($response->json('refresh_token') ?? $accessToken);

            throw new CalendarScopesNotGranted('Google Calendar was not connected: the permission to '.implode(' and to ', $missing).' was not given. Connect again and leave those boxes ticked.');
        }

        return new OAuthTokens($accessToken, $response->json('refresh_token'), now()->addSeconds((int) $response->json('expires_in', 3600)), $this->accountEmail($accessToken), $granted);
    }

    public function refresh(CalendarConnection $connection): OAuthTokens
    {
        if (blank($connection->refresh_token)) {
            throw new CalendarAuthorizationLost('No Google refresh token is stored for this connection.');
        }

        $response = $this->tokenRequest([
            'client_id' => config('services.google_calendar.client_id'),
            'client_secret' => config('services.google_calendar.client_secret'),
            'refresh_token' => $connection->refresh_token,
            'grant_type' => 'refresh_token',
        ]);

        if (! $response->successful()) {
            // invalid_grant: the owner revoked access, or the grant expired. Anything else
            // (invalid_client after a secret rotation, 5xx, 429) is fixed by time or by the
            // operator — the employee's connection must survive it.
            throw $this->oauthError($response) === 'invalid_grant'
                ? new CalendarAuthorizationLost('Google refused the token refresh (invalid_grant).')
                : new CalendarProviderUnavailable("Google token refresh failed ({$response->status()}, ".$this->oauthError($response).').');
        }

        return new OAuthTokens(
            (string) $response->json('access_token'),
            $response->json('refresh_token') ?? $connection->refresh_token,
            now()->addSeconds((int) $response->json('expires_in', 3600)),
            $connection->account_email,
            $this->grantedScopes($response),
        );
    }

    public function revoke(CalendarConnection $connection): bool
    {
        return $this->revokeToken($connection->refresh_token ?? $connection->access_token);
    }

    public function calendars(CalendarConnection $connection): array
    {
        // The calendar list permission is optional: without it only the primary calendar is offered.
        if (! $connection->grantedScope(self::SCOPE_CALENDAR_LIST)) {
            return [['id' => 'primary', 'name' => 'Primary calendar', 'primary' => true]];
        }

        $calendars = [];
        $pageToken = null;

        for ($page = 0; $page < 10; $page++) {
            $response = $this->send(fn () => $this->client($connection)->get(self::API.'/users/me/calendarList', array_filter([
                'minAccessRole' => 'writer',
                'maxResults' => 250,
                'pageToken' => $pageToken,
            ])), 'calendar list');

            foreach ($response->json('items', []) as $item) {
                $calendars[] = [
                    'id' => (string) $item['id'],
                    'name' => (string) ($item['summaryOverride'] ?? $item['summary'] ?? $item['id']),
                    'primary' => (bool) ($item['primary'] ?? false),
                ];
            }

            $pageToken = $response->json('nextPageToken');

            if ($pageToken === null) {
                break;
            }
        }

        return $calendars;
    }

    public function createEvent(CalendarConnection $connection, string $calendarId, CalendarEventData $event): CalendarEventResult
    {
        $eventId = $this->eventId($event);

        $result = $this->eventCall(fn () => $this->client($connection)
            ->post($this->eventsUrl($calendarId).'?'.http_build_query(['conferenceDataVersion' => 1, 'sendUpdates' => 'all']), array_filter([
                'id' => $eventId,
                ...$this->payload($event),
            ], fn ($value) => $value !== null)));

        // 409 "The requested identifier already exists": an earlier attempt created it (its
        // answer was lost), or it was cancelled and the interview is back on this calendar.
        if (! $result->ok && $result->status === 409 && $eventId !== null) {
            return $this->updateEvent($connection, $calendarId, $eventId, $event);
        }

        return $result;
    }

    public function updateEvent(CalendarConnection $connection, string $calendarId, string $externalEventId, CalendarEventData $event): CalendarEventResult
    {
        // status=confirmed restores an event someone deleted in Google while the interview stands.
        return $this->eventCall(fn () => $this->client($connection)
            ->patch($this->eventsUrl($calendarId).'/'.rawurlencode($externalEventId).'?'.http_build_query(['conferenceDataVersion' => 1, 'sendUpdates' => 'all']), [
                ...$this->payload($event),
                'status' => 'confirmed',
            ]));
    }

    public function cancelEvent(CalendarConnection $connection, string $calendarId, string $externalEventId): CalendarEventResult
    {
        try {
            $response = $this->client($connection)->delete($this->eventsUrl($calendarId).'/'.rawurlencode($externalEventId).'?sendUpdates=all');
        } catch (ConnectionException $e) {
            return CalendarEventResult::failed('Google Calendar unreachable: '.$e->getMessage(), retryable: true);
        }

        return $response->successful() || in_array($response->status(), [404, 410], true)
            ? new CalendarEventResult(true, $externalEventId)
            : $this->failure($response);
    }

    public function getEvent(CalendarConnection $connection, string $calendarId, string $externalEventId): CalendarEventResult
    {
        return $this->eventCall(fn () => $this->client($connection)->get($this->eventsUrl($calendarId).'/'.rawurlencode($externalEventId)));
    }

    public function busyTimes(CalendarConnection $connection, CarbonInterface $start, CarbonInterface $end): array
    {
        $calendarIds = array_values(array_unique(['primary', $connection->calendar_id ?: 'primary']));

        $response = $this->send(fn () => $this->client($connection)->post(self::API.'/freeBusy', [
            'timeMin' => $start->copy()->utc()->toIso8601ZuluString(),
            'timeMax' => $end->copy()->utc()->toIso8601ZuluString(),
            'items' => array_map(fn (string $id) => ['id' => $id], $calendarIds),
        ]), 'free/busy');

        // Calendar ids contain dots (…@group.calendar.google.com): never read them with a dot path.
        $calendars = (array) $response->json('calendars', []);
        $failed = array_filter($calendarIds, fn (string $id) => ! isset($calendars[$id]) || ! empty($calendars[$id]['errors']));

        if (count($failed) === count($calendarIds)) {
            throw new CalendarProviderUnavailable('Google free/busy could not be computed for any calendar of this connection.');
        }

        if ($failed !== []) {
            Log::warning('Google free/busy skipped calendars it could not read', ['calendar_connection_id' => $connection->id, 'calendars_skipped' => count($failed)]);
        }

        return collect($calendarIds)
            ->reject(fn (string $id) => in_array($id, $failed, true))
            ->flatMap(fn (string $id) => $calendars[$id]['busy'] ?? [])
            ->map(fn (array $slot) => ['start' => Carbon::parse($slot['start']), 'end' => Carbon::parse($slot['end'])])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(CalendarEventData $event): array
    {
        return array_filter([
            'summary' => $event->title,
            'description' => $event->description,
            'location' => $event->location,
            'start' => ['dateTime' => $event->start->copy()->utc()->toIso8601ZuluString(), 'timeZone' => 'UTC'],
            'end' => ['dateTime' => $event->end->copy()->utc()->toIso8601ZuluString(), 'timeZone' => 'UTC'],
            'attendees' => array_map(fn (string $email) => ['email' => $email], $event->attendees),
            'conferenceData' => $event->requestConference ? ['createRequest' => ['requestId' => $event->reference !== '' ? $event->reference : (string) Str::uuid(), 'conferenceSolutionKey' => ['type' => 'hangoutsMeet']]] : null,
        ], fn ($value) => $value !== null);
    }

    /**
     * A stable event id per interview, so a create retried after a lost answer finds the event
     * it already made (409) instead of adding a second one. Google ids use base32hex (a–v, 0–9);
     * hex is a subset. Keyed by the app key, so two installations never claim each other's events.
     */
    private function eventId(CalendarEventData $event): ?string
    {
        return $event->reference === '' ? null : 're'.substr(hash_hmac('sha256', $event->reference, (string) config('app.key')), 0, 40);
    }

    private function eventCall(callable $call): CalendarEventResult
    {
        try {
            /** @var Response $response */
            $response = $call();
        } catch (ConnectionException $e) {
            return CalendarEventResult::failed('Google Calendar unreachable: '.$e->getMessage(), retryable: true);
        }

        if (! $response->successful()) {
            return $this->failure($response);
        }

        return new CalendarEventResult(
            true,
            $response->json('id'),
            $response->json('hangoutLink') ?? collect($response->json('conferenceData.entryPoints', []))->firstWhere('entryPointType', 'video')['uri'] ?? null,
            $response->json('conferenceData.conferenceId'),
        );
    }

    private function failure(Response $response): CalendarEventResult
    {
        $status = $response->status();
        $retryable = $response->serverError()
            || in_array($status, [401, 429], true)
            || ($status === 403 && in_array($response->json('error.errors.0.reason'), self::RATE_LIMIT_REASONS, true));

        return CalendarEventResult::failed('Google Calendar error '.$status.': '.($response->json('error.message') ?? 'unknown'), $retryable, $status);
    }

    /**
     * A read call (calendar list, free/busy) that must succeed: temporary and permanent failures
     * alike surface as CalendarProviderUnavailable for the caller to report.
     */
    private function send(callable $call, string $operation): Response
    {
        try {
            /** @var Response $response */
            $response = $call();
        } catch (ConnectionException) {
            throw new CalendarProviderUnavailable("Google {$operation} unreachable.");
        }

        if (! $response->successful()) {
            throw new CalendarProviderUnavailable("Google {$operation} failed ({$response->status()}).");
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>  $form
     */
    private function tokenRequest(array $form): Response
    {
        try {
            return Http::asForm()->timeout(15)->post(self::TOKEN_URL, $form);
        } catch (ConnectionException) {
            throw new CalendarProviderUnavailable('Google token endpoint unreachable.');
        }
    }

    /**
     * @return array<int, string> empty when Google did not report the granted scopes
     */
    private function grantedScopes(Response $response): array
    {
        return array_values(array_filter(explode(' ', (string) $response->json('scope', ''))));
    }

    private function accountEmail(string $accessToken): ?string
    {
        try {
            return Http::withToken($accessToken)->timeout(10)->get('https://openidconnect.googleapis.com/v1/userinfo')->json('email');
        } catch (Throwable) {
            return null;
        }
    }

    private function revokeToken(?string $token): bool
    {
        if (blank($token)) {
            return false;
        }

        try {
            return Http::asForm()->timeout(10)->post(self::REVOKE_URL, ['token' => $token])->successful();
        } catch (ConnectionException) {
            return false;
        }
    }

    private function oauthError(Response $response): string
    {
        $error = $response->json('error');

        return is_string($error) ? $error : 'unknown';
    }

    private function client(CalendarConnection $connection): PendingRequest
    {
        return Http::withToken((string) $connection->access_token)->timeout(15);
    }

    private function eventsUrl(string $calendarId): string
    {
        return self::API.'/calendars/'.rawurlencode($calendarId).'/events';
    }
}
