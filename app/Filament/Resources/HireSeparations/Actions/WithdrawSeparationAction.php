<?php

namespace App\Filament\Resources\HireSeparations\Actions;

use App\Models\HireSeparation;
use App\Models\User;
use App\Services\HireSeparationService;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;

/**
 * Takes back a separation raised in RMS (recorded in error, or the person stays) while HumIQ has not acted on it.
 */
class WithdrawSeparationAction
{
    public static function make(): Action
    {
        return Action::make('withdrawSeparation')
            ->label('Withdraw separation')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('warning')
            ->requiresConfirmation()
            ->modalDescription('HumIQ is told that the person is not leaving, and everyone told of the separation hears it is withdrawn.')
            ->schema([Textarea::make('reason')->label('Why')->required()->maxLength(500)])
            ->visible(fn (HireSeparation $record): bool => (bool) auth()->user()?->can('withdraw', $record))
            ->action(function (HireSeparation $record, array $data): void {
                $actor = auth()->user();
                abort_unless($actor instanceof User, 403);

                try {
                    app(HireSeparationService::class)->withdraw($record, $actor, (string) $data['reason']);
                } catch (DomainException $e) {
                    Notification::make()->title('The separation could not be withdrawn')->body($e->getMessage())->danger()->persistent()->send();

                    throw new Halt;
                }

                Notification::make()->title('Separation withdrawn')->success()->send();
            });
    }
}
