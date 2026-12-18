<?php

namespace App\Services\Integrations\Calendar;

use App\Enums\CommunicationChannel;
use App\Enums\MeetingProvider;
use App\Models\AuditLog;
use App\Models\CalendarConnection;
use App\Models\Employee;
use App\Models\Interview;
use App\Models\InterviewCalendarEvent;
use App\Models\InterviewSlotBooking;
use App\Services\Communication\CommunicationPreferenceService;
use App\Services\Integrations\Calendar\Data\CalendarEventData;
use App\Services\Integrations\Calendar\Data\CalendarEventResult;
use App\Services\Integrations\Video\ZoomMeetingProvider;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Mirrors interviews into the interviewer's connected calendar and creates video meetings
 * (Phase 5). The Interview stays authoritative: this only creates/updates/cancels the matching
 * external event (one per interview per provider — retries never duplicate it) and, when a
 * provider returns a meeting, stores its join URL on the interview (never credentials).
 *
 * The event lives where it was created (interview_calendar_events: connection + calendar). When the
 * interview moves to another interviewer, or the interviewer chooses another calendar, the old
 * event is cancelled where it is and a new one is made; cancelling always uses the connection that
 * holds the event, not the current interviewer's.
 *
 * The candidate is invited as an attendee only when their email preference allows it.
 */
class CalendarSyncService
{
    public const int DEFAULT_DURATION_MINUTES = 60;

    public function __construct(
        private readonly CalendarManager $calendars,
        private readonly CalendarConnectionService $connections,
        private readonly CommunicationPreferenceService $preferences,
        private readonly ZoomMeetingProvider $zoom,
    ) {}

    /**
     * @param  string  $action  create | update | cancel (create and update both mean "make the calendar match")
     * @return CalendarEventResult|null null when there is nothing to sync (no connected calendar)
     */
    public function sync(Interview $interview, string $action): ?CalendarEventResult
    {
        $interview->loadMissing('candidateApplication.candidate', 'candidateApplication.requisition.designation', 'interviewer');

        if ($action !== 'cancel') {
            $this->ensureZoomMeeting($interview);
        }

        $target = $action !== 'cancel' && $interview->interviewer !== null ? $this->connections->activeConnectionFor($interview->interviewer) : null;
        $target = $target !== null && $this->provider($target) !== null ? $target : null;

        $result = null;

        // Events of another provider than the target's (or all of them, when cancelling or when the
        // interviewer has no calendar now) are removed where they are.
        foreach ($interview->calendarEvents()->with('connection')->get() as $mapping) {
            if ($target !== null && $mapping->provider === $target->provider) {
                continue;
            }

            $removed = $this->remove($interview, $mapping);

            if ($removed !== null && ! $removed->ok && $removed->retryable) {
                return $removed;
            }

            $result = $removed ?? $result;
        }

        return $target !== null ? $this->mirror($interview, $target) : $result;
    }

    /**
     * Busy intervals of an employee's connected calendar, or [] when none is connected or the
     * provider can't be reached (availability checks must never block on a provider outage).
     *
     * @return array<int, array{start: CarbonInterface, end: CarbonInterface}>
     */
    public function busyTimesFor(Employee $employee, CarbonInterface $start, CarbonInterface $end): array
    {
        $connection = $this->connections->activeConnectionFor($employee);
        $provider = $connection !== null ? $this->provider($connection) : null;

        if ($connection === null || $provider === null) {
            return [];
        }

        try {
            return $provider->busyTimes($this->connections->ensureFreshToken($connection), $start, $end);
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * Creates or updates the interview's event in the target connection's chosen calendar.
     */
    private function mirror(Interview $interview, CalendarConnection $target): CalendarEventResult
    {
        /** @var CalendarProvider $provider */
        $provider = $this->provider($target);
        $calendarId = $target->calendar_id ?: 'primary';

        $mapping = InterviewCalendarEvent::query()->firstOrCreate(
            ['interview_id' => $interview->id, 'provider' => $target->provider],
            ['calendar_connection_id' => $target->id, 'calendar_id' => $calendarId, 'status' => 'pending'],
        );

        $moved = (int) $mapping->calendar_connection_id !== (int) $target->id || $mapping->eventCalendarId() !== $calendarId;

        if ($mapping->external_event_id !== null && $mapping->status !== 'cancelled' && $moved) {
            $removed = $this->cancelWhereItIs($mapping);

            if ($removed !== null && ! $removed->ok && $removed->retryable) {
                $this->record($interview, $mapping, $mapping->connection ?? $target, $removed, 'cancel');

                return $removed;
            }

            AuditLog::record($mapping, 'calendar_event_moved', null, array_filter([
                'provider' => $target->provider,
                'interview_id' => $interview->id,
                'from_connection_id' => $mapping->calendar_connection_id,
                'to_connection_id' => $target->id,
                'old_event_removed' => $removed?->ok ?? false,
            ], fn ($value) => $value !== null));
        }

        if ($moved || $mapping->status === 'cancelled') {
            $mapping->forceFill(['calendar_connection_id' => $target->id, 'calendar_id' => $calendarId, 'external_event_id' => null, 'status' => 'pending'])->save();
        }

        $event = $this->eventData($interview, $target);
        $operation = $mapping->external_event_id !== null ? 'update' : 'create';

        $result = $operation === 'update'
            ? $this->call($target, fn (CalendarConnection $connection) => $provider->updateEvent($connection, $calendarId, $mapping->external_event_id, $event))
            : $this->call($target, fn (CalendarConnection $connection) => $provider->createEvent($connection, $calendarId, $event));

        // The event was deleted from the calendar by hand while the interview stands: make it again.
        if ($operation === 'update' && ! $result->ok && in_array($result->status, [404, 410], true)) {
            $operation = 'create';
            $result = $this->call($target, fn (CalendarConnection $connection) => $provider->createEvent($connection, $calendarId, $event));
        }

        $this->record($interview, $mapping, $target, $result, $operation);

        return $result;
    }

    /**
     * Cancels a mapped event where it lives and records it. Null when there is nothing to do or
     * the calendar holding it can no longer be reached (disconnected, or the provider removed).
     */
    private function remove(Interview $interview, InterviewCalendarEvent $mapping): ?CalendarEventResult
    {
        if ($mapping->status === 'cancelled') {
            return null;
        }

        if ($mapping->external_event_id === null) {
            $mapping->forceFill(['status' => 'cancelled', 'last_error' => null])->save();

            return null;
        }

        $result = $this->cancelWhereItIs($mapping);

        if ($result !== null) {
            /** @var CalendarConnection $connection */
            $connection = $mapping->connection;
            $this->record($interview, $mapping, $connection, $result, 'cancel');
        }

        return $result;
    }

    private function cancelWhereItIs(InterviewCalendarEvent $mapping): ?CalendarEventResult
    {
        $connection = $mapping->connection;
        $provider = $connection !== null && $connection->isActive() ? $this->provider($connection) : null;

        if ($connection === null || $provider === null) {
            return null;
        }

        return $this->call($connection, fn (CalendarConnection $fresh) => $provider->cancelEvent($fresh, $mapping->eventCalendarId(), (string) $mapping->external_event_id));
    }

    /**
     * Runs one provider operation with a fresh token; a token the provider rejects is refreshed
     * and the operation tried once more. A revoked grant gives a final failure (the connection is
     * marked for reconnection); a temporary token failure gives a retryable one.
     *
     * @param  Closure(CalendarConnection): CalendarEventResult  $operation
     */
    private function call(CalendarConnection $connection, Closure $operation): CalendarEventResult
    {
        try {
            $result = $operation($this->connections->ensureFreshToken($connection));

            return $result->tokenRejected() ? $operation($this->connections->refreshRejectedToken($connection)) : $result;
        } catch (CalendarAuthorizationLost $e) {
            return CalendarEventResult::failed($e->getMessage());
        } catch (CalendarProviderUnavailable $e) {
            return CalendarEventResult::failed($e->getMessage(), retryable: true);
        }
    }

    /**
     * @param  string  $operation  create | update | cancel
     */
    private function record(Interview $interview, InterviewCalendarEvent $mapping, CalendarConnection $connection, CalendarEventResult $result, string $operation): void
    {
        DB::transaction(function () use ($interview, $mapping, $connection, $result, $operation): void {
            $mapping->forceFill([
                'external_event_id' => $result->externalEventId ?? $mapping->external_event_id,
                'status' => ! $result->ok ? 'failed' : ($operation === 'cancel' ? 'cancelled' : 'synced'),
                'last_error' => $result->error,
                'synced_at' => $result->ok ? now() : $mapping->synced_at,
            ])->save();

            if ($result->ok && $operation !== 'cancel' && $result->meetingUrl !== null && blank($interview->meeting_link)) {
                $interview->forceFill(['meeting_link' => $result->meetingUrl, 'external_meeting_id' => $result->meetingId])->save();
            }

            $connection->forceFill(['last_synced_at' => now()])->save();

            AuditLog::record($mapping, $result->ok ? match ($operation) {
                'create' => 'calendar_event_created',
                'update' => 'calendar_event_updated',
                default => 'calendar_event_cancelled',
            } : 'calendar_sync_failed', null, array_filter([
                'provider' => $connection->provider,
                'interview_id' => $interview->id,
                'external_event_id' => $mapping->external_event_id,
                'error' => $result->error,
            ]));
        });
    }

    private function provider(CalendarConnection $connection): ?CalendarProvider
    {
        $provider = $this->calendars->find($connection->provider);

        return $provider !== null && $provider->isConfigured() ? $provider : null;
    }

    private function ensureZoomMeeting(Interview $interview): void
    {
        if ($interview->meeting_provider !== MeetingProvider::Zoom || filled($interview->meeting_link) || ! $this->zoom->isConfigured()) {
            return;
        }

        $result = $this->zoom->createMeeting($interview, self::DEFAULT_DURATION_MINUTES);

        if ($result->ok) {
            $interview->forceFill(['meeting_link' => $result->meetingUrl, 'external_meeting_id' => $result->meetingId])->save();
            AuditLog::record($interview, 'video_meeting_created', null, ['provider' => 'zoom', 'meeting_id' => $result->meetingId]);
        }
    }

    /**
     * A self-booked interview lasts as long as its slot; any other interview the default hour.
     */
    private function durationMinutes(Interview $interview): int
    {
        $slot = InterviewSlotBooking::query()->where('interview_id', $interview->id)->latest('booked_at')->first()?->slot;

        return $slot !== null && $slot->starts_at->lt($slot->ends_at)
            ? (int) $slot->starts_at->diffInMinutes($slot->ends_at)
            : self::DEFAULT_DURATION_MINUTES;
    }

    private function eventData(Interview $interview, CalendarConnection $connection): CalendarEventData
    {
        $application = $interview->candidateApplication;
        $candidate = $application->candidate;
        $role = $application->requisition?->designation?->name ?? 'Interview';

        $attendees = array_values(array_filter([
            $this->preferences->blockedReason($candidate, CommunicationChannel::Email) === null ? $candidate->email : null,
        ]));

        return new CalendarEventData(
            title: "Interview: {$candidate->full_name} — {$role} (round {$interview->round_number})",
            start: $interview->scheduled_at,
            end: $interview->scheduled_at->copy()->addMinutes($this->durationMinutes($interview)),
            description: "Interview for {$role}. Reference {$application->application_code}.".($interview->meeting_link ? "\nJoin: {$interview->meeting_link}" : ''),
            location: $interview->location ?? $interview->meeting_link,
            attendees: $attendees,
            requestConference: $interview->meeting_provider?->calendarProvider() === $connection->provider && blank($interview->meeting_link),
            reference: 'interview-'.$interview->id,
        );
    }
}
