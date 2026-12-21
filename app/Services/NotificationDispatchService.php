<?php

namespace App\Services;

use App\Enums\ActionPriority;
use App\Mail\StaffNoticeMail;
use App\Models\RecruitmentSetting;
use App\Models\User;
use App\Notifications\StaffDatabaseNotification;
use App\Services\Automation\RecipientResolver;
use App\Services\Identity\StaffAccessService;
use App\Services\Tenancy\TenantCache;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * The only code path allowed to write into the persistent (database) Notification Center —
 * every proactive alert (Section 40) goes through here rather than each caller building its own
 * Filament\Notifications\Notification. Category is conveyed via a `[Category] ...` title prefix +
 * color rather than a bespoke column, so the panel's native database-notifications UI (bell,
 * unread count, mark as read) needs no custom rendering.
 *
 * Phase 6: the Notification Center page reads the same table. `priority` and `meta` (source
 * automation rule/execution, related entity) are stored in viewData alongside the category, so the
 * centre can filter and explain notifications without a second notification store.
 *
 * The notice is in the bell at once: it is written here, with the work it tells of, and never waits for a queue worker
 * (owner, 2026-12-21: with no worker running not one notice had ever arrived). Only the email beside it is queued.
 */
class NotificationDispatchService
{
    /**
     * How long a key is remembered after its notification was dismissed, so that dismissing a notice does not bring it
     * back the next day.
     */
    private const int DEDUPE_DAYS = 30;

    /**
     * @param  Model|null  $recipient  No-ops when null — not every Employee has a User account
     *                                 (e.g. an interviewer who isn't a system user).
     * @param  array{rule_id?: int, execution_id?: int, rule_name?: string, entity_type?: string, entity_id?: int}  $meta
     * @param  bool  $alsoByEmail  for what cannot wait until the person opens the application
     */
    public function alert(
        ?Model $recipient,
        string $category,
        string $title,
        string $body,
        string $color = 'warning',
        ?string $url = null,
        ?string $dedupeKey = null,
        ?ActionPriority $priority = null,
        array $meta = [],
        bool $alsoByEmail = false,
    ): void {
        $recipient = $this->operationalRecipient($recipient);

        if ($recipient === null) {
            return;
        }

        // Phase 8.7 (P83-BACKLOG-010): two alerts sent together would both pass the table check, so the
        // key is claimed atomically first.
        $claim = $dedupeKey !== null ? 'alert-dedupe:'.$recipient->getKey().':'.sha1($dedupeKey) : null;

        if ($claim !== null && ($this->alreadySent($recipient, $dedupeKey) || ! Cache::add(TenantCache::key($claim), true, now()->addDays(self::DEDUPE_DAYS)))) {
            return;
        }

        $priority ??= ActionPriority::fromColor($color);

        $notification = Notification::make()
            ->title("[{$category}] {$title}")
            ->body($body)
            ->color($color)
            ->icon($this->iconFor($color))
            ->viewData(array_filter([
                'dedupeKey' => $dedupeKey,
                'category' => $category,
                'priority' => $priority->value,
                ...$meta,
            ], fn ($value) => $value !== null))
            ->when($url !== null, fn (Notification $notification) => $notification->actions([
                Action::make('view')->button()->url($url)->markAsRead(),
            ]));

        // A notice that cannot be written is reported and given up, so that a later run may send it: it never undoes or
        // stops the work it tells of.
        rescue(
            fn () => $recipient->notifyNow(new StaffDatabaseNotification($notification->getDatabaseMessage())),
            fn () => $claim !== null ? Cache::forget(TenantCache::key($claim)) : null,
        );

        if ($alsoByEmail && $recipient instanceof User) {
            $this->email($recipient, $title, $body, $url);
        }
    }

    /**
     * The client can switch these emails off (Recruitment Configuration). The notice itself is already sent, so a mail
     * server that does not answer is reported and never stops the work that led to it.
     */
    private function email(User $recipient, string $title, string $body, ?string $url): void
    {
        if (blank($recipient->email) || ! RecruitmentSetting::get('notification_email_urgent', true)) {
            return;
        }

        rescue(fn () => Mail::to($recipient->email)->queue((new StaffNoticeMail($title, $body, $url, Branding::tenantName()))->afterCommit()));
    }

    /**
     * Phase 8.4: operational alerts go only to people who can act on them. A staff recipient who is
     * no longer reachable (inactive, separated or deleted employee; suspended or revoked login) is
     * replaced by the nearest reachable manager — who sees that person's work through the
     * hierarchy — and failing that by an HR administrator; with nobody reachable the alert is
     * dropped and logged. A current recipient is unchanged.
     */
    private function operationalRecipient(?Model $recipient): ?Model
    {
        if (! $recipient instanceof User) {
            return $recipient;
        }

        $employee = $recipient->employee()->withTrashed()->first();
        $resolver = app(RecipientResolver::class);

        if ($employee === null ? app(StaffAccessService::class)->permits($recipient) : $resolver->isReachable($employee)) {
            return $recipient;
        }

        $actions = app(RecruiterActionService::class);
        $replacement = ($employee !== null ? $actions->reachableOwner($employee) : null) ?? $actions->fallbackOwner();

        Log::info('identity.notification_rerouted', ['from_user_id' => $recipient->id, 'to_user_id' => $replacement?->user?->id]);

        return $replacement?->user;
    }

    public function alreadySent(Model $recipient, string $dedupeKey): bool
    {
        if (! method_exists($recipient, 'notifications')) {
            return false;
        }

        return $recipient->notifications()
            ->where('data->viewData->dedupeKey', $dedupeKey)
            ->exists();
    }

    private function iconFor(string $color): string
    {
        return match ($color) {
            'success' => 'heroicon-o-check-circle',
            'danger' => 'heroicon-o-exclamation-circle',
            'info' => 'heroicon-o-information-circle',
            default => 'heroicon-o-exclamation-triangle',
        };
    }
}
