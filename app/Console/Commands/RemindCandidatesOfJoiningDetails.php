<?php

namespace App\Console\Commands;

use App\Enums\DocumentationStatus;
use App\Models\CandidateJoining;
use App\Services\CandidateOnboardingService;
use App\Services\Metrics\MetricPeriod;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/**
 * Reminds candidates who were asked for their joining details and have not submitted them
 * (CandidateOnboardingService::remind() decides when). A tenant task (TenantTasks::QUEUED), due every hour: it does its
 * work in the client's own morning, and a run that was missed is made up for within it.
 */
#[Signature('joinings:remind-details')]
#[Description('Remind candidates by email of joining details they have not submitted yet')]
class RemindCandidatesOfJoiningDetails extends Command
{
    /** Hours of the client's day in which a reminder may go out: from, and before. */
    private const int FROM_HOUR = 10;

    private const int BEFORE_HOUR = 13;

    public function handle(CandidateOnboardingService $onboarding): int
    {
        $now = MetricPeriod::now();

        if ($now->hour < self::FROM_HOUR || $now->hour >= self::BEFORE_HOUR) {
            return self::SUCCESS;
        }

        $sent = 0;

        CandidateJoining::query()
            ->whereDocumentation(DocumentationStatus::Waiting)
            ->whereDate('expected_doj', '>=', $now->toDateString())
            ->with('candidateApplication.candidate.onboardingDetail')
            ->chunkById(200, function ($joinings) use ($onboarding, &$sent): void {
                foreach ($joinings as $joining) {
                    // One reminder that cannot be sent never stops the rest.
                    try {
                        $sent += $onboarding->remind($joining) ? 1 : 0;
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });

        $this->info("Queued {$sent} reminder(s).");

        return self::SUCCESS;
    }
}
