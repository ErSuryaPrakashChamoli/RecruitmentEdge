<?php

namespace App\Filament\Support;

use App\Services\ClientCurrency;
use Filament\Schemas\Components\StateCasts\Contracts\StateCast;
use Filament\Schemas\Components\StateCasts\NumberStateCast;

/**
 * An amount field's value: a number to the application, "12,34,567" to the page. The page must be given it exactly as
 * AmountInput's mask writes it: given a bare number, the mask would rewrite it, every amount field would count as edited,
 * and fields that fill each other would undo what was typed.
 */
class AmountStateCast implements StateCast
{
    public function __construct(private readonly NumberStateCast $number) {}

    public function get(mixed $state): int|float|null
    {
        return $this->number->get($state);
    }

    public function set(mixed $state): ?string
    {
        $amount = $this->number->set($state);

        return $amount === null ? null : ClientCurrency::typed((float) $amount);
    }
}
