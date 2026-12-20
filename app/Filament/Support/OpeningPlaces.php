<?php

namespace App\Filament\Support;

use App\Enums\OpeningStep;
use App\Filament\Resources\CandidateApplications\CandidateApplicationResource;
use App\Filament\Resources\RecruitmentRequisitions\RecruitmentRequisitionResource;
use App\Models\CandidateApplication;
use App\Models\RecruitmentRequisition;
use App\Services\Openings\RequisitionOpenings;
use Filament\Actions\Action;
use Filament\Schemas\Components\Callout;

/**
 * A requisition's openings as its recruiters see them: how many are taken, by whose candidates, and why nobody else can
 * be selected while all of them are. Every recruiter on the requisition sees the colleague's name and how far their
 * candidate has come; the candidate's own name only where they may open the application.
 */
class OpeningPlaces
{
    /**
     * Shown above a form whose result would be refused because no opening is left; hidden while there is one.
     */
    public static function notice(CandidateApplication $application, ?string $blocker): Callout
    {
        $requisition = $application->requisition;

        return Callout::make('No opening is left')
            ->description(fn (): string => $blocker.' '.self::heldBy($application))
            ->warning()
            ->visible($blocker !== null)
            ->columnSpanFull()
            ->actions([
                Action::make('seeTheOpenings')
                    ->label('See the openings')
                    ->button()
                    ->size('sm')
                    ->url(fn (): string => RecruitmentRequisitionResource::getUrl('view', ['record' => $requisition]))
                    ->visible(fn (): bool => $requisition !== null && (bool) auth()->user()?->can('view', $requisition)),
            ]);
    }

    /**
     * Who takes up each opening, furthest first.
     *
     * @return list<array{recruiter: string, candidate: ?string, url: ?string, step: OpeningStep}>
     */
    public static function rows(RecruitmentRequisition $requisition): array
    {
        $holders = app(RequisitionOpenings::class)->summary($requisition)->holders->sortByDesc(fn (OpeningStep $step): int => $step->value);
        $applications = CandidateApplication::query()->with(['recruiter', 'candidate'])->findMany($holders->keys())->keyBy('id');
        $mayOpen = CandidateApplicationResource::getEloquentQuery()->whereKey($holders->keys())->pluck('candidate_applications.id')->all();

        return $holders->map(function (OpeningStep $step, int $id) use ($applications, $mayOpen): array {
            $application = $applications->get($id);
            $visible = in_array($id, $mayOpen, true);

            return [
                'recruiter' => $application?->recruiter?->fullName() ?? 'No recruiter',
                'candidate' => $visible ? $application?->candidate?->full_name : null,
                'url' => $visible ? CandidateApplicationResource::getUrl('view', ['record' => $id]) : null,
                'step' => $step,
            ];
        })->values()->all();
    }

    private static function heldBy(CandidateApplication $application): string
    {
        $requisition = $application->requisition;

        if ($requisition === null) {
            return '';
        }

        $held = collect(self::rows($requisition))->map(fn (array $row): string => "{$row['recruiter']} ({$row['step']->label()})");

        return 'Held by the candidates of '.$held->take(5)->implode(', ').($held->count() > 5 ? ' and '.($held->count() - 5).' more' : '').'.';
    }
}
