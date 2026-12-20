<?php

namespace App\Filament\Resources\Candidates\Actions;

use App\Enums\ApplicationStatus;
use App\Enums\CandidateStage;
use App\Enums\Priority;
use App\Events\ApplicationAssigned;
use App\Filament\Resources\CandidateApplications\Pages\CreateCandidateApplication;
use App\Filament\Resources\RecruitmentRequisitions\RecruitmentRequisitionResource;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\Employee;
use App\Models\RecruitmentRequisition;
use App\Services\Metrics\MetricPeriod;
use App\Services\RecruitmentActivityService;
use App\Services\SequenceCodeGenerator;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;

/**
 * "Apply to a position" on the candidate page: puts this candidate forward for an open requisition. The same
 * server-side guards as the Applications form (open requisition, candidate and recruiter in scope).
 */
class ApplyToPositionAction
{
    public static function make(): Action
    {
        return Action::make('applyToPosition')
            ->label('Apply to a position')
            ->icon('heroicon-o-briefcase')
            ->visible(fn (Candidate $record): bool => (bool) auth()->user()?->can('create', CandidateApplication::class)
                && (bool) auth()->user()?->can('view', $record))
            ->modalHeading(fn (Candidate $record): string => "Apply {$record->full_name} to a position")
            ->modalSubmitActionLabel('Start application')
            ->schema([
                Select::make('requisition_id')
                    ->label('Position')
                    ->options(fn (Candidate $record): array => self::openPositions($record))
                    ->helperText(fn (): string => RecruitmentRequisitionResource::applicationTargetHelperText())
                    ->searchable()
                    ->required(),
                Select::make('recruiter_id')
                    ->label('Recruiter')
                    ->options(fn (): array => self::recruiters())
                    ->default(fn (): ?int => auth()->user()?->employee_id)
                    ->searchable()
                    ->required(),
                Select::make('priority')
                    ->options(collect(Priority::cases())->mapWithKeys(fn (Priority $priority): array => [$priority->value => $priority->label()])->all())
                    ->default(Priority::Medium->value)
                    ->required(),
            ])
            ->action(function (Candidate $record, array $data): void {
                CreateCandidateApplication::ensureRequisitionAcceptsApplications($data['requisition_id']);
                CreateCandidateApplication::ensureCandidateAndRecruiterInScope($record->getKey(), $data['recruiter_id']);

                $application = $record->applications()->create([
                    'requisition_id' => $data['requisition_id'],
                    'recruiter_id' => $data['recruiter_id'],
                    'priority' => $data['priority'],
                    'application_code' => app(SequenceCodeGenerator::class)->next('APP'),
                    'current_stage' => CandidateStage::Sourced,
                    'status' => ApplicationStatus::Active,
                    'application_date' => MetricPeriod::now()->toDateString(),
                ]);

                ApplicationAssigned::dispatch($application->id, null, auth()->id(), now()->getTimestamp());

                Notification::make()->title('Application started')->body('Move it through the stages from here.')->success()->send();
            });
    }

    /**
     * Open requisitions the user may use, without the ones this candidate is already in.
     *
     * @return array<int, string>
     */
    private static function openPositions(Candidate $candidate): array
    {
        return RecruitmentRequisitionResource::applicationTargetQuery()
            ->with(['designation', 'location'])
            ->whereNotIn('recruitment_requisitions.id', $candidate->applications()->withTrashed()->select('requisition_id'))
            ->latest('recruitment_requisitions.id')
            ->get()
            ->mapWithKeys(fn (RecruitmentRequisition $requisition): array => [
                $requisition->id => collect([$requisition->designation?->name, $requisition->location?->name, $requisition->code])->filter()->implode(' · '),
            ])
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private static function recruiters(): array
    {
        return app(RecruitmentActivityService::class)->recruitersFor(Filament::auth()->user())
            ->orderBy('first_name')
            ->get()
            ->mapWithKeys(fn (Employee $employee): array => [$employee->id => $employee->fullName()])
            ->all();
    }
}
