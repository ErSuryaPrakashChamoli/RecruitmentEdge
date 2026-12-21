<?php

namespace App\Filament\Support;

use App\Rules\MobileNumber;
use App\Services\PhoneNumber;
use Closure;
use Filament\Forms\Components\TextInput;
use Illuminate\Database\Eloquent\Model;

/**
 * A mobile number, checked and kept as the client's country writes it: ten digits in India (PhoneNumber). A number from
 * before this check does not stand in the way of changing something else on the record: only a new one is refused.
 */
class MobileInput extends TextInput
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->tel()
            ->maxLength(20)
            ->placeholder(fn (): string => PhoneNumber::placeholder())
            ->rule(fn (?Model $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                if ($record !== null && $value === $record->getOriginal($this->getName())) {
                    return;
                }

                (new MobileNumber)->validate($attribute, $value, $fail);
            })
            ->dehydrateStateUsing(fn (?string $state): ?string => PhoneNumber::isMobile($state) ? PhoneNumber::stored($state) : $state);
    }
}
