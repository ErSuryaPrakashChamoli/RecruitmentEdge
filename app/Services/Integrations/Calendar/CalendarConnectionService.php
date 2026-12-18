<?php

namespace App\Services\Integrations\Calendar;

use App\Models\AuditLog;
use App\Models\CalendarConnection;
use App\Models\Employee;
use DomainException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Connecting an employee's external calendar via OAuth (Phase 5), keeping its tokens fresh,
 * choosing the calendar interviews go to, and disconnecting it. Tokens go straight into the
 * encrypted CalendarConnection columns and are never logged; connect/disconnect/refresh failures
 * are audited without secrets.
 *
 * A refresh the provider refuses for good (invalid_grant: access revoked or expired) marks the
 * connection for reconnection; a temporary failure (network, 5xx, rate limit, a mistyped client
 * secret) leaves it active and is retried.
 */
class CalendarConnectionService
{
    /**
     * The optional configured redirect URI per provider. When set it must equal the app's own
     * callback URL, exactly as the provider compares them.
     */
    public const array REDIRECT_URI_CONFIG = [
        'google_calendar' => 'services.google_calendar.redirect_uri',
    ];

    public function __construct(private readonly CalendarManager $calendars) {}

    /**
     * The callback URL sent to the provider (and registered with it): APP_URL +
     * /integrations/calendar/{provider}/callback. Outside local development it takes APP_URL's
     * scheme too, not the request's: behind a TLS-terminating proxy the app may see http while
     * the provider has the https URI registered (generated URLs otherwise follow the request's
     * scheme for signed links — this callback is not signed).
     */
    public function redirectUri(string $provider): string
    {
        $callback = route('integrations.calendar.callback', $provider);
        $scheme = parse_url((string) config('app.url'), PHP_URL_SCHEME);

        if (! app()->environment('local') && in_array($scheme, ['http', 'https'], true)) {
            $callback = (string) preg_replace('#^https?://#', $scheme.'://', $callback);
        }

        $key = self::REDIRECT_URI_CONFIG[$provider] ?? null;
        $configured = $key !== null ? config($key) : null;

        if (filled($configured) && $configured !== $callback) {
            throw new DomainException("The calendar connection is misconfigured: the redirect URI must be {$callback}. Ask an administrator to correct it.");
        }

        return $callback;
    }

    /**
     * @return array{url: string, state: string}
     */
    public function authorizationRequest(string $provider): array
    {
        $adapter = $this->configured($provider);
        $state = Str::random(40);

        return ['url' => $adapter->authorizationUrl($state, $this->redirectUri($provider)), 'state' => $state];
    }

    /**
     * @throws CalendarScopesNotGranted
     */
    public function complete(Employee $employee, string $provider, string $code): CalendarConnection
    {
        $tokens = $this->configured($provider)->exchangeCode($code, $this->redirectUri($provider));

        $connection = CalendarConnection::query()->firstOrNew(['employee_id' => $employee->id, 'provider' => $provider]);
        $refreshToken = $tokens->refreshToken ?? $connection->refresh_token;

        if (blank($refreshToken)) {
            throw new DomainException('The calendar did not grant offline access. Please connect it again.');
        }

        // Another account than before: its calendars are not the ones chosen earlier.
        if ($connection->exists && $connection->account_email !== $tokens->accountEmail) {
            $connection->fill(['calendar_id' => 'primary', 'calendar_name' => null]);
        }

        $connection->fill([
            'account_email' => $tokens->accountEmail,
            'access_token' => $tokens->accessToken,
            'refresh_token' => $refreshToken,
            'token_expires_at' => $tokens->expiresAt,
            'granted_scopes' => $tokens->scopes !== [] ? $tokens->scopes : null,
            'status' => 'active',
            'last_error' => null,
            'connected_at' => now(),
        ])->save();

        AuditLog::record($connection, 'calendar_connected', null, ['provider' => $provider, 'account_email' => $tokens->accountEmail]);

        return $connection;
    }

    /**
     * Revokes the app's access at the provider where it can (best effort), then forgets the
     * tokens. Events already in the calendar stay there.
     */
    public function disconnect(CalendarConnection $connection): void
    {
        $adapter = $this->calendars->find($connection->provider);
        $revoked = $adapter !== null && $adapter->isConfigured() && $connection->isActive() && $adapter->revoke($connection);

        $connection->forceFill(['access_token' => null, 'refresh_token' => null, 'status' => 'disconnected', 'token_expires_at' => null])->save();

        AuditLog::record($connection, 'calendar_disconnected', null, ['provider' => $connection->provider, 'revoked' => $revoked]);
    }

    /**
     * Refreshes an expired access token in place.
     *
     * @throws CalendarAuthorizationLost the connection is now marked `error` (reconnect needed)
     * @throws CalendarProviderUnavailable temporary; the connection stays active
     */
    public function ensureFreshToken(CalendarConnection $connection): CalendarConnection
    {
        if (! $connection->tokenExpired()) {
            return $connection;
        }

        try {
            $tokens = $this->configured($connection->provider)->refresh($connection);
        } catch (CalendarAuthorizationLost $e) {
            $connection->forceFill(['status' => 'error', 'last_error' => 'Access was revoked or has expired — reconnect this calendar.'])->save();
            AuditLog::record($connection, 'calendar_token_refresh_failed', null, ['provider' => $connection->provider, 'error' => class_basename($e)]);
            Log::warning('Calendar token refresh refused', ['calendar_connection_id' => $connection->id, 'provider' => $connection->provider]);

            throw new CalendarAuthorizationLost('The calendar connection has expired or was revoked; the employee must reconnect it.', previous: $e);
        } catch (CalendarProviderUnavailable $e) {
            $connection->forceFill(['last_error' => 'Token refresh failed temporarily; it will be retried.'])->save();
            Log::warning('Calendar token refresh failed temporarily', ['calendar_connection_id' => $connection->id, 'provider' => $connection->provider]);

            throw $e;
        }

        $connection->forceFill([
            'access_token' => $tokens->accessToken,
            'refresh_token' => $tokens->refreshToken,
            'token_expires_at' => $tokens->expiresAt,
            'granted_scopes' => $tokens->scopes !== [] ? $tokens->scopes : $connection->granted_scopes,
            'last_error' => null,
        ])->save();

        return $connection;
    }

    /**
     * The provider refused an access token that had not expired yet (revoked, or a clock skew):
     * refresh it now.
     */
    public function refreshRejectedToken(CalendarConnection $connection): CalendarConnection
    {
        $connection->forceFill(['token_expires_at' => null]);

        return $this->ensureFreshToken($connection);
    }

    /**
     * Calendars the employee can choose for their interviews (only calendars they may add events to).
     *
     * @return array<int, array{id: string, name: string, primary: bool}>
     */
    public function availableCalendars(CalendarConnection $connection): array
    {
        if (! $connection->isActive()) {
            throw new DomainException('Reconnect this calendar first.');
        }

        try {
            return $this->configured($connection->provider)->calendars($this->ensureFreshToken($connection));
        } catch (CalendarProviderUnavailable) {
            throw new DomainException('The calendar list could not be loaded. Please try again in a minute.');
        }
    }

    /**
     * Interviews mirrored from now on go to this calendar; events already mirrored move there at
     * their next change (CalendarSyncService).
     */
    public function chooseCalendar(CalendarConnection $connection, string $calendarId): CalendarConnection
    {
        $calendar = collect($this->availableCalendars($connection))
            ->first(fn (array $calendar) => $calendar['id'] === $calendarId || ($calendarId === 'primary' && $calendar['primary']));

        if ($calendar === null) {
            throw new DomainException('Choose one of your calendars that you can add events to.');
        }

        $connection->forceFill([
            'calendar_id' => $calendar['primary'] ? 'primary' : $calendar['id'],
            'calendar_name' => $calendar['name'],
        ])->save();

        AuditLog::record($connection, 'calendar_selected', null, ['provider' => $connection->provider, 'primary' => $calendar['primary']]);

        return $connection;
    }

    public function activeConnectionFor(Employee $employee): ?CalendarConnection
    {
        return CalendarConnection::query()
            ->where('employee_id', $employee->id)
            ->where('status', 'active')
            ->latest('connected_at')
            ->first();
    }

    private function configured(string $provider): CalendarProvider
    {
        $adapter = $this->calendars->find($provider);

        if ($adapter === null || ! $adapter->isConfigured()) {
            throw new DomainException('This calendar provider is not configured. Ask an administrator to add its OAuth credentials.');
        }

        return $adapter;
    }
}
