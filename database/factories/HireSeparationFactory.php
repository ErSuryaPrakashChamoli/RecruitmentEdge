<?php

namespace Database\Factories;

use App\Enums\HireSeparationAlert;
use App\Enums\HireSeparationSource;
use App\Enums\HireSeparationStatus;
use App\Enums\JoiningStatus;
use App\Enums\SeparationReason;
use App\Models\CandidateJoining;
use App\Models\HireSeparation;
use App\Services\Metrics\MetricPeriod;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * A separation recorded in RMS for a joined hire (lists and pages); what raising one does is tested through
 * HireSeparationService.
 *
 * @extends Factory<HireSeparation>
 */
class HireSeparationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $joinedOn = Carbon::parse(MetricPeriod::now()->toDateString())->subDays(40);
        $leftOn = $joinedOn->copy()->addDays(35);

        return [
            'reference' => 'SEP-'.$joinedOn->year.'-'.str_pad((string) fake()->unique()->numberBetween(1, 999999), 6, '0', STR_PAD_LEFT),
            'candidate_joining_id' => fn (): int => CandidateJoining::factory()->withAcceptedOffer()->create(['status' => JoiningStatus::Joined, 'actual_doj' => $joinedOn->toDateString()])->id,
            'candidate_application_id' => fn (array $attributes): int => (int) CandidateJoining::query()->findOrFail($attributes['candidate_joining_id'])->candidate_application_id,
            'candidate_id' => fn (array $attributes): int => (int) CandidateJoining::query()->findOrFail($attributes['candidate_joining_id'])->candidateApplication->candidate_id,
            'source' => HireSeparationSource::Rms,
            'status' => HireSeparationStatus::Recorded,
            'reason' => SeparationReason::Resignation,
            'joined_on' => $joinedOn->toDateString(),
            'last_working_day' => $leftOn->toDateString(),
            'days_served' => 35,
            'alert' => HireSeparationAlert::Normal,
            'raised_at' => now(),
        ];
    }
}
