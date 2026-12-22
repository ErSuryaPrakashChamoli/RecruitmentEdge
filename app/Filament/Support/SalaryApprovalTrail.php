<?php

namespace App\Filament\Support;

use App\Enums\SalaryApprovalStepStatus;
use App\Models\SalaryApproval;
use App\Models\SalaryApprovalLevel;
use App\Models\SalaryApprovalStep;
use App\Models\User;
use App\Services\Metrics\MetricPeriod;
use App\Services\SalaryApprovals\SalaryApprovalLevels;
use App\Services\SalaryApprovals\SalaryApprovals;
use Closure;
use Filament\Schemas\Components\View;

/**
 * The levels a salary goes through, one under the other: who decided and when, what they said and changed, and who is
 * next. On the request itself, on the offer, and, before anything was sent, as the plan.
 *
 * @phpstan-type Row array{position: int, name: string, who: string, status: string|null, color: string, remarks: string|null, changes: list<array{label: string, before: string, after: string}>}
 */
final class SalaryApprovalTrail
{
    /**
     * @param  Closure  $approval  gives a SalaryApproval, or null for the plan; its parameters are injected as for any Filament closure
     */
    public static function make(Closure $approval): View
    {
        return View::make('filament.salary.approval-trail')
            ->columnSpanFull()
            ->viewData(function (View $component) use ($approval): array {
                $approval = $component->evaluate($approval);

                return ['rows' => $approval instanceof SalaryApproval ? self::rowsOf($approval) : self::plan()];
            });
    }

    /**
     * @return list<Row>
     */
    public static function rowsOf(SalaryApproval $approval): array
    {
        $approval->loadMissing(['steps.level', 'steps.decider']);
        $salary = $approval->sent();
        $rows = [];

        foreach ($approval->steps as $step) {
            $changedTo = $step->changedTo();
            $rows[] = [
                'position' => $step->position,
                'name' => $step->name,
                'who' => self::who($approval, $step),
                'status' => $step->status->label(),
                'color' => $step->status->color(),
                'remarks' => $step->remarks,
                'changes' => $changedTo?->changesFrom($salary) ?? [],
            ];
            $salary = $changedTo ?? $salary;
        }

        return $rows;
    }

    /**
     * @return list<Row>
     */
    public static function plan(): array
    {
        $levels = app(SalaryApprovalLevels::class);

        return $levels->all()->values()->map(fn (SalaryApprovalLevel $level, int $index): array => [
            'position' => $index + 1,
            'name' => $level->name,
            'who' => $levels->describe($level),
            'status' => null,
            'color' => 'gray',
            'remarks' => null,
            'changes' => [],
        ])->all();
    }

    private static function who(SalaryApproval $approval, SalaryApprovalStep $step): string
    {
        return match ($step->status) {
            SalaryApprovalStepStatus::Approved, SalaryApprovalStepStatus::SentBack => ($step->decider->name ?? 'Somebody who has left').', '.$step->decided_at->timezone(MetricPeriod::timezone())->format('j M Y, g:i a'),
            SalaryApprovalStepStatus::Pending => 'Waiting for '.(app(SalaryApprovals::class)->approversNow($approval)->map(fn (User $user): string => $user->name)->sort()->implode(' or ')
                ?: 'somebody who may approve here: nobody can at the moment, so ask your administrator to change this level'),
            default => $step->level !== null ? app(SalaryApprovalLevels::class)->describe($step->level) : '',
        };
    }
}
