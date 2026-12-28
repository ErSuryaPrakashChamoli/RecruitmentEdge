<?php

namespace App\Console\Commands;

use App\Enums\JoiningStatus;
use App\Models\CandidateJoining;
use App\Services\CandidateOnboardingService;
use App\Services\StageTransitionService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/**
 * Run once per tenant with the release of 2026-12-28 (TenantTasks::OPERATOR), and harmless to run again: puts applications
 * whose stage was set by hand ahead of their joining back to where the joining is (StageTransitionService::
 * putBackToJoining()), and notes for whom every detail and document is already in.
 */
#[Signature('joinings:align')]
#[Description('Bring the stages of people still to join in step with their joining, and note whose papers are all in')]
class AlignJoinings extends Command
{
    public function handle(StageTransitionService $transitions, CandidateOnboardingService $onboarding): int
    {
        $corrected = 0;
        $failed = 0;

        CandidateJoining::query()
            ->whereIn('status', [JoiningStatus::Expected, JoiningStatus::Confirmed])
            ->with('candidateApplication.candidate')
            ->chunkById(200, function ($joinings) use ($transitions, $onboarding, &$corrected, &$failed): void {
                foreach ($joinings as $joining) {
                    // One joining that cannot be put right never stops the rest.
                    try {
                        $corrected += $transitions->putBackToJoining($joining) ? 1 : 0;

                        if ($joining->candidateApplication?->candidate !== null) {
                            $onboarding->noteWhetherAllIn($joining->candidateApplication->candidate);
                        }
                    } catch (Throwable $e) {
                        $failed++;
                        report($e);
                    }
                }
            });

        $this->info("Put {$corrected} application(s) back in step with their joining.".($failed > 0 ? " {$failed} could not be checked: see the log." : ''));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
