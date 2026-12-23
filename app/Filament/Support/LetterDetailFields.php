<?php

namespace App\Filament\Support;

use App\Enums\OfferLetterType;
use App\Filament\Resources\Offers\Schemas\OfferCompensationFields;
use App\Filament\Resources\SigningAuthorities\SigningAuthorityResource;
use App\Models\Employee;
use App\Models\Location;
use App\Models\Offer;
use App\Models\OfferLetterTemplate;
use App\Models\Shift;
use App\Models\SigningAuthority;
use App\Services\OfferLetterDetails;
use App\Services\OfferPosition;
use Closure;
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
                'working_hours' => 'The shift on the offer',
                'reporting_place' => 'The work location',
                default => OfferLetterDetails::FIELDS[$key]['example'] ?? null,
            })->visible(fn (Get $get): bool => OfferLetterDetails::isFor($key, OfferLetterType::of($get('letter_type')))),
            array_values(array_diff(array_keys(OfferLetterDetails::FIELDS), OfferLetterDetails::PERSONAL, OfferLetterDetails::signatures())),
        );
    }

    /**
     * How many people sign the letter for the company, and who they usually are.
     *
     * @return array<int, Field>
     */
    public static function signaturesForTemplate(): array
    {
        // A letter with a place to sign is signed by one person at least.
        $asked = fn (Get $get, ?OfferLetterTemplate $record): int => (int) $get('company_signatures') ?: (array_intersect(app(OfferLetterDetails::class)->usedBy($record), OfferLetterDetails::signatures()) !== [] ? 1 : 0);

        return [
            Select::make('company_signatures')
                ->label('How many people sign')
                ->options([1 => 'One', 2 => 'Two', 3 => 'Three', 4 => 'Four', 5 => 'Five', 6 => 'Six'])
                ->placeholder(fn (Get $get, ?OfferLetterTemplate $record): string => $asked($get, $record) > 0 ? 'One' : 'Nobody from the list')
                ->live(),
            ...array_map(
                fn (string $key, int $place): Field => self::field($key)
                    ->visible(fn (Get $get, ?OfferLetterTemplate $record): bool => $place < $asked($get, $record))
                    ->placeholder('Asked on each offer')
                    ->rule(fn (Get $get, Select $component): Closure => self::canSignThere($key, $get, $component, []))
                    ->createOptionForm(SigningAuthorityResource::fields())
                    ->createOptionModalHeading('Add signing authority')
                    ->createOptionUsing(fn (array $data): int => SigningAuthority::query()->create($data)->id),
                OfferLetterDetails::signatures(),
                array_keys(OfferLetterDetails::signatures()),
            ),
        ];
    }

    /**
     * @param  bool  $revision  for a revision they are asked again although the offer's own terms are locked
     * @return array<int, Field>
     */
    public static function forOffer(bool $revision = false): array
    {
        return array_map(function (string $key) use ($revision): Field {
            $isLocked = fn (?Model $record): bool => $record instanceof Offer && ! $record->termsAreEditable() && ! $revision;

            $field = self::field($key);

            if (isset(OfferLetterDetails::FIELDS[$key]['signs'])) {
                $field->rule(fn (Get $get, Select $component, ?Model $record, Component $livewire): Closure => self::canSignThere($key, $get, $component, self::inLetter($get, $record, $livewire)));
            }

            return $field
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
            isset($field['signs']) => Select::make($path)->label($label)
                ->options(fn (): array => SigningAuthority::options())
                ->getOptionLabelUsing(fn (mixed $value): ?string => ($person = SigningAuthority::query()->find($value)) !== null ? $person->label().($person->canSign() ? '' : ' (can no longer sign)') : null)
                ->searchable(),
            $key === 'work_arrangement' => Select::make($path)->label($label)->options(array_combine(OfferLetterDetails::WORK_ARRANGEMENTS, OfferLetterDetails::WORK_ARRANGEMENTS)),
            $key === 'candidate_address' => Textarea::make($path)->label($label)->rows(2)->maxLength(255),
            isset($field['unit']) => TextInput::make($path)->label($label)->integer()->minValue(1)->maxValue($field['max'])->suffix("{$field['unit']}s"),
            default => TextInput::make($path)->label($label)->maxLength(255),
        };
    }

    /**
     * Refuses somebody who can no longer sign, and the same person in two places of one letter.
     *
     * @param  array<string, string|null>  $usual  who signs in a place that is left empty
     */
    private static function canSignThere(string $key, Get $get, Select $component, array $usual): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($key, $get, $component, $usual): void {
            $people = SigningAuthority::options();

            if (! isset($people[$value])) {
                $fail("{$component->getOptionLabel()}. Choose somebody else.");

                return;
            }

            foreach (array_diff(OfferLetterDetails::signatures(), [$key]) as $other) {
                $there = $get("letter_details.{$other}");
                $isSame = filled($there) ? (int) $there === (int) $value : ($usual[$other] ?? null) === $people[$value];

                if ($isSame) {
                    $fail("{$people[$value]} already signs in another place of this letter.");

                    return;
                }
            }
        };
    }

    /**
     * What the letter says when the field stays empty. The address from the candidate's information form is shown too, so
     * that it is checked before the letter goes out (owner, 2026-12-23).
     */
    private static function placeholder(string $key, ?string $automatic): ?string
    {
        return match (true) {
            $automatic === null => OfferLetterDetails::FIELDS[$key]['example'] ?? (isset(OfferLetterDetails::FIELDS[$key]['signs']) ? 'Choose who signs' : null),
            $key === 'candidate_address' => "From the information form: {$automatic}",
            // A list shows its placeholder like a choice, so it says what it is.
            $key === 'work_arrangement', isset(OfferLetterDetails::FIELDS[$key]['signs']) => "Usual: {$automatic}",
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
        $position = OfferCompensationFields::positionTerms($get, $record);
        $form = [$get('offer_letter_template_id'), $offer === null ? $get('candidate_application_id') : null, $position['designation_id'] ?? null, $position['location_id'] ?? null, $position['department_id'] ?? null, $position['employment_type'] ?? null, OfferLetterType::of($get('letter_type'))->value, $get('reporting_manager_id'), $get('shift_id')];
        $key = json_encode($form);
        $worked = self::$worked[$livewire] ?? [];

        if (! isset($worked[$key])) {
            $application = OfferCompensationFields::application($get, $record);
            $chosen = filled($form[0]) ? OfferLetterTemplate::query()->where('is_active', true)->find($form[0]) : null;
            $type = OfferLetterType::of($form[6]);
            $template = $chosen ?? OfferLetterTemplate::for(OfferPosition::forTerms($application, $position), $type);
            $location = filled($form[3]) ? Location::withTrashed()->find($form[3]) : null;
            $manager = filled($form[7]) ? Employee::query()->find($form[7]) : null;
            $shift = filled($form[8]) ? Shift::query()->find($form[8]) : null;
            $details = app(OfferLetterDetails::class);

            $worked[$key] = $details->automatic($details->usedBy($template, $offer?->offer_letter_body), $template, $application, $location, $manager, $shift);
            self::$worked[$livewire] = $worked;
        }

        return $worked[$key];
    }
}
