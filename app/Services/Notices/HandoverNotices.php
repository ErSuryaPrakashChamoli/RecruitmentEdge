<?php

namespace App\Services\Notices;

use App\Enums\HumiqEventType;
use App\Enums\HumiqHandoverStatus;
use App\Filament\Pages\HumiqIntegration;
use App\Models\CandidateApplication;
use App\Models\CandidateJoining;
use App\Models\HumiqHandover;
use App\Models\IntegrationDocumentTransfer;
use App\Models\IntegrationOutboxEvent;
use App\Models\User;
use App\Services\Integrations\Humiq\HumiqCorrection;
use App\Services\Integrations\Humiq\HumiqHandovers;
use App\Services\Metrics\MetricPeriod;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Tells the recruiter, and whoever may hand the person over, when a hand-over to HumIQ needs something from them: each
 * their own part, as a recruiter corrects but may not send. While HumIQ's own team has to act, nobody here is told. Sent
 * once the change is committed, and by email too, as a new joiner is waiting.
 */
class HandoverNotices
{
    private const string CATEGORY = 'Joining';

    public function __construct(
        private readonly StaffNotices $notices,
        private readonly StaffAudience $audience,
        private readonly HumiqHandovers $handovers,
    ) {}

    public function stopped(HumiqHandover $handover): void
    {
        $isRefused = $handover->status === HumiqHandoverStatus::Rejected;

        if (! $isRefused && $handover->action_by !== 'sender') {
            return;
        }

        $why = collect((array) $handover->reasons)->pluck('message')->filter()->unique()->implode(' ');

        $this->tellEachTheirPart(
            $handover->candidateApplication,
            $handover,
            $isRefused ? 'Hand-over refused by HumIQ' : 'Hand-over waiting for you',
            "HumIQ did not take over {$handover->candidate->full_name} yet.".StaffNotices::reason($why),
            'Once it is corrected, send the hand-over again.',
            fn (string $sender): string => "Correct it, then press \"Ask to send to HumIQ again\" on the joining: {$sender} is told to send it.",
            'danger',
            "handover-{$handover->id}-{$handover->status->value}-{$handover->last_acknowledged_at?->getTimestamp()}",
        );
    }

    public function documentCorrection(IntegrationDocumentTransfer $transfer, string $correction): void
    {
        $event = IntegrationOutboxEvent::query()->find($transfer->integration_outbox_id);
        $application = CandidateApplication::query()->find($event?->candidate_application_id);

        if ($application === null) {
            return;
        }

        $handover = HumiqHandover::query()->where('candidate_application_id', $application->id)->latest('id')->first();
        $recruiter = $application->recruiter?->user;
        $senders = $this->senders($application, $handover);

        $next = match (true) {
            $handover !== null && ! $handover->status->isOpen() => 'The hand-over is closed, so RMS sends nothing more: give the new copy to HumIQ\'s HR directly.',
            $handover === null => 'Ask for a new copy and verify it: it goes to HumIQ with the hand-over.',
            $recruiter === null || $this->mayHandOver($recruiter, $application) => 'Ask for a new copy, verify it and send the hand-over again.',
            default => "Ask for a new copy and verify it. {$this->named($senders)} is then told to send it to HumIQ.",
        };

        DB::afterCommit(fn () => $this->notices->tell(
            $recruiter !== null ? [$recruiter] : $senders,
            self::CATEGORY,
            'HumIQ asks for a new copy of a document',
            HumiqCorrection::documentName((string) $transfer->document_type)." of {$application->candidate->full_name}: ".str($correction)->squish()->limit(200)->finish('.')." {$next}",
            'warning',
            $application->joining ?? $application,
            "handover-document-{$application->id}-".sha1($transfer->document_id.$transfer->sha256.$correction),
            alsoByEmail: true,
        ));
    }

    /**
     * @param  Collection<int, HumiqCorrection>  $corrections  all of them replaced
     */
    public function correctionsReady(HumiqHandover $handover, Collection $corrections, ?int $uploadedByUserId): void
    {
        $application = $handover->candidateApplication;
        $uploader = $uploadedByUserId !== null ? User::query()->find($uploadedByUserId) : null;

        // Whoever uploaded it and may hand over sees the button on the same page.
        if ($application === null || ($uploader !== null && $this->mayHandOver($uploader, $application))) {
            return;
        }

        $documents = $corrections->map->document()->unique()->join(', ', ' and ');
        $asked = $corrections->map(fn (HumiqCorrection $correction): string => $correction->request->sha256.$correction->request->correction_requested_at?->getTimestamp())->sort()->implode('|');

        $this->notices->tell(
            $this->senders($application, $handover),
            self::CATEGORY,
            'New copies are ready for HumIQ',
            "{$application->candidate->full_name}: the new copy HumIQ asked for is in RMS ({$documents}). Send the hand-over again, so that HumIQ receives it.",
            'warning',
            $application->joining,
            "handover-documents-ready-{$handover->id}-".sha1($asked),
            $uploadedByUserId,
            alsoByEmail: true,
        );
    }

    /**
     * Verified documents HumIQ has not got (HumiqLateDocuments), told once for the same files.
     *
     * @param  Collection<int, string>  $documents  their names
     */
    public function documentsOwed(HumiqHandover $handover, Collection $documents, string $files, ?int $exceptUserId, bool $byEmail): void
    {
        $application = $handover->candidateApplication;

        if ($application === null) {
            return;
        }

        $button = $handover->status === HumiqHandoverStatus::Joined ? 'Send missing documents to HumIQ' : 'Send hand-over to HumIQ again';

        DB::afterCommit(fn () => $this->notices->tell(
            $this->senders($application, $handover),
            self::CATEGORY,
            'HumIQ has not got every document',
            "{$application->candidate->full_name}: {$documents->join(', ', ' and ')} verified in RMS, but not in HumIQ. Press \"{$button}\" on the joining.",
            'warning',
            $application->joining ?? $application,
            "handover-documents-owed-{$handover->id}-".sha1($files),
            $exceptUserId,
            alsoByEmail: $byEmail,
        ));
    }

    /**
     * The recruiter finished their part and asks for the hand-over; once a day at most.
     *
     * @return Collection<int, User> who was asked
     */
    public function askedToHandOver(CandidateJoining $joining, ?HumiqHandover $handover, User $actor): Collection
    {
        $application = $joining->candidateApplication;
        $senders = $this->senders($application, $handover)->reject(fn (User $user): bool => $user->is($actor))->values();

        $this->notices->tell(
            $senders,
            self::CATEGORY,
            $handover !== null ? 'Hand-over to send to HumIQ again' : 'Ready to hand over to HumIQ',
            $handover !== null
                ? "{$actor->name} corrected what HumIQ sent back for {$application->candidate->full_name} and asks you to send the hand-over again."
                : "{$actor->name} asks you to hand {$application->candidate->full_name} over to HumIQ. Joining date: {$joining->expected_doj?->format('d M Y')}.",
            'warning',
            $joining,
            "handover-asked-{$joining->id}-{$handover?->last_acknowledged_at?->getTimestamp()}-".MetricPeriod::now()->toDateString(),
            $actor->id,
            alsoByEmail: true,
        );

        return $senders;
    }

    /**
     * A failed send stays on the HumIQ page until somebody tries it again, so whoever manages the connection hears of it
     * once a day. A hand-over that failed also concerns the people waiting for it.
     */
    public function sendFailed(IntegrationOutboxEvent $event): void
    {
        $today = MetricPeriod::now()->toDateString();

        DB::afterCommit(fn () => $this->notices->tell(
            $this->audience->withPermission('integrations.manage'),
            'Integrations',
            'A change did not reach HumIQ',
            "\"{$event->event_type->label()}\" for {$event->application_reference} could not be sent. Later changes for the same candidate wait until it is retried or dismissed.",
            'danger',
            HumiqIntegration::getUrl(),
            "humiq-send-failed-{$today}",
            alsoByEmail: true,
        ));

        $application = CandidateApplication::query()->where('application_code', $event->application_reference)->first();

        if ($event->event_type === HumiqEventType::CandidateHandedOver && $application !== null) {
            $this->tellEachTheirPart(
                $application,
                HumiqHandover::query()->whereKey($event->aggregate_id)->first(),
                'Hand-over did not reach HumIQ',
                "{$application->candidate->full_name} could not be handed over to HumIQ.",
                'The administrator of the HumIQ connection has to send it again.',
                fn (): string => 'The administrator of the HumIQ connection has to send it again.',
                'danger',
                "handover-failed-{$event->id}",
            );
        }
    }

    public function dateChanged(CandidateJoining $joining, ?CarbonInterface $from, CarbonInterface $to): void
    {
        $application = $joining->candidateApplication;

        DB::afterCommit(fn () => $this->notices->tell(
            [$application->recruiter?->user],
            self::CATEGORY,
            'Joining date changed in HumIQ',
            "{$application->candidate->full_name} now joins on {$to->format('d M Y')}".($from !== null ? " instead of {$from->format('d M Y')}" : '').'.',
            'warning',
            $joining,
            "joining-date-changed-{$joining->id}-{$to->toDateString()}",
        ));
    }

    /**
     * The recruiter and whoever may hand over read the same news, and after it what is theirs to do.
     *
     * @param  Closure(string): string  $forRecruiter  what a recruiter who may not hand over does, given the name of who may
     */
    private function tellEachTheirPart(?CandidateApplication $application, ?HumiqHandover $handover, string $title, string $news, string $forSender, Closure $forRecruiter, string $color, string $key): void
    {
        if ($application === null) {
            return;
        }

        DB::afterCommit(function () use ($application, $handover, $title, $news, $forSender, $forRecruiter, $color, $key): void {
            $senders = $this->senders($application, $handover);
            [$maySend, $mayNot] = $senders->concat([$application->recruiter?->user])->filter()->unique('id')
                ->partition(fn (User $user): bool => $this->mayHandOver($user, $application));

            foreach ([[$maySend, $forSender], [$mayNot, $forRecruiter($this->named($senders))]] as [$people, $part]) {
                $this->notices->tell($people, self::CATEGORY, $title, "{$news} {$part}", $color, $application->joining ?? $application, $key, alsoByEmail: true);
            }
        });
    }

    /**
     * Whoever handed the person over last, while they still may; else the recruiter's nearest manager who may.
     *
     * @return Collection<int, User>
     */
    private function senders(CandidateApplication $application, ?HumiqHandover $handover): Collection
    {
        $approver = $handover?->approver;

        return $approver !== null && $this->audience->isHere($approver) && $this->mayHandOver($approver, $application)
            ? collect([$approver])
            : $this->audience->nearestWhoMay($application->recruiter_id, 'offers.release', fn (User $user): bool => $this->mayHandOver($user, $application));
    }

    /**
     * @param  Collection<int, User>  $senders
     */
    private function named(Collection $senders): string
    {
        return $senders->count() === 1 ? $senders->first()->name : 'Your manager';
    }

    private function mayHandOver(User $user, CandidateApplication $application): bool
    {
        return $application->joining !== null && $this->handovers->mayApprove($user, $application->joining);
    }
}
