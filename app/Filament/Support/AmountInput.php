<?php

namespace App\Filament\Support;

use App\Services\ClientCurrency;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\StateCasts\Contracts\StateCast;
use Filament\Schemas\Components\StateCasts\NumberStateCast;
use Filament\Support\RawJs;

/**
 * An amount in the client's currency: the commas appear while it is typed, in the places of that currency (2,00,000 in
 * rupees, 200,000 in any other), and are taken out again before the amount is checked, used by another field or saved.
 * Every amount field is one of these.
 */
class AmountInput extends TextInput
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->prefix(fn (): string => ClientCurrency::symbol())
            ->mask(fn (): RawJs => RawJs::make(self::typingMask()))
            ->stripCharacters(',')
            ->numeric();
    }

    /**
     * The Alpine mask of what is typed: 200000.5 → 9,99,999.9 in rupees. A minus, where a field allows one, stays.
     */
    private static function typingMask(): string
    {
        $places = str_replace('\d', '9', ClientCurrency::commaPlaces());

        return <<<JS
            (\$input.startsWith('-') ? '-' : '') + \$input.replace(/[^\\d.]/g, '').split('.').slice(0, 2).map((digits, isFraction) => isFraction ? digits.slice(0, 2).replace(/\\d/g, '9') : digits.replace(/\\d/g, '9').replace(/\\B{$places}/g, ',')).join('.')
            JS;
    }

    /**
     * @return array<StateCast>
     */
    public function getDefaultStateCasts(): array
    {
        return array_map(
            fn (StateCast $cast): StateCast => $cast instanceof NumberStateCast ? new AmountStateCast($cast) : $cast,
            parent::getDefaultStateCasts(),
        );
    }
}
