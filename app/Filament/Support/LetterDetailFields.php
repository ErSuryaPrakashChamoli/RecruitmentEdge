<?php

namespace App\Filament\Support;

use App\Filament\Resources\Offers\Schemas\OfferCompensationFields;
use App\Models\Location;
use App\Models\Offer;
use App\Models\OfferLetterTemplate;
use App\Services\OfferLetterDetails;
use App\Services\OfferPosition;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Model;
use Livewire\Component;
use WeakMap;

/**
 * The fields for what an offer letter names beside the pay and the dates (OfferLetterDetails): on the letter its usual
 * values, on an offer only those its letter uses. What the letter would say by itself stands there as a placeholder, and
 * only what is left blank has to be typed.
 */
class LetterDetailFields
{
    /**
     * What the offer's letter uses, worked out once for each request.
     *
     * @var WeakMap<Component, array<string, array<string, string|null>>>|null
     */
    private static ?WeakMap $worked = null;

    /**
     * @return array<int, Field>
     */
    public static function forTemplate(): array
    {
        return array_map(
            fn (string $key): Field => self::field($key)->placeholder(match ($key) {
                'working_hours' => 'The shift on the requisition',
                'reporting_place' => 'The work location',
                default => OfferLetterDetails::FIELDS[$key]['example'] ?? null,
            }),
            array_values(array_diff(array_keys(OfferLetterDetails::FIELDS), OfferLetterDetails::PERSONAL)),
        );
    }

    /**
     * @param  bool  $revision  for a revision they are asked again although the offer's own terms are locked
     * @return array<int, Field>
     */
    public static function forOffer(bool $revision = false): array
    {
        return array_map(function (string $key) use ($revision): Field {
            $isLocked = fn (?Model $record): bool => $record instanceof Offer && ! $record->termsAreEditable() && ! $revision;

            return self::field($key)
                ->visible(fn (Get $get, ?Model $record, Component $livewire): bool => array_key_exists($key, self::inLetter($get, $record, $livewire)))
                ->required(fn (Get $get, ?Model $record, Component $livewire): bool => ! $isLocked($record) && (self::inLetter($get, $record, $livewire)[$key] ?? null) === null)
                ->placeholder(fn (Get $get, ?Model $record, Component $livewire): ?string => self::placeholder($key, self::inLetter($get, $record, $livewire)[$key] ?? null));
        }, array_keys(OfferLetterDetails::FIELDS));
    }

    /**
     * Whether the letter for what is on the form now names any of them.
     */
    public static function hasAny(Get $get, ?Model $record, Component $livewire): bool
    {
        return self::inLetter($get, $record, $livewire) !== [];
    }

    private static function field(string $key): Field
    {
        ['label' => $label] = $field = OfferLetterDetails::FIELDS[$key];
        $path = "letter_details.{$key}";

        return match (true) {
            $key === 'work_arrangement' => Select::make($path)->label($label)->options(array_combine(OfferLetterDetails::WORK_ARRANGEMENTS, OfferLetterDetails::WORK_ARRANGEMENTS)),
            $key === 'candidate_address' => Textarea::make($path)->label($label)->rows(2)->maxLength(255),
            isset($field['unit']) => TextInput::make($path)->label($label)->integer()->minValue(1)->maxValue($field['max'])->suffix("{$field['unit']}s"),
            default => TextInput::make($path)->label($label)->maxLength(255),
        };
    }

    /**
     * What the letter says when the field stays empty. The address is the candidate's own, so it is not shown here.
     */
    private static function placeholder(string $key, ?string $automatic): ?string
    {
        return match (true) {
            $automatic === null => OfferLetterDetails::FIELDS[$key]['example'] ?? null,
            $key === 'candidate_address' => 'From the candidate\'s information form',
            // A list shows its placeholder like a choice, so it says what it is.
            $key === 'work_arrangement' => "Usual: {$automatic}",
            isset(OfferLetterDetails::FIELDS[$key]['unit']) => (string) (int) $automatic,
            default => $automatic,
        };
    }

    /**
     * @return array<string, string|null> what the letter uses => what it says by itself, null for a blank
     */
    private static function inLetter(Get $get, ?Model $record, Component $livewire): array
    {
        self::$worked ??= new WeakMap;
        $offer = $record instanceof Offer ? $record : null;
        $form = [$get('offer_letter_template_id'), $offer === null ? $get('candidate_application_id') : null, $get('designation_id'), $get('location_id')];
        $key = json_encode($form);
        $worked = self::$worked[$livewire] ?? [];

        if (! isset($worked[$key])) {
            $application = OfferCompensationFields::application($get, $record);
            $chosen = filled($form[0]) ? OfferLetterTemplate::query()->where('is_active', true)->find($form[0]) : null;
            $template = $chosen ?? OfferLetterTemplate::for(OfferPosition::forTerms($application, $form[2], $form[3]));
            $location = filled($form[3]) ? Location::withTrashed()->find($form[3]) : null;
            $details = app(OfferLetterDetails::class);

            $worked[$key] = $details->automatic($details->usedBy($template, $offer?->offer_letter_body), $template, $application, $location);
            self::$worked[$livewire] = $worked;
        }

        return $worked[$key];
    }
}
