<?php

namespace App\Filament\Actions;

use App\Http\Controllers\PrivateFileController;
use App\Models\CandidateDocument;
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
                $livewire->js('window.open('.Js::from(self::url((string) $record->getAttribute($column))).", '_blank', 'noopener')");
            });
    }

    /**
     * Saves the document on the person's device, named after the candidate and what it is.
     */
    public static function download(): Action
    {
        return Action::make('downloadFile')
            ->label('Download')
            ->icon('heroicon-o-arrow-down-tray')
            ->color('gray')
            ->visible(fn (CandidateDocument $record): bool => filled($record->file_path))
            ->action(function (CandidateDocument $record, Component $livewire): void {
                $livewire->js('window.location.assign('.Js::from(self::url((string) $record->file_path, $record->downloadName())).')');
            });
    }

    /**
     * A link to a private file for the signed-in person, good for a few minutes: also what a page shows a picture with.
     */
    public static function url(string $path, ?string $saveAs = null): string
    {
        return Storage::disk(PrivateFileController::DISK)->temporaryUrl($path, now()->addMinutes(PrivateFileController::URL_TTL_MINUTES), ['download' => $saveAs]);
    }
}
