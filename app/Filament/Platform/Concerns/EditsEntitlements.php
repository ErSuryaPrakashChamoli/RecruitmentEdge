<?php

namespace App\Filament\Platform\Concerns;

use App\Enums\Entitlement;
use App\Enums\EntitlementType;
use App\Services\Platform\TenantCommercialService;
use Closure;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;

/**
 * Platform commercial UI: one form for a whole entitlement set — a checkbox per module (feature),
 * "Limited to" with a number or "Unlimited" per limit — to author a plan version and to customise
 * one tenant. Values leave it as the commercial services take them: true / false for a feature; a
 * number or TenantCommercialService::UNLIMITED for a limit.
 */
trait EditsEntitlements
{
    /**
     * @param  (Closure(Entitlement): string)|null  $hint  the line under each field; by default what the entitlement covers
     * @return list<Section>
     */
    protected static function entitlementFields(?Closure $hint = null): array
    {
        $hint ??= fn (Entitlement $entitlement): string => $entitlement->description();
        $ofType = fn (EntitlementType $type): array => array_values(array_filter(Entitlement::cases(), fn (Entitlement $entitlement): bool => $entitlement->type() === $type));

        return [
            Section::make('Modules')
                ->description('Tick each module to include.')
                ->columns(2)
                ->schema(array_map(
                    fn (Entitlement $entitlement): Checkbox => Checkbox::make(self::entitlementField($entitlement))->label($entitlement->label())->helperText($hint($entitlement)),
                    $ofType(EntitlementType::Feature),
                )),
            Section::make('Limits')
                ->description('A number caps the usage (0 allows none); existing records above a lower cap are kept, only adding more is refused.')
                ->schema(array_map(
                    fn (Entitlement $entitlement): Fieldset => Fieldset::make($entitlement->label())->columns(2)->schema([
                        Select::make(self::entitlementField($entitlement).'_mode')->hiddenLabel()->required()->live()->selectablePlaceholder(false)
                            ->options(['limited' => 'Limited to', 'unlimited' => 'Unlimited'])
                            ->helperText($hint($entitlement)),
                        TextInput::make(self::entitlementField($entitlement))->hiddenLabel()->numeric()->integer()->minValue(0)->maxValue(TenantCommercialService::MAX_LIMIT)
                            ->required(fn (Get $get): bool => $get(self::entitlementField($entitlement).'_mode') === 'limited')
                            ->visible(fn (Get $get): bool => $get(self::entitlementField($entitlement).'_mode') === 'limited'),
                    ]),
                    $ofType(EntitlementType::Limit),
                )),
        ];
    }

    /**
     * The form's state for a set of values. A limit with no value is left empty, to be chosen.
     *
     * @param  array<string, bool|int|string>  $values  registry key => value
     * @return array<string, bool|int|string|null>
     */
    protected static function entitlementFormState(array $values): array
    {
        return collect(Entitlement::cases())->flatMap(function (Entitlement $entitlement) use ($values): array {
            $value = $values[$entitlement->value] ?? null;
            $field = self::entitlementField($entitlement);

            return $entitlement->type() === EntitlementType::Feature
                ? [$field => $value === true]
                : [$field.'_mode' => $value === TenantCommercialService::UNLIMITED ? 'unlimited' : 'limited', $field => is_int($value) ? $value : null];
        })->all();
    }

    /**
     * @param  array<string, mixed>  $data  the submitted form
     * @return array<string, bool|int|string> registry key => value
     */
    protected static function entitlementValues(array $data): array
    {
        return collect(Entitlement::cases())->mapWithKeys(function (Entitlement $entitlement) use ($data): array {
            $field = self::entitlementField($entitlement);

            return [$entitlement->value => match (true) {
                $entitlement->type() === EntitlementType::Feature => (bool) ($data[$field] ?? false),
                ($data[$field.'_mode'] ?? null) === 'unlimited' => TenantCommercialService::UNLIMITED,
                default => (int) ($data[$field] ?? 0),
            }];
        })->all();
    }

    private static function entitlementField(Entitlement $entitlement): string
    {
        return 'grant_'.$entitlement->name;
    }
}
