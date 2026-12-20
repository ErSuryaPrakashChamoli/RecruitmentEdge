<?php

namespace App\Services\Notices;

use App\Enums\ActionPriority;
use App\Models\RecruitmentRequisition;
use App\Models\User;
use App\Services\Automation\AutomationLinks;
use App\Services\NotificationDispatchService;
use Illuminate\Database\Eloquent\Model;

/**
 * Sends one notice to the people it concerns, through NotificationDispatchService: each person once, never the one who
 * made the change, and with a link only for those who may open the record.
 */
class StaffNotices
{
    public function __construct(private readonly NotificationDispatchService $notifications) {}

    /**
     * @param  iterable<User|null>  $people
     * @param  Model|string|null  $about  the record the notice links to, or the address of a list everybody told may open
     * @param  string  $key  the same key is never sent to the same person twice
     * @param  int|null  $actorUserId  the login that made the change, who is not told of it
     * @param  bool  $alsoByEmail  for decisions others wait for, and for what is about to go wrong
     */
    public function tell(
        iterable $people,
        string $category,
        string $title,
        string $body,
        string $color,
        Model|string|null $about,
        string $key,
        ?int $actorUserId = null,
        ?ActionPriority $priority = null,
        bool $alsoByEmail = false,
    ): void {
        collect($people)
            ->filter(fn (?User $user): bool => $user !== null && $user->id !== $actorUserId)
            ->unique('id')
            ->each(fn (User $user) => $this->notifications->alert(
                $user,
                $category,
                $title,
                $body,
                $color,
                is_string($about) ? $about : self::linkFor($user, $about),
                $key,
                $priority,
                alsoByEmail: $alsoByEmail,
            ));
    }

    public static function linkFor(User $user, ?Model $about): ?string
    {
        return $about !== null && $user->can('view', $about) ? AutomationLinks::for($about) : null;
    }

    /**
     * "REQ-1 (Sales Executive)", or the code alone when the requisition names no position.
     */
    public static function position(?RecruitmentRequisition $requisition): string
    {
        return match (true) {
            $requisition === null => 'a requisition',
            $requisition->designation === null => $requisition->code,
            default => "{$requisition->code} ({$requisition->designation->name})",
        };
    }

    /**
     * A reason as the end of a sentence, or nothing when none was given.
     */
    public static function reason(?string $text): string
    {
        return filled($text) ? ' Reason: '.str(trim((string) $text))->squish()->limit(200)->finish('.') : '';
    }
}
