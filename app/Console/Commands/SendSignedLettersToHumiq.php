<?php

namespace App\Console\Commands;

use App\Services\Integrations\Humiq\HumiqSignedLetters;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/**
 * Run once per tenant with the release of 2026-12-30, after HumIQ's own (TenantTasks::OPERATOR), and harmless to run again:
 * sends the signed offer letter of everybody handed over without it, a letter HumIQ has being left out.
 */
#[Signature('humiq:send-signed-letters {--dry-run : Only list who is still to be sent}')]
#[Description('Send HumIQ the signed offer letters of people already handed over without them')]
class SendSignedLettersToHumiq extends Command
{
    public function handle(HumiqSignedLetters $letters): int
    {
        $sent = 0;
        $failed = 0;

        HumiqSignedLetters::candidates()->chunkById(100, function ($handovers) use ($letters, &$sent, &$failed): void {
            foreach ($handovers as $handover) {
                // One letter that cannot be sent never stops the rest.
                try {
                    if ($handover->joining === null || ! $letters->isOwed($handover->joining)) {
                        continue;
                    }

                    if (! $this->option('dry-run')) {
                        $letters->send($handover->joining);
                    }

                    $sent++;
                    $this->line($handover->reference);
                } catch (Throwable $e) {
                    $failed++;
                    report($e);
                    $this->warn("{$handover->reference}: {$e->getMessage()}");
                }
            }
        });

        $this->info(($this->option('dry-run') ? "{$sent} signed letter(s) still to send." : "Sent {$sent} signed letter(s) to HumIQ.").($failed > 0 ? " {$failed} could not be sent: see above." : ''));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
