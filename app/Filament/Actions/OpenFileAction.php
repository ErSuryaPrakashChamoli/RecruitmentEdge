<?php

namespace App\Filament\Actions;

use App\Http\Controllers\PrivateFileController;
use Filament\Actions\Action;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Js;
use Livewire\Component;

/**
 * Opens a record's private file in a new window. The link is made on the click, as it lasts only a few minutes;
 * PrivateFileController still decides whether the person may open the file and audits it.
 */
class OpenFileAction
{
    public static function make(string $column, string $label = 'Open file'): Action
    {
        return Action::make('openFile')
            ->label($label)
            ->icon('heroicon-o-arrow-top-right-on-square')
            ->color('gray')
            ->visible(fn (Model $record): bool => filled($record->getAttribute($column)))
            ->action(function (Model $record, Component $livewire) use ($column): void {
                $url = Storage::disk(PrivateFileController::DISK)->temporaryUrl(
                    (string) $record->getAttribute($column),
                    now()->addMinutes(PrivateFileController::URL_TTL_MINUTES),
                );

                $livewire->js('window.open('.Js::from($url).", '_blank', 'noopener')");
            });
    }
}
