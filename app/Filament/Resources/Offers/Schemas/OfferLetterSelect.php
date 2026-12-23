<?php

namespace App\Filament\Resources\Offers\Schemas;

use App\Enums\OfferLetterType;
use App\Models\Offer;
use App\Models\OfferLetterTemplate;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Model;

/**
 * Which offer letter this candidate gets: by itself the one the administrator made for the position, or another one chosen
 * here for this person. Only letters of the type chosen above are offered (owner, 2026-12-23).
 */
class OfferLetterSelect
{
    public static function make(): Select
    {
        $ownWording = fn (?Model $record): bool => $record instanceof Offer && filled($record->offer_letter_body);

        return Select::make('offer_letter_template_id')
            ->label('Letter for this person')
            ->options(fn (Get $get, ?Model $record): array => OfferLetterTemplate::options(OfferLetterType::of($get('letter_type')), $record instanceof Offer ? $record->offer_letter_template_id : null))
            ->placeholder(fn (Get $get, ?Model $record): string => ($automatic = self::automatic($get, $record)) !== null
                ? 'Automatic: '.$automatic->name
                : (OfferLetterType::of($get('letter_type')) === OfferLetterType::Consultant ? 'No consultant engagement letter yet' : 'Automatic: the built-in letter'))
            ->helperText(fn (Get $get, ?Model $record): string => match (true) {
                $ownWording($record) && (bool) auth()->user()?->can('customizeLetter', $record) => 'This offer has its own wording, written with "Customize Offer Letter". Use "Reset Letter to Template" to go back to a letter from the list.',
                $ownWording($record) => 'This offer has its own wording. Only someone who manages the offer letters can change it or go back to a letter from the list.',
                OfferLetterType::of($get('letter_type')) === OfferLetterType::Consultant && self::automatic($get, $record) === null => 'Someone who manages the offer letters adds one under Offer Letter Templates, with the type "Consultant engagement letter". The offer can be saved, but not sent, until then.',
                default => 'The letter for this position is taken by itself. Choose another approved letter only for this person.',
            })
            ->disabled($ownWording)
            ->searchable()
            ->live();
    }

    /**
     * The letter of the chosen type the position gets by itself, when none is chosen.
     */
    public static function automatic(Get $get, ?Model $record): ?OfferLetterTemplate
    {
        return OfferLetterTemplate::for(OfferCompensationFields::position($get, $record), OfferLetterType::of($get('letter_type')));
    }

    /**
     * The letter this person gets as the form stands: the one chosen, else the automatic one.
     */
    public static function chosen(Get $get, ?Model $record): ?OfferLetterTemplate
    {
        return filled($get('offer_letter_template_id'))
            ? OfferLetterTemplate::query()->find($get('offer_letter_template_id'))
            : self::automatic($get, $record);
    }
}
