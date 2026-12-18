<?php

namespace App\Services\Integrations\Calendar;

use App\Models\CalendarConnection;
use App\Services\Integrations\Calendar\Data\CalendarEventData;
use App\Services\Integrations\Calendar\Data\CalendarEventResult;
use App\Services\Integrations\Calendar\Data\OAuthTokens;
use App\Services\Integrations\Contracts\Integration;
use Carbon\CarbonInterface;

/**
 * External calendar adapter (Phase 5; supersedes the Phase 4 AI CalendarProviderInterface
 * extension point for interview sync). The internal scheduling engine (InterviewService /
 * InterviewSchedulingService) stays authoritative — adapters only mirror interviews into an
 * interviewer's calendar and report their busy times. All vendor HTTP calls live in
 * implementations under Calendar/Providers.
 */
interface CalendarProvider extends Integration
{
    public function authorizationUrl(string $state, string $redirectUri): string;

    /**
     * @throws CalendarScopesNotGranted when the account owner withheld a required permission
     */
    public function exchangeCode(string $code, string $redirectUri): OAuthTokens;

    /**
     * @throws CalendarAuthorizationLost when the grant was revoked or expired (reconnect needed)
     * @throws CalendarProviderUnavailable on a temporary failure (try again later)
     */
    public function refresh(CalendarConnection $connection): OAuthTokens;

    /**
     * Best-effort revocation of the app's access to the account (on disconnect). False when the
     * provider has no per-grant revocation or could not be reached.
     */
    public function revoke(CalendarConnection $connection): bool;

    /**
     * Calendars the account owner can add events to.
     *
     * @return array<int, array{id: string, name: string, primary: bool}>
     *
     * @throws CalendarProviderUnavailable
     */
    public function calendars(CalendarConnection $connection): array;

    public function createEvent(CalendarConnection $connection, string $calendarId, CalendarEventData $event): CalendarEventResult;

    public function updateEvent(CalendarConnection $connection, string $calendarId, string $externalEventId, CalendarEventData $event): CalendarEventResult;

    /**
     * Succeeds when the event is gone already (deleted in the calendar by hand).
     */
    public function cancelEvent(CalendarConnection $connection, string $calendarId, string $externalEventId): CalendarEventResult;

    public function getEvent(CalendarConnection $connection, string $calendarId, string $externalEventId): CalendarEventResult;

    /**
     * Busy intervals in [$start, $end] across the account's primary and selected calendars.
     *
     * @return array<int, array{start: CarbonInterface, end: CarbonInterface}>
     *
     * @throws CalendarProviderUnavailable
     */
    public function busyTimes(CalendarConnection $connection, CarbonInterface $start, CarbonInterface $end): array;
}
