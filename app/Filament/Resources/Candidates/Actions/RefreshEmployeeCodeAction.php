<?php

namespace App\Filament\Resources\Candidates\Actions;

use App\Enums\HumiqHandoverStatus;
use App\Models\Candidate;
use App\Models\HumiqHandover;
use App\Services\Integrations\Humiq\HumiqReconciliation;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;

/**
 * "Update from HumIQ": reads the employee code HumIQ has now, instead of waiting for the daily read. The code is HumIQ's
 * (its HR changes it there), so RMS offers no way to type one.
 */
class RefreshEmployeeCodeAction
{
    public static function make(): Action
    {
        return Action::make('refreshEmployeeCode')
            ->label('Update from HumIQ')
            ->icon('heroicon-o-arrow-path')
            ->color('gray')
            ->visible(fn (Candidate $record): bool => (bool) Filament::auth()->user()?->can('update', $record) && self::handover($record) !== null)
            ->action(function (Candidate $record): void {
                $handover = self::handover($record);
                abort_if($handover === null, 404);

                $before = $record->humiqEmployeeLink?->humiq_employee_code;
                $outcome = app(HumiqReconciliation::class)->reconcileSafely((int) $handover->getKey());
                $code = $record->unsetRelation('humiqEmployeeLink')->humiqEmployeeLink?->humiq_employee_code;

                $problem = $outcome === 'paused' ? 'The HumIQ connection is switched off.' : $handover->fresh()?->reconcile_error;

                if ($problem !== null) {
                    Notification::make()->title('Not updated from HumIQ')->body($problem)->danger()->persistent()->send();

                    return;
                }

                Notification::make()->success()
                    ->title($before === $code ? "Up to date: the employee code is {$code}" : "Employee code changed from {$before} to {$code}")
                    ->send();
            });
    }

    /**
     * The hand-over of the hire the candidate's HumIQ employee belongs to, while HumIQ can still be asked about it.
     */
    private static function handover(Candidate $candidate): ?HumiqHandover
    {
        $link = $candidate->humiqEmployeeLink;

        return $link?->givenCode() === null ? null : HumiqHandover::query()
            ->where('integration_connection_id', $link->integration_connection_id)
            ->where('candidate_application_id', $link->candidate_application_id)
            ->whereIn('status', [...HumiqHandoverStatus::openValues(), HumiqHandoverStatus::Joined->value])
            ->first();
    }
}
