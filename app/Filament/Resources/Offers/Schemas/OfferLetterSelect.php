<?php

namespace App\Filament\Resources\Offers\Schemas;

use App\Models\Offer;
use App\Models\OfferLetterTemplate;
use App\Services\OfferPosition;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Model;

/**
 * Which offer letter this candidate gets: by itself the one the administrator made for the position, or another one chosen
 * here for this person.
 */
class OfferLetterSelect
{
    public static function make(): Select
    {
        $ownWording = fn (?Model $record): bool => $record instanceof Offer && filled($record->offer_letter_body);

        return Select::make('offer_letter_template_id')
            ->label('Letter for this person')
            ->options(fn (?Model $record): array => OfferLetterTemplate::query()
                ->where(fn ($query) => $query->where('is_active', true)->when($record instanceof Offer ? $record->offer_letter_template_id : null, fn ($query, int $chosen) => $query->orWhere('id', $chosen)))
                ->orderBy('name')
                ->get()
                ->mapWithKeys(fn (OfferLetterTemplate $template): array => [$template->id => $template->name.($template->is_active ? '' : ' (not in use any more)')])
                ->all())
            ->placeholder(fn (Get $get, ?Model $record): string => 'Automatic: '.(OfferLetterTemplate::for(OfferPosition::forTerms(OfferCompensationFields::application($get, $record), $get('designation_id'), $get('location_id')))->name ?? 'the built-in letter'))
            ->helperText(fn (?Model $record): string => match (true) {
                ! $ownWording($record) => 'The letter for this position is taken by itself. Choose another approved letter only for this person.',
                (bool) auth()->user()?->can('customizeLetter', $record) => 'This offer has its own wording, written with "Customize Offer Letter". Use "Reset Letter to Template" to go back to a letter from the list.',
                default => 'This offer has its own wording. Only someone who manages the offer letters can change it or go back to a letter from the list.',
            })
            ->disabled($ownWording)
            ->searchable()
            ->live();
    }
}
