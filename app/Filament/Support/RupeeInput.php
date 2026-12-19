<?php

namespace App\Filament\Support;

use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\StateCasts\Contracts\StateCast;
use Filament\Schemas\Components\StateCasts\NumberStateCast;
use Filament\Support\RawJs;

/**
 * An amount in rupees: the commas appear while it is typed, in their Indian places (2,00,000), and are taken out again
 * before the amount is checked, used by another field or saved. Every rupee field is one of these.
 */
class RupeeInput extends TextInput
{
    /** The Alpine mask of what is typed: 200000.5 → 9,99,999.9. A minus, where a field allows one, stays. */
    private const string MASK = <<<'JS'
        ($input.startsWith('-') ? '-' : '') + $input.replace(/[^\d.]/g, '').split('.').slice(0, 2).map((digits, isPaise) => isPaise ? digits.slice(0, 2).replace(/\d/g, '9') : digits.replace(/\d/g, '9').replace(/9(?=(99)+9$)/g, '9,')).join('.')
        JS;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prefix('₹')
            ->mask(RawJs::make(self::MASK))
            ->stripCharacters(',')
            ->numeric();
    }

    /**
     * @return array<StateCast>
     */
    public function getDefaultStateCasts(): array
    {
        return array_map(
            fn (StateCast $cast): StateCast => $cast instanceof NumberStateCast ? new RupeeStateCast($cast) : $cast,
            parent::getDefaultStateCasts(),
        );
    }
}
