<?php

namespace App\Console\Commands;

use App\Services\Integrations\Humiq\HumiqLateDocuments;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/**
 * Run once per tenant with the release of 2026-12-30, after HumIQ's own (TenantTasks::OPERATOR), and harmless to run again:
 * sends the verified documents HumIQ never got of everybody handed over before.
 */
#[Signature('humiq:send-missing-documents {--dry-run : Only list who lacks which documents}')]
#[Description('Send HumIQ the verified documents it has not got of people already handed over')]
class SendLateDocumentsToHumiq extends Command
{
    public function handle(HumiqLateDocuments $documents): int
    {
        $sent = 0;
        $failed = 0;

        HumiqLateDocuments::candidates()->chunkById(100, function ($handovers) use ($documents, &$sent, &$failed): void {
            foreach ($handovers as $handover) {
                // One person whose documents cannot be sent never stops the rest.
                try {
                    $names = HumiqLateDocuments::names($documents->owed($handover));

                    if ($names->isEmpty()) {
                        continue;
                    }

                    if (! $this->option('dry-run')) {
                        $documents->send($handover);
                    }

                    $sent++;
                    $this->line("{$handover->reference}: {$names->implode(', ')}");
                } catch (Throwable $e) {
                    $failed++;
                    report($e);
                    $this->warn("{$handover->reference}: {$e->getMessage()}");
                }
            }
        });

        $this->info(($this->option('dry-run') ? "{$sent} person(s) with documents still to send." : "Sent the missing documents of {$sent} person(s) to HumIQ.").($failed > 0 ? " {$failed} could not be sent: see above." : ''));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
