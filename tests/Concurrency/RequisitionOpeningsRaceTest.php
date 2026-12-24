<?php

use App\Enums\CandidateStage;
use App\Enums\OfferStatus;
use App\Enums\RequisitionStatus;
use App\Models\CandidateApplication;
use App\Models\Offer;
use App\Models\RecruitmentRequisition;
use App\Services\OfferLetterIssuanceService;
use App\Services\OfferResponseService;
use App\Services\OfferService;
use App\Services\Openings\RequisitionOpenings;
use App\Services\StageTransitionService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Concurrency\Race;

/**
 * Owner, 2026-12-20: two recruiters who go for the last opening at the same moment never both get it
 * (RequisitionOpenings). MySQL only, see Race.
 *
 * Run with: vendor/bin/pest -c phpunit.concurrency.xml
 */
beforeEach(function (): void {
    Race::prepareDatabase();
    Storage::fake('local');
    Mail::fake();

    if (! DB::table('roles')->exists()) {
        $this->seed(RolePermissionSeeder::class);
    }

    $this->requisition = RecruitmentRequisition::factory()->create(['openings' => 1, 'status' => RequisitionStatus::Open]);
});

function raceForOpening(RecruitmentRequisition $requisition, CandidateStage $stage): CandidateApplication
{
    return CandidateApplication::factory()->create(['requisition_id' => $requisition->id, 'current_stage' => $stage]);
}

test('two recruiters selecting for the last opening select one candidate', function (): void {
    [$first, $second] = [raceForOpening($this->requisition, CandidateStage::FinalInterview), raceForOpening($this->requisition, CandidateStage::FinalInterview)];

    $race = Race::run(
        holder: fn () => app(StageTransitionService::class)->transitionTo(CandidateApplication::query()->find($first->id), CandidateStage::Selected),
        contender: fn () => app(StageTransitionService::class)->transitionTo(CandidateApplication::query()->find($second->id), CandidateStage::Selected),
    );

    expect($race['blocked'])->toBeTrue()
        ->and($race['exception'])->toBe(DomainException::class)
        ->and($race['message'])->toContain('is taken: 1 selected')
        ->and($second->fresh()->current_stage)->toBe(CandidateStage::FinalInterview);
});

test('a transaction that began to read before the other recruiter was done still counts them', function (): void {
    [$first, $second] = [raceForOpening($this->requisition, CandidateStage::FinalInterview), raceForOpening($this->requisition, CandidateStage::FinalInterview)];

    $race = Race::run(
        holder: fn () => app(StageTransitionService::class)->transitionTo(CandidateApplication::query()->find($first->id), CandidateStage::Selected),
        contender: fn () => DB::transaction(function () use ($second): void {
            // Fixes this transaction's snapshot before the holder commits, as a Copilot action that reads first does.
            $application = CandidateApplication::query()->find($second->id);
            expect(app(RequisitionOpenings::class)->summary($application->requisition)->taken())->toBe(0);
            app(StageTransitionService::class)->transitionTo($application, CandidateStage::Selected);
        }),
    );

    expect($race['blocked'])->toBeTrue()
        ->and($race['exception'])->toBe(DomainException::class)
        ->and($race['message'])->toContain('is taken: 1 selected')
        ->and($second->fresh()->current_stage)->toBe(CandidateStage::FinalInterview);
});

test('two offers raised at once for the last opening leave one', function (): void {
    [$first, $second] = [raceForOpening($this->requisition, CandidateStage::Selected), raceForOpening($this->requisition, CandidateStage::Selected)];
    $terms = fn (CandidateApplication $application): array => Offer::factory()->raw(['candidate_application_id' => $application->id]);
    [$firstTerms, $secondTerms] = [$terms($first), $terms($second)];

    $race = Race::run(
        holder: fn () => app(OfferService::class)->raise($firstTerms),
        contender: fn () => app(OfferService::class)->raise($secondTerms),
    );

    expect($race['blocked'])->toBeTrue()
        ->and($race['exception'])->toBe(DomainException::class)
        ->and($race['message'])->toContain('No other offer can be made')
        ->and($second->offers()->count())->toBe(0);
});

test('two candidates accepting at once for the last opening leave one accepted offer', function (): void {
    $offers = collect([1, 2])->map(fn (): Offer => Offer::factory()->create([
        'candidate_application_id' => raceForOpening($this->requisition, CandidateStage::OfferReleased)->id,
        'status' => OfferStatus::Released,
    ]))->each(fn (Offer $offer) => app(OfferLetterIssuanceService::class)->issue($offer));
    $signature = drawnSignatureFile();
    $accept = function (int $id) use ($signature): void {
        $offer = Offer::query()->find($id);
        app(OfferResponseService::class)->accept($offer, app(OfferResponseService::class)->release($offer), $signature);
    };

    $race = Race::run(
        holder: fn () => $accept($offers[0]->id),
        contender: fn () => $accept($offers[1]->id),
    );

    expect($race['blocked'])->toBeTrue()
        ->and($race['exception'])->toBe(DomainException::class)
        ->and($race['message'])->toContain('This position has been filled')
        ->and($offers[1]->fresh()->status)->toBe(OfferStatus::Released);
});
