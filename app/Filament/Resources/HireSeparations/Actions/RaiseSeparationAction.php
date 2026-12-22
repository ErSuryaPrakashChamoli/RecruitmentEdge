<?php

namespace App\Filament\Resources\HireSeparations\Actions;

use App\Enums\HireSeparationStatus;
use App\Enums\JoiningStatus;
use App\Filament\Resources\HireSeparations\HireSeparationResource;
use App\Filament\Resources\HireSeparations\Schemas\HireSeparationForm;
use App\Models\CandidateJoining;
use App\Models\HireSeparation;
use App\Models\User;
use App\Services\HireSeparationService;
use App\Services\Integrations\Humiq\HumiqConnectionService;
use DomainException;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;

/**
 * "Raise separation" on a joined hire: the person has left. It goes to HumIQ for approval when HumIQ has the employee.
 */
class RaiseSeparationAction
{
    public static function make(): Action
    {
        return Action::make('raiseSeparation')
            ->label('Raise separation')
            ->icon('heroicon-o-arrow-right-start-on-rectangle')
            ->color('danger')
            ->modalHeading(fn (CandidateJoining $record): string => 'Raise separation: '.$record->candidateApplication->candidate->full_name)
            ->modalDescription(fn (CandidateJoining $record): string => 'Joined on '.$record->actual_doj?->format('d M Y').'. HumIQ\'s HR approves it, closes the employment and settles the full and final.')
            ->schema(HireSeparationForm::fields())
            ->visible(fn (CandidateJoining $record): bool => $record->status === JoiningStatus::Joined
                && (bool) auth()->user()?->can('raise', [HireSeparation::class, $record])
                && ! HireSeparation::query()->live()->where('candidate_joining_id', $record->id)->exists())
            ->action(function (CandidateJoining $record, array $data, Action $action): void {
                $actor = auth()->user();
                abort_unless($actor instanceof User, 403);

                try {
                    $separation = app(HireSeparationService::class)->raise($record, $actor, $data);
                } catch (DomainException $e) {
                    Notification::make()->title('The separation could not be raised')->body($e->getMessage())->danger()->persistent()->send();

                    throw new Halt;
                }

                self::raised($separation);
                $action->redirect(HireSeparationResource::getUrl('view', ['record' => $separation]));
            });
    }

    /**
     * What the person who raised it is told.
     */
    public static function raised(HireSeparation $separation): void
    {
        Notification::make()
            ->title($separation->alert->label().': separation raised')
            ->body($separation->status === HireSeparationStatus::AwaitingHumiq
                ? 'Sent to HumIQ for approval. You are told when HR approves it.'
                : (HumiqConnectionService::current() !== null ? 'Recorded in RMS. HumIQ has no employee record for this hire: tell HR yourself.' : 'Recorded in RMS.'))
            ->success()
            ->send();
    }
}
