<?php

namespace App\Services;

use App\Enums\HireSeparationStatus;
use App\Enums\IncentiveCalculationStatus;
use App\Models\HireSeparation;
use App\Models\RecruiterIncentiveCalculation;
use App\Models\RecruitmentIncentiveRule;
use Illuminate\Support\Str;

/**
 * Retention and attrition in incentives (owner, 2026-12-22). When a hire leaves, the incentives earned on them follow
 * the rule that priced them (RecruitmentIncentiveRule::recoveryFor()): a hire who left before the retention period
 * was over earns nothing; one who left later gives back the share of the first attrition clause whose period they did
 * not complete, even once it was paid. Every incentive of the hire's application is covered, a referral bonus too.
 *
 * It applies once the separation is confirmed: recorded in RMS (HumIQ does not have the employee), approved or raised
 * in HumIQ, or completed there. While HumIQ has still to approve RMS's request the incentive only waits
 * (RecruiterIncentiveCalculation::waitingSeparation()). A separation withdrawn or turned down gives back what it took;
 * a moved last working day corrects it. Called inside the separation's or the pricing's transaction, which holds the
 * application lock first; IncentiveApprovalService writes the figures.
 */
class IncentiveAttritionService
{
    public function __construct(private readonly IncentiveApprovalService $approvals) {}

    /**
     * Brings every live incentive of the application in line with the hire's separations.
     */
    public function syncApplication(int $applicationId): void
    {
        RecruiterIncentiveCalculation::query()
            ->where('candidate_application_id', $applicationId)
            ->whereNotIn('status', [IncentiveCalculationStatus::Rejected, IncentiveCalculationStatus::Reversed])
            ->orderBy('id')
            ->get()
            ->each(fn (RecruiterIncentiveCalculation $calculation) => $this->syncCalculation($calculation));
    }

    /**
     * Brings one incentive in line with its hire's separations. Nothing to do when the hire has none.
     */
    public function syncCalculation(RecruiterIncentiveCalculation $calculation): void
    {
        $separations = HireSeparation::query()->where('candidate_application_id', $calculation->candidate_application_id)->orderBy('id')->get();

        if ($separations->isEmpty()) {
            return;
        }

        $rule = $calculation->incentiveRule;
        $name = $calculation->candidate?->full_name ?? 'The hire';

        $this->approvals->applySeparationRecoveries($calculation, $separations->map(function (HireSeparation $separation) use ($rule, $name): array {
            $recovery = self::isConfirmed($separation) ? $rule?->recoveryFor((int) $separation->days_served) : null;
            $note = $recovery !== null ? self::note($name, $separation, $recovery) : null;

            return [
                'separation' => $separation,
                'percent' => $recovery['percent'] ?? 0.0,
                'reason' => $note ?? self::givenBack($name, $separation),
                'note' => $note,
            ];
        })->all());
    }

    /**
     * The person has left, as far as RMS can know: recorded here with nobody else to approve it, or under way or done
     * in HumIQ.
     */
    public static function isConfirmed(HireSeparation $separation): bool
    {
        return in_array($separation->status, [HireSeparationStatus::Recorded, HireSeparationStatus::InProgress, HireSeparationStatus::Completed], true);
    }

    /**
     * @param  array{percent: float, terms: string}  $recovery
     */
    private static function note(string $name, HireSeparation $separation, array $recovery): string
    {
        $share = $recovery['percent'] >= 100
            ? 'the whole incentive is taken back'
            : RecruitmentIncentiveRule::formatPercent($recovery['percent']).'% of the incentive is taken back';

        return self::left($name, $separation).", {$recovery['terms']} ({$separation->reference}): {$share}.";
    }

    private static function givenBack(string $name, HireSeparation $separation): string
    {
        return match ($separation->status) {
            HireSeparationStatus::Withdrawn => "Separation {$separation->reference} was withdrawn: what it took back is given back.",
            HireSeparationStatus::Rejected => "Separation {$separation->reference} was not approved by HumIQ: what it took back is given back.",
            default => self::left($name, $separation)." ({$separation->reference}), past the rule's retention and attrition periods: what was taken back is given back.",
        };
    }

    private static function left(string $name, HireSeparation $separation): string
    {
        $days = (int) $separation->days_served;

        return $days === 0 ? "{$name} left on the joining day" : "{$name} left after {$days} ".Str::plural('day', $days);
    }
}
